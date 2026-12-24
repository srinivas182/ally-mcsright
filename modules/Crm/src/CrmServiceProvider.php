<?php

declare(strict_types=1);

namespace Modules\Crm;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Modules\AI\Events\AiBatchCompleted;
use Modules\AI\FeatureCatalog;
use Modules\AI\Models\AiBatch;
use Modules\AI\Support\PromptRegistry;
use Modules\Core\Access\PermissionRegistry;
use Modules\Core\Brief\DailyBriefs;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Events\UserActivated;
use Modules\Core\Identity\Events\UserDeactivated;
use Modules\Core\Mcp\McpToolbox;
use Modules\Core\Navigation\NavigationRegistry;
use Modules\Core\Navigation\NavItem;
use Modules\Core\Privacy\PrivacyRegistry;
use Modules\Core\Search\SearchController;
use Modules\Core\Search\SearchRegistry;
use Modules\Core\Simple\HomePeople;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Core\Undo\Undo;
use Modules\Core\Workflows\WorkflowRegistry;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Actions\Pipelines;
use Modules\Crm\Actions\Tasks;
use Modules\Crm\Actions\Timeline;
use Modules\Crm\Console\SendTaskReminders;
use Modules\Crm\Events\ActivityLogged;
use Modules\Crm\Events\ContactCreated;
use Modules\Crm\Events\ContactOwnerChanged;
use Modules\Crm\Events\ContactStageChanged;
use Modules\Crm\Events\ContactUpdated;
use Modules\Crm\Events\TaskCompleted;
use Modules\Crm\Models\Activity;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\FollowUpPlan;
use Modules\Crm\Models\PlanEnrollment;
use Modules\Crm\Models\Stage;
use Modules\Crm\Models\Task;
use Modules\Crm\Pipelines\StageEntry;
use Modules\Crm\Webhooks\CrmEvents;
use Modules\Transactions\Events\DealStatusChanged;
use Modules\Transactions\Models\Deal;

