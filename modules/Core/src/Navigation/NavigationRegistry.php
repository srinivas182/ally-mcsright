<?php

declare(strict_types=1);

namespace Modules\Core\Navigation;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\HqAccess;
use Modules\Core\Hq\HqDashboard;
use Modules\Core\Hq\HqDashboardController;
use Modules\Core\Identity\AgentAssistants;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\RecruiterArea;
use Modules\Core\Simple\SimpleMode;
use Modules\Core\Switches\FeatureSwitches;

/**
 * Modules register their menu items here (an extension point: plugins can add items without
 * touching the core). Each user receives only the items their kind and permissions allow; the
 * same list drives the sidebar, the phone bottom bar and the command bar.
 */
final class NavigationRegistry
{
    /**
     * UX2 (owner's design, Dec 2026): a brokerage's main menus. Each opens in the left menu to show its everyday pages
     * (the '' group, at most five); the rest sit under "More…", grouped, each with a one-line explanation. Pages are
     * placed by their address, so modules keep registering items as before; the order here is the order shown.
     *
     * @var array<string, array<string, list<string>>> menu => group ('' = always showing) => addresses
     */
    private const TENANT_MENUS = [
        'Dashboard' => [
            '' => ['/dashboard', '/tasks', '/chat', '/insights', '/insights/plan'],
            'Reports' => ['/insights/reports', '/insights/me', '/compensation/profitability'],
            'Daily work' => ['/today', '/engage'],
        ],
        'CRM' => [
            '' => ['/contacts', '/leads', '/inbox', '/opportunities', '/appointments'],
            'Find more people' => ['/prospector', '/network', '/movewise'],
            'Keep it clean' => ['/insights/database'],
            'Setup' => ['/leads/settings', '/pipelines', '/settings/custom-fields'],
        ],
        'Transactions' => [
            '' => ['/deals', '/deals/listings', '/deals/review', '/forms/templates', '/deals/money'],
            'Keep files safe' => ['/deals/compliance', '/deals/risk', '/policies'],
            'Helpers' => ['/deals/vendors', '/deals/playbooks', '/deals/bring-over-files'],
            'Listing tools' => ['/listings', '/pricing', '/listings/demand', '/list-iq'],
            'Setup' => ['/settings/transactions'],
        ],
        'Marketing' => [
            '' => ['/outreach', '/automations', '/social', '/studio', '/ads'],
            'More ways to reach people' => ['/postcards', '/funnels', '/reviews'],
            'Check and improve' => ['/marketing-check'],
            'Setup' => ['/settings/brand-voice'],
        ],
        'Website & IDX' => [
            '' => ['/settings/website', '/settings/mls', '/settings/website/blog', '/settings/ailly', '/settings/website/media'],
            'More for your site' => ['/settings/website/areas', '/settings/blog-writer'],
            'Your own page' => ['/settings/my-website', '/my-blog'],
        ],
        'Team' => [
            '' => ['/users', '/recruiting', '/roster/licenses', '/engage/activity', '/learn'],
            'People' => ['/roster', '/directory', '/roster/me'],
            'Recruiting' => ['/recruiting/join-page', '/recruiting/agents', '/recruiting/retention'],
        ],
        'Money' => [
            '' => ['/compensation/plans', '/finance/payouts', '/compensation/revenue-share', '/compensation/network', '/finance/invoices'],
            'Commissions' => ['/compensation/ranks', '/compensation/recruiters', '/compensation/simulator', '/compensation/credits', '/compensation/fees'],
            'Money in and out' => ['/finance/bills', '/finance/receipts', '/finance/agent-billing'],
            'Books' => ['/finance/accounts', '/finance/journals', '/finance/adjustments', '/finance/bank', '/finance/periods', '/finance/books'],
            'Trust, tax and audit' => ['/finance/trust', '/finance/tax', '/finance/statements', '/finance/audit'],
            'Your own money' => ['/my-money', '/my-plan', '/revenue-share', '/my-network', '/my-network/tree', '/plans'],
        ],
        'Settings' => [
            '' => ['/settings/organisation', '/studio/brand', '/settings/billing', '/apps'],
            'Brokerage' => ['/settings/licences', '/settings/roles', '/settings/features', '/settings/network'],
            'Billing' => ['/settings/credits', '/settings/agent-plans', '/settings/partner', '/settings/refer'],
            'Compliance' => ['/settings/fair-housing', '/settings/privacy', '/settings/approvals', '/settings/access-review', '/audit', '/settings/support-access'],
            'Apps' => ['/settings/services'],
            'Getting started' => ['/setup/guide', '/switch', '/setup/import', '/setup/library'],
            'My account' => ['/settings/availability', '/my-assistants', '/help', '/ideas'],
        ],
    ];

