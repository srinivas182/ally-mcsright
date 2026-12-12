<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Core\Support\Connections;
use Modules\Crm\Actions\ManageContacts;

/*
| Owner's request (Dec 2026): an agent refers a client to any agent, including one outside RightAlly. The broker
| approves it first (fees are paid brokerage to brokerage); then the agreement can be printed and the agent keeps it up
| to date; the broker marks the fee received. One brokerage never sees another's referrals.
*/

beforeEach(function (): void {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 15:00', 'UTC'));
    $this->acme = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create(['first_name' => 'Olivia', 'last_name' => 'Owner']);
    $this->ann = User::factory()->create(['first_name' => 'Ann', 'last_name' => 'Agent']);
    $this->bob = User::factory()->create(['first_name' => 'Bob', 'last_name' => 'Other']);
});

function outsideReferral(array $extra = []): array
{
    return $extra + ['client_name' => 'Cara Client', 'side' => 'buyer', 'area' => 'Denver, CO', 'needs' => '3 beds by June', 'to_name' => 'Dan Denver',
        'to_brokerage' => 'Mile High Realty', 'to_state' => 'co', 'to_licence' => 'FA200', 'to_email' => 'dan@milehigh.test', 'client_agreed' => true];
}

it('sends a referral to an agent outside RightAlly for the broker to approve, then tracks it to the fee (owner, Dec 2026)', function (): void {
    $cara = app(ManageContacts::class)->create(['first_name' => 'Cara', 'last_name' => 'Client', 'email' => 'cara@x.test'], $this->ann);
    $this->actingAs($this->ann)->get('/network/outside?contact='.$cara->ulid)->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('network/outside')->where('contact.name', 'Cara Client')->where('fee', '25')->where('isBroker', false));

    // The client must have agreed; the other agent needs a way to be reached.
    $this->actingAs($this->ann)->post('/network/outside', outsideReferral(['client_agreed' => false]))->assertSessionHasErrors('client_agreed');
    $this->actingAs($this->ann)->post('/network/outside', outsideReferral(['to_email' => '']))->assertSessionHasErrors('to_email');
    $this->actingAs($this->ann)->post('/network/outside', outsideReferral(['contact' => $cara->ulid]))->assertRedirect('/network/outside');
    $row = DB::connection(Connections::cell())->table('network_outside_referrals')->sole();
    expect($row->status)->toBe('waiting')->and((float) $row->fee_percent)->toBe(25.0)->and($row->to_state)->toBe('CO')->and((int) $row->contact_id)->toBe($cara->id);
    expect(DB::connection(Connections::cell())->table('user_notices')->where('user_id', $this->owner->id)->where('type', 'referral_approval')->exists())->toBeTrue();

    // Not approved yet: no agreement, no updates; another agent can't decide it.
    $this->actingAs($this->ann)->get("/network/outside/{$row->ulid}/agreement")->assertNotFound();
    $this->actingAs($this->ann)->post("/network/outside/{$row->ulid}/update", ['status' => 'closed'])->assertSessionHasErrors('status');
    $this->actingAs($this->bob)->post("/network/outside/{$row->ulid}/decide", ['approve' => true])->assertForbidden();
    $this->actingAs($this->bob)->get('/network/outside')->assertInertia(fn (Assert $p) => $p->has('referrals.mine', 0)->has('referrals.team', 0));

    $this->actingAs($this->owner)->get('/network/outside')->assertInertia(fn (Assert $p) => $p->where('isBroker', true)->has('referrals.team', 1)
        ->where('referrals.team.0.status', 'waiting')->where('referrals.team.0.agent', 'Ann Agent'));
    $this->actingAs($this->owner)->post("/network/outside/{$row->ulid}/decide", ['approve' => true, 'note' => 'Good fit'])->assertRedirect();
    expect(DB::connection(Connections::cell())->table('user_notices')->where('user_id', $this->ann->id)->where('type', 'referral_decided')->exists())->toBeTrue();
    $this->actingAs($this->owner)->post("/network/outside/{$row->ulid}/decide", ['approve' => false])->assertSessionHasErrors('referral');

    $agreement = (string) $this->actingAs($this->ann)->get("/network/outside/{$row->ulid}/agreement")->assertOk()->getContent();
    expect($agreement)->toContain('Dan Denver')->toContain('Mile High Realty')->toContain('25%')->toContain('brokerage to brokerage')->toContain('Olivia Owner');

    $this->actingAs($this->owner)->post("/network/outside/{$row->ulid}/fee")->assertSessionHasErrors('referral'); // not closed yet
    $this->actingAs($this->ann)->post("/network/outside/{$row->ulid}/update", ['status' => 'closed'])->assertSessionHasNoErrors();
    expect(DB::connection(Connections::cell())->table('user_notices')->where('user_id', $this->owner->id)->where('type', 'referral_closed')->exists())->toBeTrue();
    $this->actingAs($this->ann)->post("/network/outside/{$row->ulid}/fee")->assertForbidden();
    $this->actingAs($this->owner)->post("/network/outside/{$row->ulid}/fee")->assertSessionHasNoErrors();
    expect(DB::connection(Connections::cell())->table('network_outside_referrals')->value('fee_received_at'))->not->toBeNull();
});

it('lets a broker decline, and never shows one brokerage\'s referrals to another (owner, Dec 2026)', function (): void {
    $this->actingAs($this->ann)->post('/network/outside', outsideReferral())->assertRedirect();
    $row = DB::connection(Connections::cell())->table('network_outside_referrals')->sole();
    $this->actingAs($this->owner)->post("/network/outside/{$row->ulid}/decide", ['approve' => false, 'note' => 'We have an office there'])->assertRedirect();
    $this->actingAs($this->ann)->get('/network/outside')->assertInertia(fn (Assert $p) => $p->where('referrals.mine.0.status', 'declined')
        ->where('referrals.mine.0.note', 'We have an office there'));
    $this->actingAs($this->ann)->get("/network/outside/{$row->ulid}/agreement")->assertNotFound();

    $this->onTenantHost('pine');
    $pineOwner = User::factory()->owner()->create();
    $this->actingAs($pineOwner)->get('/network/outside')->assertInertia(fn (Assert $p) => $p->has('referrals.mine', 0)->has('referrals.team', 0));
    $this->actingAs($pineOwner)->post("/network/outside/{$row->ulid}/decide", ['approve' => true])->assertNotFound();
});
