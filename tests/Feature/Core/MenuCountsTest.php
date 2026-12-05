<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Modules\Core\Identity\Events\UserActivated;
use Modules\Core\Navigation\NavigationRegistry;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Booking\Availability;
use Modules\Crm\Inbox\Inbox;
use Modules\Crm\Models\Task;

/*
| Menu counts (Dec 2026): a number on Inbox (unread conversations they can see), Tasks (due today or overdue) and,
| for those who review, the Review queue. And website booking is on from day one for new agents and owners.
*/

function menuBadge(User $user, string $href): ?int
{
    foreach (app(NavigationRegistry::class)->for($user) as $group) {
        foreach ($group['items'] as $item) {
            if ($item['href'] === $href) {
                return $item['badge'] ?? null;
            }
        }
    }

    return null;
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-06-10 15:00', 'UTC'));
    $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create();
    $this->agent = User::factory()->create(['first_name' => 'Ann']);
});

it('counts unread conversations and tasks due today or overdue', function (): void {
    $mine = app(ManageContacts::class)->create(['first_name' => 'Bella', 'email' => 'bella-mc@x.test'], $this->agent);
    app(Inbox::class)->fromWebsite($mine, 'Hello', 'Website: Contact');
    Task::query()->create(['assigned_to' => $this->agent->id, 'title' => 'Overdue', 'type' => 'call', 'due_at' => now()->subDay()]);
    Task::query()->create(['assigned_to' => $this->agent->id, 'title' => 'Later', 'type' => 'call', 'due_at' => now()->addDays(3)]);
    Task::query()->create(['assigned_to' => $this->agent->id, 'title' => 'Done', 'type' => 'call', 'due_at' => now()->subDay(), 'completed_at' => now()]);

    expect(menuBadge($this->agent, '/inbox'))->toBe(1)->and(menuBadge($this->agent, '/tasks'))->toBe(1)
        ->and(menuBadge($this->owner, '/tasks'))->toBe(0);
});

it('turns website booking on, Mon–Fri 9–5, when a new agent or owner starts, and leaves saved hours alone', function (): void {
    $new = User::factory()->create(['first_name' => 'Nina']);
    UserActivated::dispatch($new->tenant_id, $new->id, $this->owner->id);
    $a = app(Availability::class)->for($new->id);
    expect($a['enabled'])->toBeTrue()->and($a['slot_minutes'])->toBe(30)->and($a['hours']['mon'])->toBe([['09:00', '17:00']])->and($a['hours']['sat'])->toBe([]);

    app(Availability::class)->save($new, false, Availability::STARTER_HOURS, 60, 4, $new);
    UserActivated::dispatch($new->tenant_id, $new->id, $this->owner->id);
    expect(app(Availability::class)->for($new->id)['enabled'])->toBeFalse();
});