    /**
     * UX2: an agent's own pages go where an agent looks for them (sprint 5 gives agents their own menu). Each is
     * [menu, group]; '' = always showing.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const AGENT_PLACES = ['/agent' => ['Dashboard', ''], '/tasks' => ['Dashboard', ''], '/chat' => ['Dashboard', ''], '/insights/me' => ['Dashboard', ''],
        '/insights/plan' => ['Dashboard', ''], '/my-money' => ['Money', ''], '/my-plan' => ['Money', ''], '/revenue-share' => ['Money', ''],
        '/my-network' => ['Money', ''], '/my-network/tree' => ['Money', ''], '/plans' => ['Money', 'Your plan'], '/learn' => ['Team', ''], '/roster/me' => ['Team', ''],
        '/policies' => ['Team', ''], '/directory' => ['Team', ''], '/help' => ['Team', ''], '/settings/my-website' => ['Website & IDX', ''], '/my-blog' => ['Website & IDX', ''],
        '/settings/blog-writer' => ['Website & IDX', '']];

    /** UX2: at most this many pages always show under a main menu; any more go under "More…". */
    private const SHOWN = 5;

    /** UX2: one plain line under each page's name: what it is for (shown in "More…", at the top of the page and in search). */
    private const ABOUT = [
        '/dashboard' => 'What needs you today and your own numbers', '/agent' => 'Your day: what needs you and your own numbers', '/tasks' => 'Your to-do list',
        '/chat' => 'Talk to your agents and staff', '/insights' => 'How the business is doing', '/insights/plan' => 'Your goals for the year',
        '/insights/reports' => 'Every saved report in one place', '/insights/me' => 'Your own results', '/compensation/profitability' => 'What each agent earns the brokerage',
        '/today' => 'Who to call today', '/engage' => 'Nudges that keep agents active',
        '/contacts' => 'Everyone you know: past clients, buyers and sellers', '/leads' => 'New people who asked about a home', '/inbox' => 'Texts and emails in one place',
        '/opportunities' => 'Who is close to buying or selling', '/appointments' => 'Showings and meetings', '/prospector' => 'Find homeowners likely to sell',
        '/network' => 'Send and receive referrals', '/movewise' => 'Help clients plan their move', '/insights/database' => 'Missing details and old contacts',
        '/leads/settings' => 'Who gets each new lead', '/pipelines' => 'The steps a deal goes through', '/settings/custom-fields' => 'Extra boxes on a contact',
        '/deals' => 'Every sale from signed offer to closing day', '/deals/listings' => 'Homes you are selling', '/deals/review' => 'Files waiting for the broker to check',
        '/forms/templates' => 'Fill in and sign contracts', '/deals/money' => 'Commissions due at closing', '/deals/compliance' => 'Checklists every deal must finish',
        '/deals/risk' => 'Deals that may fall through', '/policies' => 'Office rules your agents agree to', '/deals/vendors' => 'Inspectors, lenders and title companies',
        '/deals/playbooks' => 'Steps that repeat on every deal', '/deals/bring-over-files' => 'Move deals from your old system', '/listings' => 'Search homes on the MLS',
        '/pricing' => 'Suggest a list price for a home', '/listings/demand' => 'How many buyers want a home like this', '/list-iq' => 'Get a listing ready for the MLS',
        '/settings/transactions' => 'Checklists, stages and who reviews',
        '/outreach' => 'Emails and texts to many people', '/automations' => 'Messages that send themselves', '/social' => 'Facebook, Instagram and LinkedIn posts',
        '/studio' => 'Flyers and graphics', '/ads' => 'Paid ads on Google and Facebook', '/postcards' => 'Printed mail', '/funnels' => 'One-page sites for an ad',
        '/reviews' => 'Ask clients for reviews', '/marketing-check' => 'What to fix in your marketing', '/settings/brand-voice' => 'How your writing should sound',
        '/settings/website' => 'Your brokerage website', '/settings/mls' => 'Show MLS homes on your website', '/settings/website/blog' => 'News and articles on your website',
        '/settings/ailly' => 'The chat helper on your website', '/settings/website/media' => 'Pictures and videos for your website',
        '/settings/website/areas' => 'A page for each area you serve', '/settings/blog-writer' => 'Writes blog posts for you', '/settings/my-website' => 'Your own agent page',
        '/my-blog' => 'Your own blog posts',
        '/users' => 'Everyone on your team', '/recruiting' => 'Agents you want to hire', '/roster/licenses' => 'Who is licensed and when it expires',
        '/engage/activity' => 'Who is working their leads', '/learn' => 'Short courses and how-to pages', '/roster' => 'Each agent\'s details and joining steps',
        '/directory' => 'Find anyone in the office', '/roster/me' => 'Your licenses and joining steps', '/recruiting/join-page' => 'The page agents sign up on',
        '/recruiting/agents' => 'Agents in your market', '/recruiting/retention' => 'Agents who may leave',
        '/compensation/plans' => 'How each agent is paid', '/finance/payouts' => 'Pay agents after closing', '/compensation/revenue-share' => 'Share paid for bringing in agents',
        '/compensation/network' => 'Who brought in whom', '/finance/invoices' => 'Bills you send', '/compensation/ranks' => 'Levels agents can reach',
        '/compensation/recruiters' => 'Who brought in the most agents', '/compensation/simulator' => 'Try a plan before you use it', '/compensation/credits' => 'Bonuses and credits for agents',
        '/compensation/fees' => 'Desk, transaction and other fees', '/finance/bills' => 'Bills you pay', '/finance/receipts' => 'Money you received',
        '/finance/agent-billing' => 'Fees charged to agents', '/finance/accounts' => 'Your chart of accounts', '/finance/journals' => 'Journal entries',
        '/finance/adjustments' => 'Corrections to the books', '/finance/bank' => 'Match your bank lines', '/finance/periods' => 'Close the month',
        '/finance/books' => 'Send your books to QuickBooks or Xero', '/finance/trust' => 'Escrow money you hold', '/finance/tax' => '1099s and sales tax',
        '/finance/statements' => 'Profit and loss, and balance sheet', '/finance/audit' => 'Files ready for an audit', '/my-money' => 'What you earned, your payouts and your bank details',
        '/my-plan' => 'How you are paid: your commission plan, split and cap', '/revenue-share' => 'Your revenue share', '/my-network' => 'Agents you brought in', '/my-network/tree' => 'Your network as a tree',
        '/plans' => 'Your RightAlly plan',
        '/settings/organisation' => 'Name, address, offices and teams', '/studio/brand' => 'Logo, colors and how your pages look', '/settings/billing' => 'Your RightAlly plan and invoices',
        '/apps' => 'Connect other tools', '/settings/licences' => 'Brokerage licenses', '/settings/roles' => 'Who can do what', '/settings/features' => 'Turn parts on and off, and seats',
        '/settings/network' => 'Your referral settings', '/settings/credits' => 'Credits for AI and texting', '/settings/agent-plans' => 'What agents pay, and who sponsors whom',
        '/settings/partner' => 'What you earn from partners', '/settings/refer' => 'Earn by referring other brokerages', '/settings/fair-housing' => 'Fair housing checks',
        '/settings/privacy' => 'Requests to see or delete personal data', '/settings/approvals' => 'What needs a manager\'s OK', '/settings/access-review' => 'Who has access to what',
        '/audit' => 'Who did what and when', '/settings/support-access' => 'Let RightAlly support help you', '/settings/services' => 'Paid add-on services',
        '/setup/guide' => 'Step-by-step setup', '/switch' => 'Move from your old system', '/setup/import' => 'Bring in contacts and deals', '/setup/library' => 'Templates you can use now',
        '/settings/availability' => 'When you take leads and calls', '/my-assistants' => 'People who work for you', '/help' => 'Guides and support', '/ideas' => 'Suggest an improvement',
    ];

