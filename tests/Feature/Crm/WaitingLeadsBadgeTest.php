<?php

declare(strict_types=1);

use App\Models\User;
use Modules\Core\Navigation\NavigationRegistry;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Models\Lead;

/* The number on CRM in the menu: new leads nobody has answered yet; all of them for the broker, an agent's own for an agent. */

function crmBadge(User $user): ?int
{
    $crm = collect(app(NavigationRegistry::class)->for($user))->firstWhere('key', 'CRM');

    // The CRM menu shows the Leads tab's number (Dec 2026: Contacts is the first tab; the number is still the leads').
    return collect($crm['items'])->firstWhere('href', '/leads')['badge'] ?? null;
}

it('shows the broker how many new leads are waiting for a reply, and an agent their own', function (): void {
    $this->onTenantHost('acme');
    $owner = User::factory()->owner()->create();
    $ann = User::factory()->create(['first_name' => 'Ann']);
    $bob = User::factory()->create(['first_name' => 'Bob']);
    $lead = fn (string $status, ?User $to = null, array $extra = []) => Lead::query()->create(['contact_id' => app(ManageContacts::class)->create(['first_name' => 'Lead', 'email' => uniqid().'@x.test'], $ann)->id,
        'source' => 'website', 'channel' => 'direct', 'status' => $status, 'assigned_user_id' => $to?->id] + $extra);

    $lead('assigned', $ann);
    $lead('assigned', $bob);
    $lead('new');
    $lead('offered', null, ['offered_to' => [$ann->id]]);
    $lead('responded', $ann);

    expect(crmBadge($owner))->toBe(4)
        ->and(crmBadge($ann))->toBe(2)
        ->and(crmBadge($bob))->toBe(1);

    // Answered: the number goes down (counted again after 30 seconds at most).
    Lead::query()->where('assigned_user_id', $bob->id)->update(['status' => 'responded']);
    $this->travel(31)->seconds();
    expect(crmBadge($bob))->toBe(0)->and(crmBadge($owner))->toBe(3);
});