final class CrmServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Inbox\InboundMailboxes::class);
        $this->app->scoped(Booking\Availability::class);
        $this->app->scoped(ContactVisibility::class);
        $this->app->bind(HomePeople::class, Simple\TodaysTenHome::class); // SX4: Today's 10 on the simple home
        $this->app->scoped(ManageContacts::class);
        $this->app->scoped(Timeline::class);
        $this->app->scoped(Tasks::class);
        $this->app->scoped(Pipelines::class);
        $this->app->scoped(Actions\Tags::class);
        $this->app->scoped(SmartLists::class);
        $this->app->scoped(Consent::class);
        $this->app->scoped(ContactBriefs::class);
        $this->app->scoped(AskDatabase::class);
        $this->app->scoped(VoiceUpdates::class);
        $this->app->scoped(FollowUpPlans::class);
        $this->app->scoped(DatabaseIntelligence::class);
        $this->app->scoped(TodaysTen::class);
        $this->app->scoped(PersonalMemory::class);
        $this->app->scoped(Referrals::class);
        $this->app->scoped(LeadPond::class);
        $this->app->scoped(Leads\LeadRouting::class);
        $this->app->scoped(Leads\LeadIntake::class);
        $this->app->scoped(Leads\LeadSources::class);
        $this->app->scoped(Leads\SpeedToLead::class);
        $this->app->scoped(Leads\PortalEmail::class);
        $this->app->scoped(Inbox\Inbox::class);
        $this->app->scoped(Leads\AiResponder::class);
        $this->app->scoped(Leads\LeadScoring::class);
        $this->app->scoped(Searches\SavedSearches::class);
        $this->app->scoped(Leads\LeadReports::class);
        $this->app->bind(Leads\SlowResponseRisks::class);
        $this->app->scoped(Inbox\SendGuard::class);
        $this->app->scoped(Inbox\SignCodes::class);
        $this->app->scoped(Inbox\Templates::class);
        $this->app->bind(Inbox\UnansweredRisks::class);
        $this->app->tag([Inbox\UnansweredRisks::class, Leads\SlowResponseRisks::class], 'risk.sources');
        $this->app->scoped(Actions\MergeContacts::class);
    }

    public function boot(): void
    {
        Privacy\ContactPrivacy::register($this->app->make(PrivacyRegistry::class)); // TR1
        // PW1 (specs/core/17): contacts in universal search, only those this person may see.
        $this->app->make(SearchRegistry::class)->register('contacts', ['en' => 'Contacts', 'es' => 'Contactos'], 10,
            function (User $user, string $q, int $limit): array {
                $like = SearchController::like($q);
                $digits = preg_replace('/\D+/', '', $q) ?? '';

                return array_values(app(ContactVisibility::class)->query($user)
                    ->where(function ($w) use ($q, $like, $digits): void {
                        $w->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)->orWhere('primary_email', 'like', $like)->orWhere('company_name', 'like', $like);
                        // QA 16 Dec (Lakshmi B038): a full name ("Maria Lopez", "The Reeds") finds the person: every word
                        // must be in the first or last name.
                        $words = array_values(array_filter(preg_split('/\s+/', trim($q)) ?: [], fn (string $x): bool => mb_strlen($x) > 1 && ! in_array(mb_strtolower($x), ['the', 'mr', 'mrs', 'ms', 'dr'], true)));
                        if (count($words) > 1 || (count($words) === 1 && $words[0] !== trim($q))) {
                            $w->orWhere(function ($all) use ($words): void {
                                foreach ($words as $word) {
                                    $l = SearchController::like($word);
                                    $all->where(fn ($one) => $one->where('first_name', 'like', $l)->orWhere('last_name', 'like', $l));
                                }
                            });
                        }
                        if (strlen($digits) >= 4) {
                            $w->orWhere('primary_phone', 'like', '%'.$digits.'%');
                        }
                    })
                    ->orderByDesc('updated_at')->limit($limit)->get()
                    ->map(fn (Contact $c): array => ['title' => $c->name !== '' ? $c->name : (string) $c->primary_email, 'subtitle' => $c->primary_email ?? $c->primary_phone,
                        'href' => '/contacts/'.$c->ulid])->all());
            });
        $this->app->make(Undo::class)->register('crm.task.complete', function (array $p, User $u): void { // SM1
            $task = Task::query()->whereKey((int) ($p['task'] ?? 0))->first();
            abort_unless($task !== null && app(Tasks::class)->canSee($u, $task), 403);
            app(Tasks::class)->reopen($task);
        });
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'crm');

        // AI: prompts live with the module; features are declared for ai:sync-features.
        $this->app->make(PromptRegistry::class)->addPath(__DIR__.'/../prompts');
        // Nightly brief answers come back through the AI batch service.
        Event::listen(AiBatchCompleted::class, function (AiBatchCompleted $event): void {
            if (! in_array($event->featureKey, [ContactBriefs::FEATURE, DatabaseIntelligence::FEATURE], true)) {
                return;
            }
            $batch = AiBatch::query()->where('ulid', $event->batchUlid)->first();
            foreach ($batch?->items()->where('status', 'ok')->get() ?? [] as $item) {
                $event->featureKey === ContactBriefs::FEATURE
                    ? $this->app->make(ContactBriefs::class)->storeBatchResult($item->idempotency_key, (string) $item->result)
                    : $this->app->make(DatabaseIntelligence::class)->storeBatchResult($item->idempotency_key, (string) $item->result);
                $item->update(['result' => null]);
            }
        });

        // Tools for people's AI assistants (MCP, specs/connect/03): same visibility rules as the screens.
        foreach ([Mcp\SearchContacts::class, Mcp\GetContact::class, Mcp\MyTasks::class, Mcp\TodaysList::class, Mcp\OpenTimes::class,
            Mcp\AddContact::class, Mcp\LogNote::class, Mcp\MoveStage::class, Mcp\SendMessage::class, Mcp\StartPlan::class, Mcp\BookAppointment::class, Mcp\SummariseRecording::class, Mcp\AddTask::class, Mcp\CompleteTask::class, Mcp\GhlCampaignList::class, Mcp\GhlAddToCampaign::class] as $tool) {
            $this->app->make(McpToolbox::class)->add($tool);
        }
        Mcp\CrmBrief::register($this->app->make(McpToolbox::class));
        Brief\CrmBriefItems::register($this->app->make(DailyBriefs::class));

        // Connected apps hear about company contacts, stage changes and completed tasks (specs/connect/01).
        // The portability guarantee (specs/grow/03): an agent who is deactivated is offered their own people.
        // Booking on by default (Dec 2026): a new agent or owner takes website bookings Mon–Fri 9–5 from day one.
        Event::listen(UserActivated::class, function (UserActivated $e): void {
            $tenant = Tenant::query()->find($e->tenantId);
            if ($tenant !== null) {
                app(TenantContext::class)->runAs($tenant, function () use ($e): void {
                    $user = User::query()->find($e->userId);
                    if ($user !== null) {
                        app(Booking\Availability::class)->startFor($user);
                    }
                });
            }
        });
        Event::listen(UserDeactivated::class, function (UserDeactivated $e): void {
            $tenant = Tenant::query()->find($e->tenantId);
            if ($tenant !== null) {
                app(TenantContext::class)->runAs($tenant, function () use ($e): void {
                    $agent = User::query()->find($e->userId);
                    if ($agent !== null) {
                        app(Portability\Portability::class)->offer($agent);
                    }
                });
            }
        });
        Event::listen(ContactCreated::class, fn (ContactCreated $e) => CrmEvents::contactCreated($e->contactId));
        Event::listen(Events\OpportunityStageChanged::class, [StageEntry::class, 'handle']); // OP3: a stage's task and plan
        // Contacts in the workflow engine (specs/core/06, W1).
        Workflows\CrmWorkflows::register($this->app->make(WorkflowRegistry::class));
        Event::listen(ContactCreated::class, fn (ContactCreated $e) => Workflows\CrmWorkflows::created($e->contactId, $e->byUserId));
        // OP1: every new lead gets a card in the first stage of Buyers (or Sellers), and its agent takes the card over.
        Models\Lead::created(fn (Models\Lead $lead) => app(Actions\Opportunities::class)->forLead($lead));
        Models\Lead::updated(function (Models\Lead $lead): void {
            if ($lead->wasChanged('assigned_user_id')) {
                app(Actions\Opportunities::class)->leadAssigned($lead);
                if ($lead->assigned_user_id !== null && $lead->contact_id !== null) {
                    app(Booking\Appointments::class)->reassignRequests($lead->contact_id, $lead->assigned_user_id); // AP2
                }
            }
        });
        Event::listen(ContactStageChanged::class, fn (ContactStageChanged $e) => Workflows\CrmWorkflows::stageChanged($e->contactId, $e->stageId, $e->byUserId));
        Event::listen(ContactStageChanged::class, fn (ContactStageChanged $e) => CrmEvents::stageChanged($e->contactId, $e->stageId));
        Event::listen(TaskCompleted::class, fn (TaskCompleted $e) => CrmEvents::taskCompleted($e->taskId));

        // Two-way CRMs: new contacts and notes go to Follow Up Boss (specs/connect/05).
        Event::listen(ContactCreated::class, fn (ContactCreated $e) => Connect\FollowUpBossOutbox::contactCreated($e->contactId));
        Event::listen(ContactUpdated::class, fn (ContactUpdated $e) => Connect\FollowUpBossOutbox::contactChanged($e->contactId));
        Event::listen(ContactOwnerChanged::class, fn (ContactOwnerChanged $e) => Connect\FollowUpBossOutbox::contactChanged($e->contactId));
        Event::listen(ActivityLogged::class, function (ActivityLogged $e): void {
            if ($e->type === 'note') {
                Connect\FollowUpBossOutbox::noteLogged($e->contactId, $e->activityId);
                Connect\GoHighLevelOutbox::noteLogged($e->contactId, $e->activityId);
            }
        });
        // Owner's request (Dec 2026): GoHighLevel both ways: stage and deal status as "RightAlly: …" tags.
        Event::listen(ContactUpdated::class, fn (ContactUpdated $e) => Connect\GoHighLevelOutbox::stageChanged($e->contactId));
        if (class_exists(DealStatusChanged::class)) {
            Event::listen(DealStatusChanged::class, function (DealStatusChanged $e): void {
                $contact = Deal::query()->whereKey($e->dealId)->value('contact_id');
                if (is_numeric($contact)) {
                    Connect\GoHighLevelOutbox::dealChanged((int) $contact, $e->dealId);
                }
            });
        }

        // Follow-up plans: automatic enrolment by source or stage; stop when the person engages.
        Event::listen(ContactCreated::class, function (ContactCreated $e): void {
            $contact = Contact::query()->find($e->contactId);
            $by = $e->byUserId !== null ? User::query()->find($e->byUserId) : null;
            if ($contact === null || $by === null) {
                return;
            }
            $plans = $this->app->make(FollowUpPlans::class);
            foreach (FollowUpPlan::query()->where('active', true)->where('trigger', 'source')->where('trigger_value', $contact->source->value)->get() as $plan) {
                try {
                    $plans->enroll($contact, $plan, $by);
                } catch (ValidationException) {
                    // not usable for this contact
                }
            }
        });
        Event::listen(ContactStageChanged::class, function (ContactStageChanged $e): void {
            $contact = Contact::query()->find($e->contactId);
            $by = $e->byUserId !== null ? User::query()->find($e->byUserId) : null;
            if ($contact === null || $by === null) {
                return;
            }
            $plans = $this->app->make(FollowUpPlans::class);
            foreach (PlanEnrollment::query()->where('contact_id', $contact->id)->where('status', 'active')->get() as $enrollment) {
                $plans->process($enrollment);
            }
            if (Stage::query()->whereKey($e->stageId)->value('outcome') === 'won') {
                $this->app->make(Referrals::class)->closed($contact);
            }
            $stageUlid = Stage::query()->whereKey($e->stageId)->value('ulid');
            foreach (FollowUpPlan::query()->where('active', true)->where('trigger', 'stage')->where('trigger_value', $stageUlid)->get() as $plan) {
                try {
                    $plans->enroll($contact, $plan, $by);
                } catch (ValidationException) {
                    // already enrolled or not usable
                }
            }
        });
        Event::listen(ActivityLogged::class, function (ActivityLogged $e): void {
            $activity = Activity::query()->find($e->activityId);
            $engaged = $activity !== null && (($activity->type === 'call' && $activity->outcome === 'connected') || (in_array($activity->type, ['email', 'text'], true) && $activity->direction === 'in'));
            $contact = $engaged ? Contact::query()->find($e->contactId) : null;
            if ($contact !== null) {
                $this->app->make(FollowUpPlans::class)->stopAllFor($contact, 'Contact responded');
            }
            // Speed to lead: the first call, text or email answers the contact's open leads.
            if ($activity !== null) {
                $this->app->make(Leads\SpeedToLead::class)->activityLogged($activity);
            }
            // Story 13: a call that got through ticks off this person's open "Call …" tasks for whoever made it,
            // so a call made from the phone does not leave "Call the new website lead" waiting on the list.
            if ($activity !== null && $activity->type === 'call' && $activity->outcome === 'connected' && $activity->user_id !== null) {
                Task::query()->where('contact_id', $e->contactId)->where('assigned_to', $activity->user_id)->whereNull('completed_at')->whereNull('cancelled_at')
                    ->where('title', 'like', 'Call %')->where('due_at', '<=', now()->endOfDay())->get()
                    ->each(fn (Task $t) => $t->forceFill(['completed_at' => now(), 'completed_by' => $activity->user_id])->save());
            }
            // Keep the opportunity score current (cheap, rule-based).
            $scored = Contact::query()->find($e->contactId);
            if ($scored !== null) {
                $this->app->make(DatabaseIntelligence::class)->score($scored);
            }
        });

        // Permissions (specs/core/03); scopes widen access to company contacts only.
        $this->app->make(PermissionRegistry::class)->register('Contacts and CRM', [
            'crm.contacts.view' => ['See company contacts', true],
            'crm.contacts.manage' => ['Edit company contacts', true],
            'crm.contacts.reassign' => ['Reassign company contacts', true],
            'crm.import' => ['Import contacts into the company database'],
            'crm.settings.manage' => ['Manage CRM settings (pipelines, shared plans and lists, lead pond)'],
        ]);

        $features = $this->app->make(FeatureCatalog::class);
        $features->declare(ContactBriefs::FEATURE, 'ai.crm_brief', 'AI contact brief on every contact');
        $features->declare(AskDatabase::FEATURE, 'ai.crm_ask', 'Ask your database in plain language');
        $features->declare(VoiceUpdates::TRANSCRIBE, 'ai.voice', 'Speech to text in the CRM', 'transcribe');
        $features->declare(VoiceUpdates::LOG, 'ai.crm_voice_log', 'Spoken or typed contact updates');
        $features->declare(VoiceUpdates::QUICK_ADD, 'ai.crm_quick_add', 'Spoken quick add');
        $features->declare(DatabaseIntelligence::FEATURE, 'ai.crm_intents', 'Reading plans and dates from notes');
        $features->declare(Voice\CallNotes::FEATURE, 'ai.crm_call_summary', 'Call notes from AI calls and recorded calls');
        $features->declare(Leads\PortalEmail::FEATURE, 'ai.crm_lead_email', 'Reading forwarded lead emails from any sender');
        $features->declare(Inbox\Inbox::DRAFT, 'ai.crm_reply_draft', 'Suggested replies in the inbox');
        $features->declare(FieldSuggestions::FEATURE, 'ai.crm_field_fill', 'Fill custom fields from contact notes');
        $features->declare(Leads\AiResponder::FEATURE, 'ai.crm_ai_responder', 'AI first responder: answers and qualifies new leads');
        $features->declare(Leads\LongNurture::FEATURE, 'ai.crm_nurture', 'AI long follow-up: 12 months of check-ins for quiet leads');

        $this->app->make(NavigationRegistry::class)->add(new NavItem('Grow', 'Contacts', '/contacts', 'contact', 10,
            kinds: [UserKind::Owner, UserKind::Staff, UserKind::Agent, UserKind::Assistant], mobile: true));
        $this->app->make(NavigationRegistry::class)->add(new NavItem('Grow', 'Leads', '/leads', 'zap', 5,
            kinds: [UserKind::Owner, UserKind::Staff, UserKind::Agent], mobile: true));
        // A number on CRM › Leads (and so on CRM in the menu) when new leads are waiting for a reply.
        $this->app->make(NavigationRegistry::class)->badge('/leads', fn (User $u): int => Leads\WaitingLeads::count($u));
        // AP2: times clients asked for that wait for the agent to confirm.
        $this->app->make(NavigationRegistry::class)->badge('/appointments', fn (User $u): int => app(Booking\Appointments::class)->waiting($u));
        // Menu counts (Dec 2026): unread conversations they can see, and their tasks due today or overdue.
        // QA 22 Dec (Dinakar BUG-062): "to answer" counts unread ones and ones waiting for a reply, as the list shows them.
        $this->app->make(NavigationRegistry::class)->badge('/inbox', fn (User $u): int => Models\Conversation::query()->where(fn ($q) => $q->where('unread', true)->orWhereNotNull('needs_reply_since'))
            ->whereIn('contact_id', app(ContactVisibility::class)->query($u)->select('crm_contacts.id'))->count());
        $this->app->make(NavigationRegistry::class)->badge('/tasks', fn (User $u): int => Task::query()->where('assigned_to', $u->id)->whereNull('completed_at')
            ->where('due_at', '<=', CarbonImmutable::now(app(Booking\Availability::class)->timezone())->endOfDay()->utc())->count());
        // Who gets new leads (round robin, one agent, first to claim, the pond), also from Settings, where brokers look for it.
        $this->app->make(NavigationRegistry::class)->add(new NavItem('Settings', 'Lead routing', '/leads/settings', 'workflow', 74,
            ability: 'crm.settings.manage', kinds: [UserKind::Owner, UserKind::Staff]));
        // OP2: every opportunity card, as a board or a list (replaces the old "Pipeline" page).
        $this->app->make(NavigationRegistry::class)->add(new NavItem('Grow', 'Opportunities', '/opportunities', 'kanban', 26,
            kinds: [UserKind::Owner, UserKind::Staff, UserKind::Agent, UserKind::Assistant]));
        // OP1: the brokerage's pipelines and stages, under Settings for owners and staff (agents open it from the board).
        $this->app->make(NavigationRegistry::class)->add(new NavItem('Settings', 'Pipelines', '/pipelines', 'workflow', 73,
            ability: 'crm.settings.manage', kinds: [UserKind::Owner, UserKind::Staff]));
        $this->app->make(NavigationRegistry::class)->add(new NavItem('Grow', 'Inbox', '/inbox', 'inbox', 7,
            kinds: [UserKind::Owner, UserKind::Staff, UserKind::Agent, UserKind::Assistant], mobile: true));
        $this->app->make(NavigationRegistry::class)->add(new NavItem('Overview', "Today's 10", '/today', 'target', 15,
            kinds: [UserKind::Owner, UserKind::Staff, UserKind::Agent, UserKind::Assistant], mobile: true));
        $this->app->make(NavigationRegistry::class)->add(new NavItem('Overview', 'Tasks', '/tasks', 'list-checks', 20,
            kinds: [UserKind::Owner, UserKind::Staff, UserKind::Agent, UserKind::Assistant], mobile: true));
        $this->app->make(NavigationRegistry::class)->add(new NavItem('Settings', 'My availability', '/settings/availability', 'calendar-check', 67,
            kinds: [UserKind::Owner, UserKind::Staff, UserKind::Agent]));
        $this->app->make(NavigationRegistry::class)->add(new NavItem('Grow', 'Postcards', '/postcards', 'mail', 26, kinds: [UserKind::Owner, UserKind::Staff, UserKind::Agent]));
        $this->app->make(NavigationRegistry::class)->add(new NavItem('Grow', 'Prospector', '/prospector', 'radar', 27, kinds: [UserKind::Owner, UserKind::Agent]));
        $this->app->make(NavigationRegistry::class)->add(new NavItem('Settings', 'Fair Housing', '/settings/fair-housing', 'scale', 88, kinds: [UserKind::Owner]));

        if ($this->app->runningInConsole()) {
            $this->commands([SendTaskReminders::class, Console\RefreshBriefs::class, Console\RunPlans::class, Console\RunIntelligence::class, Console\SweepPonds::class, Console\ReassignLeads::class, Console\SweepInbox::class, Console\ScoreLeads::class, Console\SendSearchAlerts::class, Console\RunNurture::class, Console\SendFairHousingPacks::class, Console\FindProspects::class, Console\CleanupPractice::class, Console\SendMorningTexts::class]);
        }
    }
}
