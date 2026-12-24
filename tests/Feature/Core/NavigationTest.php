<?php

declare(strict_types=1);

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Navigation\NavigationRegistry;
use Modules\Core\Navigation\NavItem;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;

beforeEach(fn () => $this->onTenantHost('acme'));

/** @return list<string> titles visible to the user */
function menuFor(User $user): array
{
    return collect(app(NavigationRegistry::class)->for($user))->flatMap(fn ($g) => array_column($g['items'], 'title'))->all();
}

it('shows owners the dashboard, people and finance', function (): void {
    expect(menuFor(User::factory()->owner()->create()))->toBe(['Dashboard', 'Tasks', 'Team chat', 'Numbers', 'Reports', 'Profitability', 'Call list', 'Game plan', 'Contacts', 'Leads', 'Messages', 'Pipeline', 'Appointments', 'Prospector', 'Referral network', 'Movewise leads', 'Database health', 'Lead routing', 'Pipelines', 'Custom fields', 'All transactions', 'My listings', 'Compliance review', 'Forms and e-sign', 'Money coming in', 'Checklists', 'Risk', 'Policies', 'Vendors', 'Playbooks', 'Bring over old files', 'MLS search', 'CMA and estimates', 'Buyer demand', 'List-IQ', 'Transaction settings', 'Campaigns', 'Automations', 'Social posts', 'Designs', 'Ads', 'Postcards', 'Landing pages', 'Reviews', 'Marketing check', 'Brand voice', 'Website builder', 'MLS / IDX', 'Blog', 'Website assistant', 'Photos and videos', 'Communities', 'AI blog writer', 'People', 'Recruiting', 'License expiry dates', 'Agent activity', 'Training', 'Licenses and onboarding', 'Directory', 'Join page', 'Agent database', 'Retention', 'Commission plans', 'Payouts', 'Revenue share', 'Network tree', 'Invoices', 'Ranks', 'Recruiters', 'Commission calculator', 'Credits', 'Fees', 'Bills', 'Money received', 'Agent billing', 'Chart of accounts', 'Journals', 'Adjustments', 'Bank reconciliation', 'Month-end close', 'Books (QuickBooks, Xero)', 'Trust reconciliation', 'Tax (1099)', 'Profit and loss', 'Audit pack', 'Offices and teams', 'Brand and colors', 'Billing', 'Apps', 'Licenses', 'Roles', 'Features and seats', 'Referral network settings', 'RightAlly credits', 'Agent plans', 'Partner earnings', 'Refer a brokerage', 'Fair Housing', 'Privacy requests', 'Approvals', 'Access review', 'Audit log', 'Support access', 'Outside services', 'Guided setup', 'Switch to RightAlly', 'Bring your old files', 'Ready-made library', 'My availability', 'Help', 'Suggest an idea']);
});

it('shows agents only their own pages', function (): void {
    expect(menuFor(User::factory()->create()))->toBe(['Today', 'Tasks', 'Team chat', 'My numbers', 'Business planner', 'Reports', 'Call list', 'Game plan', 'Contacts', 'Leads', 'Messages', 'Pipeline', 'Appointments', 'Prospector', 'Referral network', 'Movewise leads', 'Database health', 'My transactions', 'My listings', 'Vendors', 'Playbooks', 'MLS search', 'CMA and estimates', 'Buyer demand', 'List-IQ', 'Campaigns', 'Social posts', 'Designs', 'Ads', 'Postcards', 'Landing pages', 'Reviews', 'Marketing check', 'My page', 'My blog', 'AI blog writer', 'Training', 'My licenses and onboarding', 'Policies', 'Directory', 'Help', 'My money', 'My commission plan', 'Revenue share', 'My network', 'My network tree', 'Brand and colors', 'Apps', 'RightAlly credits', 'My availability', 'My assistants', 'Suggest an idea'])
        ->and(menuFor(User::factory()->assistantOf(User::factory()->create())->create()))->toBe(['Today', 'Tasks', 'Team chat', 'Call list', 'Contacts', 'Messages', 'Pipeline', 'My transactions', 'MLS search', 'Campaigns', 'Training', 'Policies', 'Help', 'Suggest an idea']);
});