    /**
     * UX2: pages that open from inside another page (no menu entry of their own). Each is shown as a button at the top
     * of its page and under it in "More…", only to people who may open that page.
     *
     * @var array<string, list<array{0: string, 1: string, 2: string}>> page => [title, address, what it is for]
     */
    /** Story 14: pages inside another that only the brokerage's managers can open, so agents are not shown a dead end. */
    // QA 30 Dec (B204): Lead report, MLS check and Review before posting are for managers too.
    private const INSIDE_MANAGERS_ONLY = ['/learn/manage', '/leads/report', '/deals/mls-check', '/studio/review'];

    private const INSIDE = [
        // QA 22 Dec (Lakshmi B145-B147, B154): every item opens the page it names.
        '/insights' => [['Deal reports', '/insights/reports', 'Deals by month, agent and source'], ['Return on spend', '/insights/roi', 'What each lead source earns back']],
        '/contacts' => [['Work list', '/contacts/work', 'Who to call today'],
            ['Duplicates', '/contacts/duplicates', 'Merge contacts entered twice'], ['Ask about contacts', '/contacts/ask', 'Ask a question in plain words'],
            ['Texting consent', '/contacts/texting-consent', 'Who agreed to get texts']],
        '/leads' => [['Lead pond', '/contacts/pond', 'Unclaimed leads any agent can take'], ['Lead report', '/leads/report', 'Where leads come from and how fast agents answer'],
            ['Follow-up plans', '/follow-up-plans', 'Automatic follow-up steps for new leads']],
        '/network' => [['Outside referrals', '/network/outside', 'Referrals to agents outside your brokerage']],
        '/appointments' => [['Coaching sessions', '/appointments/coaching', 'One-to-one coaching on the calendar']],
        '/deals' => [['MLS check', '/deals/mls-check', 'Check a deal against the MLS']],
        '/deals/risk' => [['Audit pack', '/deals/risk/audit-pack', 'Files ready for a state audit']],
        '/forms/templates' => [['Contract forms', '/forms/contract-forms', 'The forms Ally fills for your state, and which are missing'], ['Form libraries', '/forms/libraries', 'Your association forms']],
        '/pricing' => [['Buyer pricing', '/pricing/buyer', 'Price advice for buyers']],
        '/outreach' => [['Calls', '/outreach/calls', 'Call lists and call notes'], ['Market reports', '/outreach/market-reports', 'Monthly market updates for clients'],
            ['Homeowners', '/outreach/homeowners', 'Stay in touch with past buyers'], ['Handwritten cards', '/outreach/cards', 'Notes written by hand and mailed'],
            ['Digital business card', '/settings/my-website#business-card', 'Your card with a QR code'],
            ['Booking page', '/outreach/booking', 'Let clients book a time'], ['Email signature', '/outreach/signature', 'Your branded signature'],
            ['Videos', '/outreach/videos', 'Video messages'], ['Content library', '/outreach/content', 'Ready-made posts and emails']],
        '/automations' => [['Waiting for approval', '/automations/approvals', 'Messages to check before they go']],
        '/studio' => [['Create a design', '/studio/create', 'Start a new flyer or graphic'], ['Content calendar', '/studio/calendar', 'What posts go out when'],
            ['Autopilot', '/studio/autopilot', 'Posts made and scheduled for you'], ['Reels', '/studio/reels', 'Short videos'], ['Photos', '/studio/photos', 'Your photo library'],
            ['Replies', '/studio/replies', 'Answer comments on your posts'], ['Results', '/studio/results', 'How your posts did'],
            ['Review before posting', '/studio/review', 'Posts waiting for a check'], ['Styles', '/studio/styles', 'Your design styles'], ['Voice', '/studio/voice', 'How posts should sound']],
        '/recruiting' => [['Recruiting campaigns', '/recruiting/campaigns', 'Messages to agents you want to hire'], ['Careers page', '/recruiting/careers', 'Your public careers page'],
            ['My story', '/recruiting/my-story', 'Why agents should join you'], ['Agent referrals', '/recruiting/refer', 'Agents who refer other agents'],
            ['Recruiting results', '/recruiting/results', 'Who joined and from where']],
        '/roster/licenses' => [['MLS IDs', '/roster/mls-ids', 'Each agent\'s MLS ID']],
        '/learn' => [['Training pods', '/learn/pods', 'Small study groups'], ['Practice', '/learn/practice', 'Role-play practice with Ally'],
            ['Market training', '/learn/market', 'Local market lessons'], ['Manage courses', '/learn/manage', 'Add your own courses'], ['Launch plan', '/learn/launch', 'First 90 days for new agents']],
        '/finance/tax' => [['File 1099s', '/finance/tax/tin-file', 'Send 1099s to the IRS']],
        '/settings/ailly' => [['Assistant history', '/settings/ailly/history', 'Chats your website assistant had']],
        '/apps' => [['API', '/settings/api', 'Keys for developers'], ['Texting', '/settings/texting', 'Texting number and rules'],
            ['Email marketing', '/settings/email-marketing', 'Connect your email tool'], ['GoHighLevel campaigns', '/settings/ghl-campaigns', 'Connect GoHighLevel']],
        '/settings/availability' => [['Profile', '/settings/profile', 'Your name, photo and phone'], ['Security', '/settings/security', 'Password, passkeys and two-step sign-in'],
            ['Appearance', '/settings/appearance', 'Light or dark screen']],
        '/help' => [['Notifications', '/notifications', 'Everything that needs you']],
    ];

