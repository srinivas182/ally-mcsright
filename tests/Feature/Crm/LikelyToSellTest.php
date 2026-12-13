<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Core\Brief\DailyBriefs;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Leads\LikelyToSell;
use Modules\Crm\Models\Lead;
use Modules\Crm\SmartLists;
use Modules\Sites\Models\SiteEvent;
use Modules\Sites\Models\SiteVisitor;
use Modules\Sites\SiteSetup;

/* Dec 2026 (owner's request): people who may sell soon, and why: from tenure, what they asked and what they looked at. */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00:00'));
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create();
    $this->agent = User::factory()->create();
    $this->other = User::factory()->create();
    $c = app(ManageContacts::class);
    $this->long = $c->create(['first_name' => 'Lena', 'last_name' => 'Long', 'email' => 'lena@x.test'], $this->agent);
    $this->long->forceFill(['lifecycle' => 'past_client', 'closed_on' => '2018-04-02'])->save();
    $this->recent = $c->create(['first_name' => 'Ray', 'last_name' => 'Recent', 'email' => 'ray@x.test'], $this->agent);
    $this->recent->forceFill(['lifecycle' => 'past_client', 'closed_on' => '2024-01-10'])->save();
    $this->seller = $c->create(['first_name' => 'Sam', 'last_name' => 'Seller', 'email' => 'sam@x.test'], $this->agent);
    $this->valuer = $c->create(['first_name' => 'Val', 'last_name' => 'Value', 'email' => 'val@x.test'], $this->agent);
    $this->quiet = $c->create(['first_name' => 'Quinn', 'last_name' => 'Quiet', 'email' => 'q@x.test'], $this->agent);
    $this->theirs = $c->create(['first_name' => 'Theo', 'last_name' => 'Theirs', 'email' => 'theo@x.test'], $this->other);
    $this->theirs->forceFill(['lifecycle' => 'past_client', 'closed_on' => '2015-06-01'])->save();
    Lead::query()->forceCreate(['ulid' => (string) Str::ulid(), 'contact_id' => $this->seller->id, 'source' => 'website', 'channel' => 'web', 'intent' => 'sell', 'created_at' => now()->subDays(3)]);
    $site = app(SiteSetup::class)->create('modern', [], $this->owner);
    $v = SiteVisitor::query()->create(['site_id' => $site->id, 'vid' => 'vid_value_00000000', 'contact_id' => $this->valuer->id, 'visits' => 2, 'first_seen_at' => now()->subDays(9), 'last_seen_at' => now()->subDays(2)]);
    SiteEvent::query()->create(['visitor_id' => $v->id, 'type' => 'valuation', 'path' => '/home-value', 'data' => ['address' => '1 Elm St'], 'created_at' => now()->subDays(2)]);
});

it('lists the agent\'s people who may sell soon, with the reasons, and only her own', function (): void {
    $lists = collect(app(SmartLists::class)->listsFor($this->agent))->keyBy('key');
    expect($lists['may-sell']['name'])->toBe('May sell soon')->and($lists['may-sell']['count'])->toBe(3);

    $this->actingAs($this->agent)->get('/contacts?list=may-sell')->assertInertia(fn (Assert $p) => $p->has('contacts.data', 3)
        ->where('contacts.data', fn ($rows) => collect($rows)->pluck('name')->sort()->values()->all() === ['Lena Long', 'Sam Seller', 'Val Value']));

    $why = app(LikelyToSell::class);
    expect($why->reasons($this->long))->toBe(['Bought 8 years ago (most owners move after 8 to 10)'])
        ->and($why->reasons($this->seller))->toBe(['Said they might sell'])
        ->and($why->reasons($this->valuer))->toBe(['Checked their home\'s value on Nov 18'])
        ->and($why->reasons($this->recent))->toBe([])->and($why->reasons($this->quiet))->toBe([]);

    $this->actingAs($this->agent)->get('/contacts/'.$this->valuer->ulid)->assertInertia(fn (Assert $p) => $p->where('maySell', ['Checked their home\'s value on Nov 18']));

    // Someone under contract is already selling: off the list.
    $this->long->forceFill(['lifecycle' => 'under_contract'])->save();
    expect(collect(app(SmartLists::class)->listsFor($this->agent))->keyBy('key')['may-sell']['count'])->toBeGreaterThanOrEqual(2);
    expect($why->reasons($this->long->refresh()))->toBe([]);
});

it('counts lots of home browsing as a sign, and tells the agent each morning who has a fresh sign this week', function (): void {
    $v = SiteVisitor::query()->create(['site_id' => SiteVisitor::query()->value('site_id'), 'vid' => 'vid_browse_0000000', 'contact_id' => $this->quiet->id, 'visits' => 6,
        'first_seen_at' => now()->subDays(20), 'last_seen_at' => now()->subDay()]);
    foreach (range(1, 5) as $i) {
        SiteEvent::query()->create(['visitor_id' => $v->id, 'type' => 'listing', 'listing_ulid' => (string) Str::ulid(), 'path' => '/homes/x', 'created_at' => now()->subDays($i)]);
    }
    expect(app(LikelyToSell::class)->reasons($this->quiet))->toBe(['Looked at 5 homes for sale lately (a move often means selling too)']);

    $fresh = app(LikelyToSell::class)->freshThisWeek($this->agent);
    sort($fresh);
    expect($fresh)->toBe([$this->seller->id, $this->valuer->id, $this->quiet->id]); // not Lena (tenure isn't news), never someone else's

    $item = collect(app(DailyBriefs::class)->for($this->agent))->firstWhere('key', 'may-sell');
    expect($item['title'])->toBe('3 people may sell soon')->and($item['url'])->toBe('/contacts?list=may-sell');
    expect(collect(app(DailyBriefs::class)->for($this->other))->firstWhere('key', 'may-sell'))->toBeNull();
});
