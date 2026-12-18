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
     * MN3: a brokerage's main menus, in the words brokers already use (CRM, Transactions, Commissions, Accounting…)
     * and in the order they are used, daily first. Each main menu opens a page whose tabs are its pages; a section
     * label groups tabs where a menu holds many (Accounting, Settings). Pages are placed by their address, so modules
     * keep registering items as before; the order here is the order of the tabs.
     *
     * @var array<string, array<string, list<string>>> menu => section ('' for none) => addresses
     */
    private const TENANT_MENUS = [
        'Dashboard' => ['' => ['/dashboard', '/agent', '/today', '/engage', '/tasks', '/chat']],
        // Owner's request (Dec 2026): the four used every day first (Contacts, Messages, Pipeline, Leads); the rest under More.
        'CRM' => ['' => ['/contacts', '/inbox', '/opportunities', '/leads', '/appointments', '/outreach', '/movewise', '/automations', '/prospector', '/insights/database', '/network']],
        'Listings' => ['' => ['/listings', '/deals/listings', '/pricing', '/listings/demand', '/list-iq']],
        'Transactions' => ['' => ['/deals', '/deals/review', '/deals/risk', '/deals/compliance', '/forms/templates', '/deals/vendors', '/deals/money', '/deals/playbooks',
            '/deals/bring-over-files', '/policies', '/settings/transactions']],
        'Marketing' => ['' => ['/studio', '/social', '/ads', '/postcards', '/funnels', '/reviews', '/marketing-check', '/settings/brand-voice']],
        'Website & IDX' => ['' => ['/settings/website', '/settings/my-website', '/my-blog', '/settings/website/blog', '/settings/blog-writer', '/settings/website/media', '/settings/website/areas',
            '/settings/ailly', '/settings/mls']],
        'Agents' => ['' => ['/users', '/roster', '/roster/licenses', '/recruiting', '/recruiting/join-page', '/recruiting/agents', '/recruiting/retention', '/engage/activity', '/learn', '/directory']],
        'Commissions' => ['' => ['/compensation/plans', '/compensation/ranks', '/compensation/network', '/compensation/recruiters', '/compensation/revenue-share', '/finance/payouts', '/compensation/fees', '/compensation/simulator', '/compensation/credits']],
        'My commissions' => ['' => ['/my-network', '/my-network/tree', '/my-money', '/my-plan', '/revenue-share', '/plans']], // AG1b: Overview first, each tab says what it holds
        'Accounting' => [
            'Money in and out' => ['/finance/receipts', '/finance/agent-billing', '/finance/invoices', '/finance/bills'],
            'Books' => ['/finance/accounts', '/finance/journals', '/finance/adjustments', '/finance/bank', '/finance/periods', '/finance/books'],
            'Trust, tax and audit' => ['/finance/trust', '/finance/tax', '/finance/statements', '/finance/audit'],
        ],
        'Reports' => ['' => ['/insights', '/insights/me', '/insights/reports', '/compensation/profitability', '/insights/plan']],
        'Training' => ['' => ['/learn', '/roster/me', '/policies', '/directory']],
        'Settings' => [
            'Brokerage' => ['/settings/licences', '/settings/organisation', '/settings/roles', '/settings/features', '/settings/custom-fields', '/leads/settings', '/pipelines', '/settings/network'],
            'Billing' => ['/settings/billing', '/settings/credits', '/settings/agent-plans', '/settings/partner', '/settings/refer'],
            'Compliance' => ['/settings/fair-housing', '/settings/privacy', '/settings/approvals', '/settings/access-review', '/audit', '/settings/support-access'],
            'Apps' => ['/apps', '/settings/services'],
            'Getting started' => ['/setup/guide', '/switch', '/setup/import', '/setup/library'],
            'My account' => ['/settings/availability', '/my-assistants', '/help', '/ideas'],
        ],
    ];

    /** MN3: agents learn and earn in their own main menus (owners find these pages under Agents and Transactions). */
    private const AGENT_MENUS = ['/learn' => 'Training', '/directory' => 'Training', '/policies' => 'Training', '/roster/me' => 'Training',
        '/settings/my-website' => 'Marketing', '/my-blog' => 'Marketing', '/settings/blog-writer' => 'Marketing'];

    /** MN3: tab names in the words brokers use (the page itself is unchanged). */
    private const TENANT_TITLES = ['/inbox' => 'Messages', '/opportunities' => 'Pipeline', '/today' => 'Call list', '/deals' => 'All transactions', '/deals/review' => 'Compliance review', '/deals/compliance' => 'Checklists', '/forms/templates' => 'Forms and e-sign',
        '/outreach' => 'Campaigns', '/movewise' => 'Movewise leads', '/insights/database' => 'Database health', '/listings' => 'MLS search', '/deals/listings' => 'My listings',
        '/roster' => 'Licenses and onboarding', '/roster/licenses' => 'License expiry dates', '/recruiting/retention' => 'Retention', '/learn' => 'Training', '/compensation/plans' => 'Commission plans', '/settings/ailly' => 'Website assistant',
        '/settings/mls' => 'MLS / IDX', '/settings/network' => 'Referral network settings', '/plans' => 'Plans and fees'];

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
        // AG1b: the agent's My commissions tabs, named for what is on them.
        '/my-network' => 'Overview', '/my-money' => 'Payouts and bank', '/my-plan' => 'My commission plan', '/plans' => 'My subscription'];

    /** MN3: the order of the main menus. */
    private const TENANT_ORDER = ['Dashboard', 'CRM', 'Listings', 'Transactions', 'Marketing', 'Website & IDX', 'Agents', 'Commissions', 'My commissions', 'Accounting',
        'Reports', 'Training', 'Settings'];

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

    public function add(NavItem $item): void
    {
        $this->items[] = $item;
    }

    /**
     * @return list<array{key: string, label: string, items: list<array{title: string, href: string, icon: string, mobile: bool, section?: string, badge?: int}>}>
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
            $groups[$menu][] = ['title' => $title, 'href' => $item->href, 'icon' => $item->icon, 'mobile' => $item->mobile] + ($section !== '' ? ['section' => $section] : [])
                // HQ3: how many things are waiting, on Today › To do.
                + ($hq && $item->href === '/hq/today' ? ['badge' => self::todoCount($user)] : [])
                + (! $hq && ($n = $this->badgeFor($user, $item->href)) !== null ? ['badge' => $n] : []);
        }

        $out = [];
        foreach ($groups as $label => $items) {
            $label = (string) $label;
            // MN3: `key` stays in English (the help guide and icons use it); `label` may be translated.
            $out[] = ['key' => $label, 'label' => $label, 'items' => $items];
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
        foreach ($this->visible($user) as $item) {
            [$menu, $section] = $hq ? self::hqPlace($item) : self::tenantPlace($item, $agent);
            $title = $hq ? (self::HQ_TITLES[$item->href] ?? $item->title) : ($agent ? (self::AGENT_TITLES[$item->href] ?? self::TENANT_TITLES[$item->href] ?? $item->title) : (self::TENANT_TITLES[$item->href] ?? $item->title));
            $pages[$item->href] = ['title' => $title, 'name' => $item->title, 'where' => $menu.($section !== '' ? ' › '.$section : ''), 'words' => $item->title.' '.(self::KEYWORDS[$item->href] ?? '')];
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
        foreach ($this->places as $place) {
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
            default => 0,
        };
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
        if ($agent && isset(self::AGENT_MENUS[$item->href])) {
            $menu = self::AGENT_MENUS[$item->href];
            $at = array_search($item->href, self::TENANT_MENUS[$menu][''], true);

            return [$menu, '', (int) array_search($menu, self::TENANT_ORDER, true), $at === false ? 999 : (int) $at];
        }
        $n = 0;
        foreach (self::TENANT_MENUS as $menu => $sections) {
            if ($menu === 'Training' || ($agent && $menu === 'Agents' && in_array($item->href, ['/learn', '/directory'], true))) {
                continue;
            }
            foreach ($sections as $section => $paths) {
                foreach ($paths as $path) {
                    if ($path === $item->href) {
                        return [$menu, $section, (int) array_search($menu, self::TENANT_ORDER, true), $n];
                    }
                    $n++;
                }
            }
        }

        // Not placed yet: Settings › More, so nothing ever disappears from the menu.
        return ['Settings', 'More', (int) array_search('Settings', self::TENANT_ORDER, true), 10_000 + $item->order];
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