it('shows staff the dashboard but not owner-only pages', function (): void {
    expect(menuFor(User::factory()->staff()->create()))->toBe(['Dashboard', 'Tasks', 'Team chat', 'Numbers', 'Reports', 'Call list', 'Contacts', 'Leads', 'Messages', 'Pipeline', 'Custom fields', 'All transactions', 'My listings', 'Compliance review', 'Forms and e-sign', 'Money coming in', 'Checklists', 'Risk', 'Policies', 'Vendors', 'Playbooks', 'Bring over old files', 'MLS search', 'Buyer demand', 'Transaction settings', 'Campaigns', 'Automations', 'Social posts', 'Designs', 'Ads', 'Postcards', 'Landing pages', 'Reviews', 'Marketing check', 'Website builder', 'Blog', 'Website assistant', 'Photos and videos', 'Communities', 'AI blog writer', 'License expiry dates', 'Agent activity', 'Training', 'Licenses and onboarding', 'Directory', 'Brand and colors', 'Apps', 'RightAlly credits', 'Approvals', 'Switch to RightAlly', 'Ready-made library', 'My availability', 'Help', 'Suggest an idea']);
});

it('shows HQ staff the HQ console and people', function (): void {
    config(['core.hq_host' => 'app.rightally.io']);
    $this->artisan('tenants:bootstrap-hq');
    $hq = Tenant::query()->where('type', 'hq')->sole();
    $staff = app(TenantContext::class)->runAs($hq, fn () => User::factory()->hqStaff()->create());

    // HQ1: main menus with tabs, like a brokerage's, in the order HQ works; Settings pinned last.
    $groups = collect(app(NavigationRegistry::class)->for($staff))->mapWithKeys(fn (array $g): array => [$g['label'] => array_column($g['items'], 'title')])->all();
    expect($groups)->toBe([
        'Today' => ['To do', 'Numbers'],
        'Customers' => ['All brokerages', 'Sign-ups', 'License data', 'Go-live', 'Health checks', 'Texting approvals'],
        'Support' => ['Inbox', 'Help videos', 'Card orders'],
        'Billing' => ['Packages', 'Pricing', 'Credits', 'Referral program', 'Payments', 'Payout rails'],
        'Websites and MLS' => ['RightAlly website', 'Content desk', 'Brokerage websites', 'MLS connections', 'MLS search', 'Photos and places', 'IDX coverage'],
        'Movewise' => ['Overview', 'Agents', 'Money', 'Launch'],
        'Products' => ['Referral network', 'Ally Studio', 'Ideas'],
        'AI' => ['Gateway', 'Quality', 'Cost'],
        'Connections' => ['Outside services', 'Texts and calls', 'Connect setup', 'App demand', 'Partner apps'],
        'System' => ['System health', 'Cells'],
        'Settings' => ['HQ team', 'Roles', 'Security controls', 'Feature switches'],
    ]);
});

it('lets modules add items, grouped and ordered', function (): void {
    app(NavigationRegistry::class)->add(new NavItem('Grow', 'Open houses', '/open-houses', 'users', 1, kinds: [UserKind::Agent]));

    $groups = app(NavigationRegistry::class)->for(User::factory()->create());

    // UX2: a brokerage's menu is its main menus; a page not placed yet goes to Settings › More, so nothing disappears.
    // Sprint 5: an agent's menus are named in an agent's words; the keys stay the same.
    expect(array_column($groups, 'label'))->toBe(['Dashboard', 'CRM', 'Transactions', 'Marketing', 'My website', 'Learn and help', 'My money', 'Settings'])
        ->and(array_column($groups, 'key'))->toBe(['Dashboard', 'CRM', 'Transactions', 'Marketing', 'Website & IDX', 'Team', 'Money', 'Settings'])
        ->and($groups[1]['items'][0]['title'])->toBe('Contacts')
        ->and(end($groups)['items'])->toContain(['title' => 'Open houses', 'href' => '/open-houses', 'icon' => 'users', 'mobile' => false, 'more' => 'Other pages']);
});

