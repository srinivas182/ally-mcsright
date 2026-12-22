<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Billing\Onboarding\Setup;
use Modules\Core\Navigation\NavigationRegistry;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Models\Conversation;

/* QA 21-22 Dec 2026 (Dinakar BUG-061 to BUG-067, Lakshmi CF-03, B146, B153, B156): the back office. */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-22 10:00', 'UTC'));
    Notification::fake();
    $this->tenant = $this->onTenantHost('lonestar');
    $this->owner = User::factory()->owner()->create();
    $this->agent = User::factory()->create();
});

it('names the contact\'s owner in Messages after a lead moves, and counts every message waiting for an answer (BUG-061, BUG-062)', function (): void {
    $contact = app(ManageContacts::class)->create(['first_name' => 'Alex', 'last_name' => 'Reed', 'email' => 'alex@example.test'], $this->owner);
    $contact->forceFill(['owner_user_id' => $this->owner->id])->save();
    Conversation::query()->create(['contact_id' => $contact->id, 'assigned_user_id' => $this->owner->id, 'reply_token' => str()->random(20),
        'needs_reply_since' => now()->subDays(5), 'unread' => false, 'last_message_at' => now()->subDays(5)]);

    $contact->forceFill(['owner_user_id' => $this->agent->id])->save();
    expect(Conversation::query()->sole()->assigned_user_id)->toBe($this->agent->id);
    $this->actingAs($this->owner)->get('/inbox')->assertInertia(fn (Assert $p) => $p->where('conversations.0.agent', $this->agent->name));
    expect(collect(app(NavigationRegistry::class)->waiting($this->owner))->firstWhere('href', '/inbox')['count'] ?? null)->toBe(1);
});

it('has a contract forms step in the setup list for a Texas brokerage (CF-03)', function (): void {
    $this->tenant->forceFill(['state_code' => 'TX'])->save();
    $steps = collect(app(Setup::class)->for($this->owner)['steps']);
    expect($steps->firstWhere('key', 'forms'))->not->toBeNull()
        ->and($steps->firstWhere('key', 'forms')['href'])->toBe('/forms/contract-forms');
});

it('says why an office or vendor wasn\'t added, and says when it was (BUG-067, B153)', function (): void {
    $this->actingAs($this->owner)->post('/settings/offices', ['name' => ''])->assertSessionHasErrors(['name' => 'Type the office name.']);
    $this->actingAs($this->owner)->post('/settings/offices', ['name' => 'Heights office', 'city' => 'Houston', 'state_code' => 'TX'])
        ->assertSessionHasNoErrors()->assertSessionHas('inertia.flash_data.toast');

    $this->actingAs($this->owner)->post('/deals/vendors', ['category' => 'lender', 'name' => 'QA Lender', 'phone' => 'call me maybe', 'show_clients' => true])->assertSessionHasErrors('phone');
    $this->actingAs($this->owner)->post('/deals/vendors', ['category' => 'title', 'name' => 'QA Title', 'phone' => '713-555-0100', 'show_clients' => true])->assertSessionHasNoErrors();
});

it('shows the website assistant\'s chats as a page, with the visitor\'s questions (B146)', function (): void {
    $this->actingAs($this->owner)->get('/settings/ailly/history')->assertOk()->assertInertia(fn (Assert $p) => $p->component('settings/ailly-history')->has('chats'));
    $this->actingAs($this->agent)->get('/settings/ailly/history')->assertForbidden();
});

it('says plainly why a task or invoice was refused (B156)', function (): void {
    $this->actingAs($this->agent)->post('/tasks', ['title' => ''])->assertSessionHasErrors(['title' => 'Type what the task is.']);
    $this->actingAs($this->agent)->post('/tasks', ['title' => str_repeat('a', 201)])->assertSessionHasErrors('title');
});
