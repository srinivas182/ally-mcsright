<?php

declare(strict_types=1);

use App\Models\User;
use Modules\Core\Support\LocalZone;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Brief\CrmBriefItems;
use Modules\Crm\Leads\LeadRouting;
use Modules\Crm\Models\Conversation;
use Modules\Crm\Models\Lead;

/* QA 18 Dec (Dinakar BUG-023, BUG-025). */

it('moves the person\'s conversation with the lead, so the old agent\'s Today no longer says "Reply to…"', function (): void {
    $this->onTenantHost('acme');
    User::factory()->owner()->create();
    $a = User::factory()->create();
    $b = User::factory()->create();
    $contact = app(ManageContacts::class)->create(['first_name' => 'Alex', 'last_name' => 'Reed', 'email' => 'alex@example.test'], $a);
    $contact->forceFill(['owner_user_id' => $a->id])->save();
    $conv = Conversation::query()->create(['contact_id' => $contact->id, 'assigned_user_id' => $a->id, 'reply_token' => str()->random(20), 'needs_reply_since' => now()->subHours(22)]);
    expect(collect(CrmBriefItems::items($a))->pluck('key'))->toContain('reply:'.$conv->id);

    $lead = Lead::query()->create(['contact_id' => $contact->id, 'source' => 'website', 'channel' => 'direct', 'status' => 'new', 'intent' => 'buy']);
    app(LeadRouting::class)->assign($lead, $b, 'passed on');

    expect($conv->fresh()->assigned_user_id)->toBe($b->id)
        ->and(collect(CrmBriefItems::items($a))->pluck('key'))->not->toContain('reply:'.$conv->id)
        ->and(collect(CrmBriefItems::items($b))->pluck('url'))->toContain('/contacts/'.$contact->ulid); // "Answer Alex, a new lead"
});

it('uses the brokerage\'s time zone for a person who has not set one', function (): void {
    $tenant = $this->onTenantHost('acme');
    $tenant->forceFill(['timezone' => 'America/Chicago'])->save();
    expect(LocalZone::of(User::factory()->create(['timezone' => null])))->toBe('America/Chicago')
        ->and(LocalZone::of(User::factory()->create(['timezone' => 'America/Denver'])))->toBe('America/Denver');
});
