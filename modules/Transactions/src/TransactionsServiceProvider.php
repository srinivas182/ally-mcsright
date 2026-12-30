<?php

declare(strict_types=1);

namespace Modules\Transactions;

use App\Models\User;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Modules\AI\FeatureCatalog;
use Modules\AI\Support\PromptRegistry;
use Modules\Compensation\Events\PendingRecalculated;
use Modules\Core\Access\Can;
use Modules\Core\Access\PermissionRegistry;
use Modules\Core\Brief\DailyBriefs;
use Modules\Core\Deals\DealOutcomes;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\McpToolbox;
use Modules\Core\Navigation\NavigationRegistry;
use Modules\Core\Navigation\NavItem;
use Modules\Core\Notices\NoticeTypes;
use Modules\Core\Privacy\PrivacyRegistry;
use Modules\Core\Search\SearchController;
use Modules\Core\Search\SearchRegistry;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\TenantContext;
use Modules\Core\Undo\Undo;
use Modules\Core\Workflows\WorkflowRegistry;
use Modules\Crm\Inbox\InboundMailboxes;
use Modules\Forms\Contracts\BrokerReview;
use Modules\Forms\Events\PacketSealed;
use Modules\Sites\Http\SiteExtensions;

final class TransactionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([Checklists::class, Deals::class, Documents::class, Reviews::class, EarnestMoney::class, TitleDesk::class, Cdas::class, Referrals::class, FileExport::class, Forecast::class, KeyDates::class, Reading\DocIq::class, Compliance\ComplianceScan::class, Compliance\Findings::class, Compliance\Rules::class, Deadlines\Deadlines::class] as $service) {
            $this->app->scoped($service);
        }
        $this->app->bindIf(DealIq\FormDrafter::class, DealIq\NoFormDrafter::class); // the Forms module drafts (specs/ai/02, §3)
        // Lead return on spend (CRM) reads deals and commission through this core interface.
        $this->app->bind(DealOutcomes::class, Reports\ContactDealOutcomes::class);
    }

    public function boot(): void
    {
        // TR1 (specs/core/18): a contact in a deal is part of the transaction file the brokerage must keep by law.
        $this->app->make(PrivacyRegistry::class)->hold(function (string $source, int $id): ?string {
            if ($source !== 'contacts') {
                return null;
            }
            $db = DB::connection(Connections::cell());

            return $db->table('tx_deals')->where('contact_id', $id)->exists() || $db->table('tx_parties')->where('contact_id', $id)->exists()
                ? 'part of a transaction file the brokerage must keep' : null;
        });
        // PW1 (specs/core/17): deals in universal search, only those this person may see.
        $this->app->make(SearchRegistry::class)->register('deals', ['en' => 'Deals', 'es' => 'Operaciones'], 20,
            fn (User $user, string $q, int $limit): array => array_values(DealAccess::query($user)
                ->where(fn ($w) => $w->where('street', 'like', SearchController::like($q))->orWhere('city', 'like', SearchController::like($q)))
                ->orderByDesc('updated_at')->limit($limit)->get()
                ->map(fn (Models\Deal $d): array => ['title' => (string) $d->street, 'subtitle' => trim(($d->city ?? '').' · '.str_replace('_', ' ', (string) $d->status), ' ·'),
                    'href' => '/deals/'.$d->ulid])->all()));
        Workflows\DealWorkflows::register($this->app->make(WorkflowRegistry::class)); // specs/core/06, W1
        // LM1: each deal's email-in address (specs/transactions/30).
        $this->app->make(InboundMailboxes::class)->register(DealInbox::PREFIX, fn (string $token, array $email): string => app(DealInbox::class)->receive($token, $email));
        // DQ4: each agent's Deal-IQ address starts a new deal from a forwarded contract.
        $this->app->make(InboundMailboxes::class)->register(DealIq\EmailIntake::PREFIX, fn (string $token, array $email): string => app(DealIq\EmailIntake::class)->receive($token, $email));
        self::undos($this->app->make(Undo::class)); // SM1: actions that can be put back
        Event::listen(Events\DealStatusChanged::class, [Workflows\DealWorkflows::class, 'statusChanged']);
        // QA 30 Dec (B201): a deal follows its redone commission figures (My money, the CDA and receipts all read them).
        Event::listen(PendingRecalculated::class, function (PendingRecalculated $e): void {
            DB::connection(Connections::cell())->table('tx_deals')->where('tenant_id', $e->tenantId)
                ->where('calculation_id', $e->previousId)->where('ulid', $e->dealRef)->whereNull('locked_at')->update(['calculation_id' => $e->currentId, 'updated_at' => now()]);
        });
        Event::listen(Events\DealStatusChanged::class, [Pipeline\DealCards::class, 'statusChanged']); // OP1: deals before contract are pipeline cards
        Event::listen(Events\DealStatusChanged::class, [Pipeline\UnderContract::class, 'dealStatus']); // OP3: the card follows its transaction
        Event::listen(PacketSealed::class, [Pipeline\UnderContract::class, 'sealed']); // OP3: a contract signed by everyone
        Event::listen(Events\DealStatusChanged::class, [Mls\MlsGuard::class, 'statusChanged']); // the MLS update clock (specs/ai/02, §20)
        $this->app->tag([Mls\MlsStatusRisks::class], 'risk.sources');
        $this->app->tag([DualConsentGuard::class], 'transactions.deal_guards'); // DA1
        Brief\DealBriefItems::register($this->app->make(DailyBriefs::class));
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'transactions');
        // RF1: a closed deal's win card on the brokerage website (specs/transactions/32).
        $this->app->make(SiteExtensions::class)->routes(function (Router $r): void {
            $r->get('wins/{card}', [Http\WinCardController::class, 'show'])->where('card', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}');
        });
        $this->app->make(SiteExtensions::class)->pages(fn (): array => array_values(DB::connection(Connections::cell())->table('tx_win_cards')
            ->where('tenant_id', app(TenantContext::class)->id())->where('status', 'live')->orderByDesc('id')->limit(200)->get(['ulid', 'headline'])
            ->map(fn ($c): array => ['path' => '/wins/'.$c->ulid, 'title' => (string) $c->headline, 'description' => 'a recent closing'])->all()));
        // DocIQ: prompts live with the module; features are declared for ai:sync-features.
        $this->app->make(PromptRegistry::class)->addPath(__DIR__.'/../prompts');
        $features = $this->app->make(FeatureCatalog::class);
        $features->declare(Reading\DocIq::READ, 'ai.doc_read', 'DocIQ: facts read from each uploaded deal document');
        $notices = $this->app->make(NoticeTypes::class);
        $notices->register(DealIq\DatesChangedMail::class, 'Deal dates recalculated', 'Deals');
        $notices->register(DealIq\UploadReceivedMail::class, 'Documents uploaded by the other side', 'Deals');
        $notices->register(FixRequestedMail::class, 'Documents the broker asks you to fix', 'Deals', urgent: true); // QA 16 Dec (B030)
        $notices->register(CloseRequestedMail::class, 'An agent asks you to close their deal', 'Deals', urgent: true); // QA 16 Dec (B026)
        $features->declare(DealIq\Intake::FEATURE, 'ai.deal_intake', 'Deal-IQ: a new deal from what the agent says');
        $features->declare(DealIq\DealAssistant::FEATURE, 'ai.deal_assistant', 'Deal-IQ: talk or type to a deal');
        $features->declare(Portal\Concierge::FEATURE, 'ai.deal_concierge', 'Deal-IQ: the client concierge in the deal portal (English and Spanish)');
        $features->declare(Offers\OfferReader::FEATURE, 'ai.offer_read', 'Deal-IQ: the terms of an uploaded offer');
        $features->declare(Offers\OfferSummary::FEATURE, 'ai.offer_summary', 'Deal-IQ: the offer comparison in plain words for the seller (English and Spanish)');
        $features->declare(Repairs\RepairRequests::FEATURE, 'ai.repair_read', 'Deal-IQ: findings read from a home inspection report');
        $notices->register(Mls\MlsStatusMail::class, 'MLS status updates due', 'Deals');
        $notices->register(Playbooks\AgentWeeklyMail::class, 'Your deals this week (Monday summary)', 'Deals');
        $notices->register(Offers\OfferReceivedMail::class, 'Offers received on your listings', 'Deals');
        $notices->register(Portal\PortalQuestionMail::class, 'Client questions from the deal portal', 'Deals');
        $notices->register(Portal\PortalFeedbackMail::class, 'Client check-ins after closing', 'Deals');
        $features->declare(Reading\DocIq::REFERENCED, 'ai.doc_referenced', 'DocIQ: addenda a contract marks as attached');
        $features->declare(Review\FileReview::FEATURE, 'ai.review_brief', 'Deal-IQ: the broker\'s review brief for a submitted file');
        $features->declare(Policies\PolicyAnswers::FEATURE, 'ai.policy_answer', 'Compliance Knowledge: answers from the brokerage\'s policy documents');
        $features->declare(Policies\PolicyLibrary::CHANGE_FEATURE, 'ai.policy_change', 'Compliance Knowledge: what changed in a new policy version');
        $notices->register(Review\FileReviewMail::class, 'File approved or sent back', 'Deals');
        $notices->register(Policies\PolicyChangedMail::class, 'Policy updates to acknowledge', 'Deals');
        $notices->register(Policies\PolicyQuestionMail::class, 'Policy questions for the broker', 'Deals');
        $notices->register(Policies\PolicyReplyMail::class, 'Answers to your policy questions', 'Deals');
        $features->declare(Reading\DocIq::ASK, 'ai.doc_ask', 'DocIQ: questions answered from one document');
        $features->declare(Reading\Explainer::FEATURE, 'ai.doc_explain', 'DocIQ: a document explained in plain English or Spanish');
        $features->declare(Compliance\Rules::FEATURE, 'ai.compliance_rule', 'Deal-IQ: a brokerage rule written in plain English, read into a check');
        if ($this->app->runningInConsole()) {
            $this->commands([Console\SendDateReminders::class, Console\EscalateDeadlines::class, Console\ScanOpenDeals::class, Console\SendPortalUpdates::class, Console\RunPlaybooks::class, Console\SyncMlsListings::class]);
        }

        $this->app->make(PermissionRegistry::class)->register('Transactions', [
            'transactions.review' => ['Review deal documents and see every deal'],
            'transactions.templates' => ['Manage checklist templates'],
            'transactions.cda.approve' => ['Approve commission disbursement authorizations (CDAs)'],
            'transactions.trust.manage' => ['Record earnest money received and released'],
            'transactions.export' => ['Export complete transaction files'],
        ]);

        $nav = $this->app->make(NavigationRegistry::class);
        // The review queue follows the same rule as the pages: owners, staff, or the review permission.
        // Tools for people's AI assistants (MCP, specs/connect/03): the same deal access rule as the screens.
        $this->app->make(McpToolbox::class)->add(Mcp\MyDeals::class);
        $this->app->make(McpToolbox::class)->add(Mcp\DealDetails::class);
        $this->app->make(McpToolbox::class)->add(Mcp\PolicyLookup::class);
        $this->app->make(McpToolbox::class)->add(Mcp\StartDeal::class);
        $this->app->make(McpToolbox::class)->add(Mcp\AttachToDeal::class);
        $this->app->make(McpToolbox::class)->add(Mcp\CheckDealFile::class);
        $this->app->make(McpToolbox::class)->add(Mcp\DealDocuments::class);
        $this->app->make(McpToolbox::class)->add(Mcp\RiskThisWeek::class);
        foreach ([Mcp\DealFromContract::class, Mcp\CompareOffers::class, Mcp\InspectionRepairs::class] as $tool) {
            $this->app->make(McpToolbox::class)->add($tool);
        }
        $this->app->make(McpToolbox::class)->brief('deal_deadlines', Mcp\DealDeadlines::forBrief(...));
        Gate::define('transactions.queue', fn (User $user): bool => Can::manage($user, 'transactions.review'));
        $nav->add(new NavItem('Overview', 'Deals', '/deals', 'briefcase', 25, kinds: [UserKind::Owner, UserKind::Staff, UserKind::Agent, UserKind::Assistant], mobile: true));
        $nav->add(new NavItem('Overview', 'Review queue', '/deals/review', 'clipboard-check', 26, ability: 'transactions.queue'));
        // Menu count (Dec 2026): documents waiting for review that are theirs or nobody's yet.
        $nav->badge('/deals/review', fn (User $u): int => Models\Item::query()->where('status', 'submitted')
            ->where(fn ($q) => $q->where('assigned_reviewer_id', $u->id)->orWhereNull('assigned_reviewer_id'))->count()
            + count(BrokerReview::waitingFor($u))); // QA 18 Dec (Dinakar FB-27): contracts waiting for the broker too
        $nav->add(new NavItem('Overview', 'Policies', '/policies', 'book-open', 28, kinds: [UserKind::Owner, UserKind::Staff, UserKind::Agent, UserKind::Assistant]));
        $nav->add(new NavItem('Overview', 'Risk', '/deals/risk', 'shield-alert', 27, ability: 'transactions.queue'));
        $nav->add(new NavItem('Settings', 'Transaction settings', '/settings/transactions', 'briefcase', 76, ability: 'transactions.queue'));
        // MN2: every transaction page in the menu (they were only reachable from inside Deals).
        $nav->add(new NavItem('Overview', 'Listings board', '/deals/listings', 'house', 29, kinds: [UserKind::Owner, UserKind::Staff, UserKind::Agent]));
        // FX1: owners and staff only; agents see their own money under My commissions (the page refuses agents).
        $nav->add(new NavItem('Overview', 'Money coming in', '/deals/money', 'banknote', 30, kinds: [UserKind::Owner, UserKind::Staff]));
        $nav->add(new NavItem('Overview', 'Playbooks', '/deals/playbooks', 'list-checks', 31, kinds: [UserKind::Owner, UserKind::Staff, UserKind::Agent]));
        $nav->add(new NavItem('Overview', 'Vendors', '/deals/vendors', 'contact', 32, kinds: [UserKind::Owner, UserKind::Staff, UserKind::Agent]));
        $nav->add(new NavItem('Overview', 'Compliance checklists', '/deals/compliance', 'clipboard-check', 33, ability: 'transactions.queue'));
        $nav->add(new NavItem('Overview', 'Bring over old files', '/deals/bring-over-files', 'list-plus', 34, kinds: [UserKind::Owner, UserKind::Staff]));
    }

    /** How to put back the deal actions that offer "Undo" (SM1). Each checks the deal is still visible to the person. */
    private static function undos(Undo $undo): void
    {
        $deal = function (array $p, User $u): Models\Deal {
            $deal = Models\Deal::query()->whereKey((int) ($p['deal'] ?? 0))->first();
            abort_unless($deal !== null && DealAccess::canSee($u, $deal), 403);

            return $deal;
        };
        $undo->register('deal.date.toggle', function (array $p, User $u) use ($deal): void {
            app(KeyDates::class)->toggle($deal($p, $u), (int) $p['date']);
        });
        $undo->register('deal.date.remove', function (array $p, User $u) use ($deal): void {
            $row = (array) $p['row'];
            $d = $deal(['deal' => $row['deal_id'] ?? 0], $u);
            DB::connection(Connections::cell())->table('tx_dates')->insert(['tenant_id' => $d->tenant_id, 'deal_id' => $d->id,
                'label' => (string) $row['label'], 'due_on' => substr((string) $row['due_on'], 0, 10), 'source' => (string) ($row['source'] ?? 'manual'),
                'done_at' => $row['done_at'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
        });
        $undo->register('deal.step.skip', function (array $p, User $u) use ($deal): void {
            $d = $deal($p, $u);
            DB::connection(Connections::cell())->table('tx_playbook_steps')->where('deal_id', $d->id)->where('step', (string) $p['step'])
                ->update(['status' => in_array($p['was'] ?? '', ['waiting', 'ready'], true) ? $p['was'] : 'waiting', 'updated_at' => now()]);
        });
        $undo->register('deal.portal.remove', function (array $p, User $u) use ($deal): void {
            $d = $deal($p, $u);
            DB::connection(Connections::cell())->table('tx_portal_access')->where('deal_id', $d->id)->where('ulid', (string) $p['access'])
                ->update(['revoked_at' => null, 'updated_at' => now()]); // they sign in again with a new link and code
        });
    }
}