it('shares the brokerage name and the menu with every page', function (): void {
    $owner = User::factory()->owner()->create();

    $this->actingAs($owner)->get('/users')->assertInertia(fn (Assert $page) => $page
        ->where('tenant.name', $this->hostTenant?->name)
        ->where('tenant.isHq', false)
        ->where('navigation.0.label', 'Dashboard')
        ->where('navigation.0.key', 'Dashboard')
        ->where('navigation.0.items.0.href', '/dashboard'));
});

it('shares no menu with guests', function (): void {
    $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('navigation', []));
});

it('opens each brokerage menu on at most five everyday pages, the rest under More, each saying what it is for (UX2)', function (): void {
    foreach ([User::factory()->owner()->create(), User::factory()->staff()->create(), User::factory()->create()] as $user) {
        foreach (app(NavigationRegistry::class)->for($user) as $group) {
            $shown = array_filter($group['items'], fn (array $i): bool => ! isset($i['more']));
            expect(count($shown))->toBeLessThanOrEqual(5, $group['label']);
        }
    }

    $owner = collect(app(NavigationRegistry::class)->for(User::factory()->owner()->create()))->keyBy('label');
    // Every page an owner has is placed in a menu (none falls through to Settings › Other pages) and says what it is for.
    $items = $owner->flatMap(fn (array $g) => $g['items']);
    expect($items->where('more', 'Other pages')->pluck('href')->all())->toBe([])
        ->and($items->filter(fn (array $i): bool => ! isset($i['about']))->pluck('href')->all())->toBe([])
        ->and(array_column(array_filter($owner['Money']['items'], fn (array $i): bool => ! isset($i['more'])), 'title'))
        ->toBe(['Commission plans', 'Payouts', 'Revenue share', 'Network tree', 'Invoices'])
        ->and(collect($owner['CRM']['items'])->firstWhere('href', '/leads')['inside'][0])
        ->toBe(['title' => 'Lead pond', 'href' => '/contacts/pond', 'about' => 'Unclaimed leads any agent can take']);
});

it('points every page inside another page at a real page (UX2)', function (): void {
    $pages = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($r): bool => in_array('GET', $r->methods(), true))->map(fn ($r): string => '/'.ltrim($r->uri(), '/'))->all();
    expect(array_values(array_diff(array_map(fn (string $a): string => (string) strtok($a, '#'), NavigationRegistry::insideAddresses()), $pages)))->toBe([]);
});

it('opens a real page from every "More…" item, never a download or a data address (QA 22 Dec B145-B147, B154)', function (): void {
    expect(NavigationRegistry::insideAddresses())->not->toContain('/insights/deals')->not->toContain('/settings/ailly/audit')
        ->not->toContain('/help/guides/videos')->not->toContain('/contacts/board')
        ->toContain('/insights/reports')->toContain('/settings/ailly/history');
});

it('finds a page by what it is for, and pages inside other pages, with where they are (UX2)', function (): void {
    $owner = User::factory()->owner()->create();
    $hits = app(NavigationRegistry::class)->find($owner, 'who gets each new lead', 5);
    expect($hits[0])->toBe(['title' => 'Lead routing', 'subtitle' => 'CRM › More › Setup', 'href' => '/leads/settings']);
    expect(collect(app(NavigationRegistry::class)->find($owner, 'lead pond', 5))->pluck('href')->all())->toContain('/contacts/pond');
});

it('does not show agents a page inside Training they cannot open (Story 14)', function (): void {
    $inside = fn (User $u): array => array_column(collect(app(NavigationRegistry::class)->for($u))->flatMap(fn (array $g) => $g['items'])->firstWhere('href', '/learn')['inside'] ?? [], 'href');
    expect($inside(User::factory()->owner()->create()))->toContain('/learn/manage')
        ->and($inside(User::factory()->create()))->not->toContain('/learn/manage')->toContain('/learn/practice');
});
