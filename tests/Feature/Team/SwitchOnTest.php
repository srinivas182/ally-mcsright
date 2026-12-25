<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Core\Support\Connections;
use Modules\Team\Help\SupportTickets;

/*
| PG4: a page whose feature is off asks RightAlly to switch it on, once per brokerage while the request is open.
*/

beforeEach(function (): void {
    Notification::fake();
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create();
    $this->agent = User::factory()->create();
});

it('sends one request per feature to RightAlly, and asking again adds nothing', function (): void {
    $this->actingAs($this->agent)->post('/help/switch-on', ['feature' => 'postcards', 'page' => '/postcards'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post('/help/switch-on', ['feature' => 'postcards']);

    $tickets = DB::connection(Connections::control())->table('support_tickets')->get();
    expect($tickets)->toHaveCount(1)->and($tickets[0]->subject)->toBe('Please switch on Postcards')->and($tickets[0]->topic)->toBe('idea')
        ->and($tickets[0]->tenant_id)->toBe($this->tenant->id)
        // It tells HQ what to set up: a brokerage switch alone may already be on.
        ->and(Crypt::decryptString((string) $tickets[0]->body))->toContain('What it needs: The direct mail printer under HQ › Services.');

    // Another feature is its own request; once RightAlly closes one, it can be asked again.
    $this->actingAs($this->owner)->post('/help/switch-on', ['feature' => 'ads']);
    DB::connection(Connections::control())->table('support_tickets')->where('subject', 'Please switch on Postcards')->update(['status' => 'closed']);
    $this->actingAs($this->owner)->post('/help/switch-on', ['feature' => 'postcards']);
    expect(DB::connection(Connections::control())->table('support_tickets')->count())->toBe(3);
});

it('refuses features it does not know', function (): void {
    $this->actingAs($this->agent)->post('/help/switch-on', ['feature' => 'bank_transfers'])->assertSessionHasErrors('feature');
    expect(DB::connection(Connections::control())->table('support_tickets')->count())->toBe(0);
});

it('lets the brokerage ask for texting from Messages, saying what HQ must set up', function (): void {
    expect(array_keys(SupportTickets::SWITCH_ON))->toEqualCanonicalizing(array_keys(SupportTickets::SWITCH_ON_NEEDS)); // every feature says what it needs
    $this->actingAs($this->owner)->post('/help/switch-on', ['feature' => 'texting', 'page' => '/inbox'])->assertSessionHasNoErrors();
    $t = DB::connection(Connections::control())->table('support_tickets')->sole();
    expect($t->subject)->toBe('Please switch on Texting')
        ->and(Crypt::decryptString((string) $t->body))->toContain('HQ › Texts and calls');
});

it('sends an agent\'s request to the owner first, who approves or declines it (Cory decision 2)', function (): void {
    $this->actingAs($this->agent)->post('/help/switch-on', ['feature' => 'social'])->assertSessionHasNoErrors()
        ->assertInertiaFlash('toast.message', 'Thanks. We have asked your broker to approve it first, as it may cost the brokerage.');
    $t = DB::connection(Connections::control())->table('support_tickets')->sole();
    expect($t->status)->toBe('awaiting_owner')
        ->and(SupportTickets::queue('open'))->toBe([]) // RightAlly does not see it yet
        ->and(DB::table('user_notices')->where('user_id', $this->owner->id)->where('type', 'switch_on_request')->exists())->toBeTrue();
    $this->actingAs($this->owner)->get('/help')->assertInertia(fn ($p) => $p->where('awaiting.0.ulid', $t->ulid));
    $this->actingAs($this->agent)->get('/help')->assertInertia(fn ($p) => $p->where('awaiting', []));

    $this->actingAs($this->agent)->post("/help/switch-on/{$t->ulid}", ['approve' => true])->assertForbidden();
    $this->actingAs($this->owner)->post("/help/switch-on/{$t->ulid}", ['approve' => true])->assertSessionHasNoErrors();
    expect(SupportTickets::queue('open'))->toHaveCount(1);

    // Declined: it never reaches RightAlly, and the agent is told.
    $this->actingAs($this->agent)->post('/help/switch-on', ['feature' => 'voice']);
    $v = DB::connection(Connections::control())->table('support_tickets')->where('subject', 'Please switch on AI voice-overs')->sole();
    $this->actingAs($this->owner)->post("/help/switch-on/{$v->ulid}", ['approve' => false]);
    expect(DB::connection(Connections::control())->table('support_tickets')->where('ulid', $v->ulid)->value('status'))->toBe('declined')
        ->and(DB::table('user_notices')->where('user_id', $this->agent->id)->where('type', 'switch_on_request')->count())->toBe(2); // approved, then declined;
});