    /** MN3: tab names in the words brokers use (the page itself is unchanged). */
    private const TENANT_TITLES = ['/inbox' => 'Messages', '/opportunities' => 'Pipeline', '/today' => 'Call list', '/deals' => 'All transactions', '/deals/review' => 'Compliance review', '/deals/compliance' => 'Checklists', '/forms/templates' => 'Forms and e-sign',
        '/outreach' => 'Campaigns', '/movewise' => 'Movewise leads', '/insights/database' => 'Database health', '/listings' => 'MLS search', '/deals/listings' => 'My listings',
        '/roster' => 'Licenses and onboarding', '/roster/licenses' => 'License expiry dates', '/recruiting/retention' => 'Retention', '/learn' => 'Training', '/compensation/plans' => 'Commission plans', '/settings/ailly' => 'Website assistant',
        '/settings/mls' => 'MLS / IDX', '/settings/network' => 'Referral network settings', '/plans' => 'Plans and fees',
        // UX2: plain names for what a page does.
        '/studio' => 'Designs', '/funnels' => 'Funnels'];  // QA 30 Dec (B214): the same name as the page

    /**
     * HQ1: the HQ console's main menus, like a brokerage's: each opens a page whose tabs are its pages. Every HQ page is
     * placed here (a test fails when one is not); detail pages, "new" forms and downloads open from these pages.
     *
     * @var array<string, list<string>> menu => addresses, in tab order
     */
    private const HQ_MENUS = [
        'Today' => ['/hq/today', '/hq/dashboard'],
        'Customers' => ['/hq/tenants', '/hq/signups', '/hq/licence-data', '/hq/go-live', '/hq/health-checks', '/hq/texting'],
        'Support' => ['/hq/support', '/hq/support/videos', '/hq/cards'],
        'Billing' => ['/hq/packages', '/hq/billing', '/hq/credits', '/hq/affiliates', '/hq/payments', '/hq/payout-rails'],
        'Websites and MLS' => ['/hq/website', '/hq/content', '/hq/sites', '/hq/mls', '/hq/mls/search', '/hq/mls/photos-places', '/hq/idx'],
        'Movewise' => ['/hq/movewise', '/hq/movewise/program', '/hq/movewise/money', '/hq/movewise/launch'],
        'Products' => ['/hq/network', '/hq/studio', '/hq/ideas'],
        'AI' => ['/hq/ai', '/hq/ai/quality', '/hq/ai/cost'],
        'Connections' => ['/hq/services', '/hq/messaging', '/hq/connect', '/hq/apps', '/hq/partners'],
        'System' => ['/hq/watchtower', '/hq/cells'],
        'Settings' => ['/users', '/hq/roles', '/hq/controls', '/hq/switches'],
    ];

