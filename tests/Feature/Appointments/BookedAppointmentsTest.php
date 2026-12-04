<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Booking\Appointments;
use Modules\Crm\Models\Task;

/* AP2: Appointments as a real list: book, confirm a time a client asked for, move, call off, mark done; agents see their own, brokers everyone's. */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00', 'UTC')); // Wednesday 9:00 in Chicago
    $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create();
    $this->agent = User::factory()->create(['first_name' => 'Ann']);
    $this->other = User::factory()->create(['first_name' => 'Bob']);
    $this->pat = app(ManageContacts::class)->create(['first_name' => 'Pat', 'email' => 'pat@x.test'], $this->agent);
});

it('reads times the way clients write them', function (string $words, ?string $expected): void {
    $at = Appointments::readTime($words, 'America/Chicago');
    expect($at?->format('D M j g:i A'))->toBe($expected);
})->with([
    ['Friday at 3', 'Fri Dec 4 3:00 PM'],
    ['tomorrow morning', 'Thu Dec 3 10:00 AM'],
    ['Dec 8 2:30 pm', 'Tue Dec 8 2:30 PM'],
    ['today after 5pm', 'Wed Dec 2 5:00 PM'],
    ['Monday', 'Mon Dec 7 10:00 AM'],
    ['anytime is fine', null],
    ['', null],
]);

it('books an appointment, shows it by day, and lets the agent move, finish or call it off', function (): void {
    $this->actingAs($this->agent)->post('/appointments/book', ['contact' => $this->pat->ulid, 'kind' => 'showing', 'date' => '2026-12-03', 'time' => '14:30',
        'location' => '12 Elm St', 'tell' => false])->assertSessionHasNoErrors();
    $task = Task::query()->sole();
    expect($task->appointment)->toBe('showing')->and($task->assigned_to)->toBe($this->agent->id)->and($task->location)->toBe('12 Elm St')
        ->and($task->due_at->toIso8601String())->toBe('2026-12-03T20:30:00+00:00');

    $this->actingAs($this->agent)->get('/appointments')->assertOk()->assertInertia(fn (Assert $page) => $page->component('appointments/index')
        ->where('appointments.0.day', 'Tomorrow')->where('appointments.0.time', '2:30 PM')->where('appointments.0.name', 'Pat'));

    $this->actingAs($this->agent)->post("/appointments/booked/{$task->ulid}/time", ['date' => '2026-12-04', 'time' => '09:00'])->assertSessionHasNoErrors();
    expect($task->fresh()?->due_at->toIso8601String())->toBe('2026-12-04T15:00:00+00:00');

    // Someone else's appointment is not theirs to change.
    $this->actingAs($this->other)->post("/appointments/booked/{$task->ulid}/cancel")->assertNotFound();
    $this->actingAs($this->other)->get('/appointments')->assertInertia(fn (Assert $page) => $page->has('appointments', 0));
    // The broker sees and can change everyone's.
    $this->actingAs($this->owner)->get('/appointments')->assertInertia(fn (Assert $page) => $page->has('appointments', 1)->where('appointments.0.agent', 'Ann '.$this->agent->last_name));

    $this->actingAs($this->agent)->post("/appointments/booked/{$task->ulid}/cancel")->assertSessionHasNoErrors();
    expect($task->fresh()?->cancelled_at)->not->toBeNull();
    $this->actingAs($this->agent)->get('/appointments?view=cancelled')->assertInertia(fn (Assert $page) => $page->has('appointments', 1));
    $this->actingAs($this->agent)->get('/appointments')->assertInertia(fn (Assert $page) => $page->has('appointments', 0));
});

it('lists times clients asked for under "Needs a time" until the agent confirms one, and they follow the lead to its new agent', function (): void {
    $req = app(Appointments::class)->request($this->pat, $this->agent->id, 'call', 'tomorrow at 4', 'the website chat');
    expect($req->requested)->toBeTrue();
    $this->actingAs($this->agent)->get('/appointments?view=requests')->assertInertia(fn (Assert $page) => $page->has('appointments', 1)->where('counts.requests', 1));

    app(Appointments::class)->reassignRequests($this->pat->id, $this->other->id);
    expect($req->fresh()?->assigned_to)->toBe($this->other->id);

    $this->actingAs($this->other)->post("/appointments/booked/{$req->ulid}/time", ['date' => '2026-12-03', 'time' => '16:00'])->assertSessionHasNoErrors();
    expect($req->fresh()?->requested)->toBeFalse();
    $this->actingAs($this->other)->get('/appointments?view=requests')->assertInertia(fn (Assert $page) => $page->has('appointments', 0));
    $this->actingAs($this->other)->post("/appointments/booked/{$req->ulid}/done")->assertRedirect();
    expect($req->fresh()?->completed_at)->not->toBeNull();
});

it('does not book a time that has passed, or someone the agent cannot see', function (): void {
    $this->actingAs($this->agent)->post('/appointments/book', ['contact' => $this->pat->ulid, 'kind' => 'call', 'date' => '2026-12-01', 'time' => '10:00'])->assertSessionHasErrors('start');
    $this->actingAs($this->other)->post('/appointments/book', ['contact' => $this->pat->ulid, 'kind' => 'call', 'date' => '2026-12-03', 'time' => '10:00'])->assertSessionHasErrors('contact');
});