    /** HQ1: tab names in the HQ console. */
    private const HQ_TITLES = ['/hq/today' => 'To do', '/hq/dashboard' => 'Numbers', '/hq/tenants' => 'All brokerages', '/hq/support' => 'Inbox', '/hq/billing' => 'Pricing', '/hq/packages' => 'Packages',
        '/hq/credits' => 'Credits', '/hq/sites' => 'Brokerage websites', '/hq/movewise' => 'Overview', '/hq/movewise/program' => 'Agents', '/hq/movewise/money' => 'Money',
        '/hq/movewise/launch' => 'Launch', '/hq/ai' => 'Gateway', '/hq/ai/quality' => 'Quality', '/hq/ai/cost' => 'Cost', '/users' => 'HQ team', '/hq/roles' => 'Roles'];

    /** MN3: an agent's own wording. */
    private const AGENT_TITLES = ['/deals' => 'My transactions', '/deals/listings' => 'My listings',
        // UX2 (sprint 5): an agent's money pages, named for what is on them.
        '/my-network' => 'My network', '/my-network/tree' => 'My network tree', '/my-money' => 'My money', '/my-plan' => 'My commission plan', '/plans' => 'My subscription',
        '/settings/my-website' => 'My page', '/insights/me' => 'My numbers'];

    /** UX2 (sprint 5): an agent's main menus, in an agent's words (the key stays the same for guides and icons). */
    private const AGENT_LABELS = ['Website & IDX' => 'My website', 'Team' => 'Learn and help', 'Money' => 'My money'];

    /** UX2: the order of the main menus. */
    private const TENANT_ORDER = ['Dashboard', 'CRM', 'Transactions', 'Marketing', 'Website & IDX', 'Team', 'Money', 'Settings'];

    /** Dec 2026: everyday words people search for, so a page is found by more than its menu name. */
    private const KEYWORDS = [
        '/hq/watchtower' => 'watchtower monitoring errors problems incidents uptime downtime alerts sentry health server',
        '/hq/cells' => 'databases cells shards servers', '/hq/today' => 'todo tasks waiting', '/hq/dashboard' => 'numbers kpi metrics revenue mrr',
        '/hq/tenants' => 'brokerages customers tenants clients accounts', '/hq/signups' => 'signups new brokerages onboarding',
        '/hq/licence-data' => 'license licence records state data', '/hq/go-live' => 'go live launch domains', '/hq/health-checks' => 'health check brokerage preview',
        '/hq/support' => 'support tickets inbox help', '/hq/billing' => 'pricing prices plans', '/hq/packages' => 'packages plans modules',
        '/hq/credits' => 'credits ai credits wallet', '/hq/affiliates' => 'affiliates referral commission partners', '/hq/payments' => 'payments stripe keys test live',
        '/hq/payout-rails' => 'payouts dwolla modern treasury', '/hq/website' => 'rightally website landing pages cms', '/hq/content' => 'content articles blog seo aeo',
        '/hq/mls' => 'mls boards idx feeds', '/hq/idx' => 'idx mls boards requests connectors spark repliers', '/hq/ai' => 'ai gateway models providers routes usage red team claude anthropic chatgpt openai gemini keys',
        '/hq/ai/quality' => 'ai quality tests evals scores', '/hq/ai/cost' => 'ai cost spend budget', '/hq/services' => 'outside services keys integrations',
        '/hq/messaging' => 'email text sms messaging', '/hq/connect' => 'connect apps marketplace crm', '/hq/switches' => 'switches feature flags on off',
        '/hq/controls' => 'controls security csp', '/hq/roles' => 'roles permissions staff access', '/users' => 'team staff users people',
        '/contacts' => 'crm people clients leads database', '/leads' => 'new leads enquiries', '/deals' => 'transactions deals closings pipeline',
        '/settings/my-website' => 'my page profile website agent page business card video', '/network' => 'referrals network outside referrals',
        '/settings/ailly' => 'ally assistant chatbot chat bot website chat answers questions', '/outreach' => 'email signature campaigns texts emails',
        // QA 17 Dec (Lakshmi B054): the brand kit is where the logo and colors live.
        '/studio/brand' => 'brand kit logo logos colors colours color colour brand fonts', '/settings/website' => 'website builder design theme colors header footer',
    ];

    /** @var list<NavItem> */
    private array $items = [];

    /** @var list<array{page: string, title: string, href: string, words: string}> tabs and sections inside pages, for search */
    private array $places = [];

    /** @var array<string, \Closure(User): int> how many things wait on a page, shown as a number on its menu */
    private array $badges = [];

    /**
     * A number on a page's menu entry (e.g. new leads waiting for a reply on CRM). Counted for the person viewing; a
     * failing count shows no number rather than breaking the menu.
     *
     * @param  \Closure(User): int  $count
     */
    public function badge(string $href, \Closure $count): void
    {
        $this->badges[$href] = $count;
    }

    private function badgeFor(User $user, string $href): ?int
    {
        if (! isset($this->badges[$href])) {
            return null;
        }
        try {
            return max(0, ($this->badges[$href])($user));
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * UX2: what is waiting for this person on the pages they may open (new leads, files to review…), most first.
     *
     * @return list<array{href: string, count: int}>
     */
    public function waiting(User $user): array
    {
        $out = [];
        foreach ($this->visible($user) as $item) {
            $n = $this->badgeFor($user, $item->href);
            if ($n !== null && $n > 0) {
                $out[] = ['href' => $item->href, 'count' => $n];
            }
        }
        usort($out, fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return $out;
    }

    public function add(NavItem $item): void
    {
        $this->items[] = $item;
    }

    /**
     * @return list<array{key: string, label: string, items: list<array{title: string, href: string, icon: string, mobile: bool, section?: string, badge?: int, more?: string, about?: string, inside?: list<array{title: string, href: string, about: string}>}>}>
     */
    public function for(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        $visible = $this->visible($user);

        $hq = $user->kind === UserKind::HqStaff;
        $agent = in_array($user->kind, [UserKind::Agent, UserKind::Assistant], true);
        $place = fn (NavItem $item): array => $hq ? self::hqPlace($item) : self::tenantPlace($item, $agent);
        usort($visible, fn (NavItem $a, NavItem $b): int => [$place($a)[2], $place($a)[3], $a->title] <=> [$place($b)[2], $place($b)[3], $b->title]);

        $groups = [];
        foreach ($visible as $item) {
            [$menu, $section] = $place($item);
            $title = $hq ? (self::HQ_TITLES[$item->href] ?? $item->title) : ($agent ? (self::AGENT_TITLES[$item->href] ?? self::TENANT_TITLES[$item->href] ?? $item->title) : (self::TENANT_TITLES[$item->href] ?? $item->title));
            $groups[$menu][] = ['title' => $title, 'href' => $item->href, 'icon' => $item->icon, 'mobile' => $item->mobile]
                + ($hq ? ($section !== '' ? ['section' => $section] : []) : self::tenantExtras($item->href, $section, $agent))
                // HQ3: how many things are waiting, on Today › To do.
                + ($hq && $item->href === '/hq/today' ? ['badge' => self::todoCount($user)] : [])
                + (! $hq && ($n = $this->badgeFor($user, $item->href)) !== null ? ['badge' => $n] : []);
        }

        $out = [];
        foreach ($groups as $label => $items) {
            // UX2: at most five pages always show under a brokerage menu; any more go under "More…".
            if (! $hq) {
                $shown = 0;
                foreach ($items as $i => $one) {
                    if (! isset($one['more']) && ++$shown > self::SHOWN) {
                        $items[$i]['more'] = 'More pages';
                    }
                }
            }
            $label = (string) $label;
            // MN3: `key` stays in English (the help guide and icons use it); `label` may be translated.
            $out[] = ['key' => $label, 'label' => $agent ? (self::AGENT_LABELS[$label] ?? $label) : $label, 'items' => $items];
        }

        // Simple mode (SM1): a short menu of the pages used most, from the pages this person can open.
        // Otherwise the full menu, in Spanish for people who chose it (PW1).
        return SimpleMode::on($user) ? SimpleMode::menu($out, SimpleMode::locale($user)) : NavWords::translate($out, SimpleMode::locale($user));
    }

    /**
     * The pages this person may open, before Simple mode shortens the menu.
     *
     * @return array<int, NavItem>
     */
    private function visible(User $user): array
    {
        $switches = app(FeatureSwitches::class);
        $assistants = app(AgentAssistants::class);

        return array_filter($this->items, fn (NavItem $item): bool => ($item->kinds === [] || in_array($user->kind, $item->kinds, true))
            && ($item->ability === null || Gate::forUser($user)->allows($item->ability))
            && $switches->allowsPath($user, $item->href) // FL1: switched-off areas and seats
            && $assistants->allowsPath($user, $item->href) // AG1: an assistant's preset
            && RecruiterArea::allows($user, $item->href) // RC1: a recruiter's own area only
            // HQ2: HQ staff see HQ's pages only (never a brokerage's), as far as their HQ role allows.
            && ($user->kind !== UserKind::HqStaff || ((str_starts_with($item->href, '/hq/') || in_array($item->href, self::hqAddresses(), true))
                && HqAccess::canSee($user, $item->href))));
    }

    /**
     * Dec 2026 (owner's request): what the search box finds besides records. Every page the person may open, by its
     * title, its menu ("System" finds System health), its former name or an everyday word ("watchtower", "errors"),
     * plus tabs and sections inside pages (place()), each only when its page is open to them.
     *
     * @return list<array{title: string, subtitle: string|null, href: string}>
     */
    public function find(User $user, string $q, int $limit): array
    {
        $q = mb_strtolower(trim($q));
        $hq = $user->kind === UserKind::HqStaff;
        $agent = in_array($user->kind, [UserKind::Agent, UserKind::Assistant], true);
        $pages = [];
        $inside = [];
        foreach ($this->visible($user) as $item) {
            [$menu, $section] = $hq ? self::hqPlace($item) : self::tenantPlace($item, $agent);
            $title = $hq ? (self::HQ_TITLES[$item->href] ?? $item->title) : ($agent ? (self::AGENT_TITLES[$item->href] ?? self::TENANT_TITLES[$item->href] ?? $item->title) : (self::TENANT_TITLES[$item->href] ?? $item->title));
            // UX2: a brokerage page says where it is in the new menu ("CRM › More › Setup") and what it is for.
            $where = $hq ? $menu.($section !== '' ? ' › '.$section : '') : $menu.($section !== '' ? ' › More › '.$section : '');
            $pages[$item->href] = ['title' => $title, 'name' => $item->title, 'where' => $where, 'words' => $item->title.' '.(self::KEYWORDS[$item->href] ?? '').' '.(self::ABOUT[$item->href] ?? '')];
            foreach ($hq ? [] : (self::INSIDE[$item->href] ?? []) as [$inTitle, $inHref, $inAbout]) {
                if ($agent && in_array($inHref, self::INSIDE_MANAGERS_ONLY, true)) {
                    continue;
                }
                $inside[] = ['page' => $item->href, 'title' => $inTitle, 'href' => $inHref, 'words' => $inAbout];
            }
        }
        $hits = [];
        foreach ($pages as $href => $p) {
            // QA 15 Dec (Lakshmi B007): a page renamed in the menu ("Website assistant") is found by its own name too
            // ("Ally assistant"), as well as one that starts with the words typed.
            $score = max(self::score($q, $p['title'], $p['where'].' '.$p['words']), self::score($q, $p['name'], ''));
            if ($score > 0) {
                $hits[] = [$score, ['title' => $p['title'], 'subtitle' => $p['where'], 'href' => $href]];
            }
        }
        foreach ([...$this->places, ...$inside] as $place) {
            $page = $pages[$place['page']] ?? null;
            if ($page === null) {
                continue;
            }
            $score = max(self::score($q, $place['title'], $page['title'].' '.$page['where'].' '.$page['words'].' '.$place['words']), self::score($q, $page['name'], '') - 1);
            if ($score > 0) {
                $hits[] = [$score - 1, ['title' => $page['title'].' › '.$place['title'], 'subtitle' => $page['where'], 'href' => $place['href']]];
            }
        }
        usort($hits, fn (array $a, array $b): int => $b[0] <=> $a[0]);

        return array_slice(array_column($hits, 1), 0, $limit);
    }

    /** 4: the name starts with it; 3: a word in the name does; 2: the name has it; 1: its menu or everyday words do. */
    private static function score(string $q, string $title, string $words): int
    {
        $t = mb_strtolower($title);

        if ($q === '') {
            return 0;
        }

        return match (true) {
            str_starts_with($t, $q) => 4,
            str_contains(' '.$t, ' '.$q) => 3,
            str_contains($t, $q) => 2,
            str_contains(mb_strtolower($words), $q) => 1,
            self::allWords($q, $t.' '.mb_strtolower($words)) => 1,
            default => 0,
        };
    }

    /**
     * QA 19 Dec (Dinakar BUG-041): "payouts" and "commission plans" find the pages: every word of the search, plural
     * or not, appears in the page's name or everyday words.
     */
    private static function allWords(string $q, string $hay): bool
    {
        $words = array_values(array_filter(preg_split('/\s+/', $q) ?: [], fn (string $w): bool => mb_strlen($w) >= 3));
        if ($words === []) {
            return false;
        }
        foreach ($words as $w) {
            $stem = (string) preg_replace(['/ies$/', '/(ss)$/', '/(?<!s)s$/'], ['y', '$1', ''], $w);
            if (! str_contains($hay, $stem)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A tab or section inside a page, found by search and opened directly (a "?tab=" or "#section" address). Shown
     * only to people who may open the page itself.
     */
    public function place(string $page, string $title, string $href, string $words = ''): void
    {
        $this->places[] = ['page' => $page, 'title' => $title, 'href' => $href, 'words' => $words];
    }

    /**
     * Where a brokerage's page goes: [menu, section, menu position, position within the menu].
     *
     * @return array{0: string, 1: string, 2: int, 3: int}
     */
    private static function tenantPlace(NavItem $item, bool $agent): array
    {
        $order = fn (string $menu): int => (int) array_search($menu, self::TENANT_ORDER, true);
        if ($agent && isset(self::AGENT_PLACES[$item->href])) {
            [$menu, $group] = self::AGENT_PLACES[$item->href];

            return [$menu, $group, $order($menu), -100 + (int) array_search($item->href, array_keys(self::AGENT_PLACES), true)];
        }
        $n = 0;
        foreach (self::TENANT_MENUS as $menu => $groups) {
            foreach ($groups as $group => $paths) {
                foreach ($paths as $path) {
                    if ($path === $item->href) {
                        return [$menu, $group, $order($menu), $n];
                    }
                    $n++;
                }
            }
        }

        // Not placed yet: Settings › More, so nothing ever disappears from the menu.
        return ['Settings', 'Other pages', $order('Settings'), 10_000 + $item->order];
    }

    /**
     * UX2: a brokerage page as the menu sends it: its name, its group under "More…" ('' = always showing), what it is
     * for, and the pages that open from inside it.
     *
     * @return array{more?: string, about?: string, inside?: list<array{title: string, href: string, about: string}>}
     */
    private static function tenantExtras(string $href, string $group, bool $agent = false): array
    {
        $inside = [];
        foreach (self::INSIDE[$href] ?? [] as [$title, $address, $about]) {
            if ($agent && in_array($address, self::INSIDE_MANAGERS_ONLY, true)) {
                continue;
            }
            $inside[] = ['title' => $title, 'href' => $address, 'about' => $about];
        }

        return ($group !== '' ? ['more' => $group] : []) + (isset(self::ABOUT[$href]) ? ['about' => self::ABOUT[$href]] : []) + ($inside !== [] ? ['inside' => $inside] : []);
    }

    /**
     * UX2: every page that opens from inside another (for the test that each is a real page).
     *
     * @return list<string>
     */
    public static function insideAddresses(): array
    {
        return array_merge(...array_map(fn (array $pages): array => array_column($pages, 1), array_values(self::INSIDE)));
    }

    /**
     * HQ1: where an HQ page goes: [menu, section, menu position, position within the menu].
     *
     * @return array{0: string, 1: string, 2: int, 3: int}
     */
    private static function hqPlace(NavItem $item): array
    {
        $index = 0;
        foreach (self::HQ_MENUS as $menu => $paths) {
            $at = array_search($item->href, $paths, true);
            if ($at !== false) {
                return [$menu, '', $index, (int) $at];
            }
            $index++;
        }

        // Not placed yet: Settings › More, so nothing ever disappears from the menu.
        return ['Settings', 'More', $index, 10_000 + $item->order];
    }

    private static function todoCount(User $user): int
    {
        try {
            return (int) array_sum(array_column(HqDashboardController::mine($user, app(HqDashboard::class)), 'count'));
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * HQ1: every address the HQ menus place (for the test that no HQ page is left out).
     *
     * @return list<string>
     */
    public static function hqAddresses(): array
    {
        return array_merge(...array_values(self::HQ_MENUS));
    }
}
