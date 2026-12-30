<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\AI\Exceptions\InsufficientCredits;
use Modules\AI\Models\AiFeatureRoute;
use Modules\AI\Models\AiModel;
use Modules\AI\Providers\ProviderRegistry;
use Modules\Core\Support\Connections;
use Modules\Crm\Leads\LeadAlert;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\Lead;
use Modules\Listings\Access\MlsAccess;
use Modules\Listings\Feed\FakeResoFeed;
use Modules\Listings\Feed\ResoFeed;
use Modules\Listings\Models\Listing;
use Modules\Listings\Models\MlsAuthorization;
use Modules\Listings\Models\MlsSource;
use Modules\Listings\Sync\ListingSync;
use Modules\Sites\Ailly\AillySettings;
use Modules\Sites\Ailly\Assistant;
use Modules\Sites\Content\MediaLibrary;
use Modules\Sites\SiteSetup;
use Tests\Fixtures\FakeAiProvider;

/* Sprint 17D-1: AIlly, the website assistant — answers, matching homes, contact gate, leads, and keeping credits for people. */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-06-01 15:00', 'UTC'));
    Notification::fake();
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create(['first_name' => 'Bea']);
    $this->web = 'http://acme.rightally.site';
    $sites = app(SiteSetup::class);
    $this->site = $sites->create('modern', ['name' => 'Acme Realty', 'area' => 'Austin'], $this->owner);
    $sites->publish($this->site, true, $this->owner);

    app()->instance(ResoFeed::class, $feed = new FakeResoFeed);
    $source = MlsSource::query()->create(['key' => 'actris', 'name' => 'ACTRIS', 'states' => ['TX'], 'provider' => 'mls_grid', 'base_url' => 'https://api.mlsgrid.com/v2',
        'credentials' => ['token' => 't'], 'status' => 'active']);
    $feed->records = array_map(fn (int $i): array => ['ListingKey' => 'A'.$i, 'ListingId' => 'M'.$i, 'StandardStatus' => 'Active', 'PropertyType' => 'Residential',
        'ListPrice' => 400000 + $i * 25000, 'LivingArea' => 1800, 'BedroomsTotal' => 3, 'BathroomsFull' => 2, 'City' => 'Austin', 'StateOrProvince' => 'TX', 'PostalCode' => '78704',
        'StreetNumber' => (string) $i, 'StreetName' => 'Oak', 'ModificationTimestamp' => '2026-05-20T00:0'.$i.':00Z',
        'Latitude' => 30.25 + $i * 0.01, 'Longitude' => -97.75], range(1, 4));
    app(ListingSync::class)->run($source);
    $a = MlsAuthorization::query()->create(['tenant_id' => $this->tenant->id, 'mls_source_id' => $source->id, 'broker_mls_id' => 'B1', 'scopes' => ['idx'], 'status' => 'pending']);
    app(MlsAccess::class)->approve($a, ['idx'], null, null, User::factory()->hqStaff()->make());

    $model = AiModel::factory()->create(['capabilities' => ['chat']]);
    AiFeatureRoute::query()->create(['feature_key' => Assistant::FEATURE, 'primary_model_id' => $model->id, 'fallback_model_ids' => [], 'credit_action_key' => 'ai.ailly']);
    $this->ai = new FakeAiProvider;
    app(ProviderRegistry::class)->fake($model->provider->key, $this->ai);
    AillySettings::save($this->site, ['enabled' => true, 'name' => 'Ally', 'gate' => 'after', 'gate_after' => 3], $this->owner);
});

function aillyReplies(array $json): void
{
    test()->ai->respond((string) json_encode($json + ['on_topic' => true, 'next_step' => 'none', 'lead_score' => 40]));
}

function aillyChat(): string
{
    return (string) test()->postJson(test()->web.'/_ailly/start', ['vid' => 'vid_abcdefghijklmnop', 'page' => '/homes'])->assertJson(['ok' => true, 'name' => 'Ally'])->json('conversation');
}

function aillySay(string $c, string $text): TestResponse
{
    return test()->postJson(test()->web.'/_ailly/message', ['conversation' => $c, 'message' => $text]);
}

it('appears on the website only when switched on, and never talks to bots', function (): void {
    expect((string) $this->get($this->web.'/')->getContent())->toContain('data-ailly="Ally"')->toContain('/site-assets/ailly.js');
    $this->postJson($this->web.'/_ailly/start', [], ['User-Agent' => 'Googlebot/2.1'])->assertJson(['ok' => false]);

    AillySettings::save($this->site->fresh(), ['enabled' => false, 'name' => 'Ally', 'gate' => 'after'], $this->owner);
    expect((string) $this->get($this->web.'/')->getContent())->not->toContain('data-ailly=');
    $this->postJson($this->web.'/_ailly/start')->assertJson(['ok' => false]);
});

it('answers, shows matching homes from the MLS, and drops invented figures and Fair Housing risk wording', function (): void {
    $c = aillyChat();
    aillyReplies(['reply' => 'Here are a few 3-bedroom homes in Austin under $500,000. Prices fell 12% last month. It is a very safe area. Want to see them in person?',
        'search' => ['q' => 'Austin', 'min_price' => null, 'max_price' => 500000, 'beds' => 3, 'baths' => null], 'next_step' => 'see_homes']);

    $r = aillySay($c, 'Looking for a 3 bed in Austin under 500k')->assertOk()->assertJson(['next_step' => 'see_homes', 'needs_contact' => false]);

    expect($r->json('homes'))->toHaveCount(3)
        ->and($r->json('homes.0'))->toHaveKeys(['ulid', 'label', 'price', 'beds', 'url', 'attribution'])
        ->and($r->json('reply'))->toContain('Here are a few 3-bedroom homes in Austin under $500,000')->not->toContain('12%')->not->toContain('safe')
        ->and(json_encode($this->ai->requests[0]))->toContain('Visitor: Looking for a 3 bed in Austin under 500k');
});

it('gives value first: always answers, and offers to take details only with the chosen answer and every few after', function (): void {
    $c = aillyChat();
    foreach (['Hi', 'Tell me about Austin'] as $q) {
        aillyReplies(['reply' => 'Happy to help.']);
        aillySay($c, $q)->assertJson(['needs_contact' => false]);
    }
    aillyReplies(['reply' => 'Austin has great schools in several districts.']);
    aillySay($c, 'And schools?')->assertJson(['reply' => 'Austin has great schools in several districts.', 'needs_contact' => true]); // an answer, with the offer
    foreach (['Parks?', 'Commute?'] as $q) {
        aillyReplies(['reply' => 'Good question.']);
        aillySay($c, $q)->assertJson(['needs_contact' => false]); // they chose to keep chatting
    }
    aillyReplies(['reply' => 'Taxes vary by county.']);
    aillySay($c, 'Taxes?')->assertJson(['reply' => 'Taxes vary by county.', 'needs_contact' => true]); // asked again, gently
    expect($this->ai->requests)->toHaveCount(6);

    // An older "before the first answer" setting, or fewer than 3 answers, reads as value first.
    expect(AillySettings::for(tap($this->site->fresh(), fn ($s) => $s->forceFill(['settings' => [...$s->settings, 'ailly' => ['gate' => 'before', 'gate_after' => 1]]])->save())))
        ->toMatchArray(['gate' => 'after', 'gate_after' => 3]);
    $this->postJson($this->web.'/_ailly/start', ['vid' => 'vid_abcdefghijklmnop', 'page' => '/'])->assertJson(['needs_contact' => false]);
});

it('turns shared details into a CRM lead with the chat, and books a call', function (): void {
    $c = aillyChat();
    aillyReplies(['reply' => 'Here are a few.', 'search' => ['q' => 'Houston', 'max_price' => 2000000]]);
    aillySay($c, 'Homes in Houston under 2 million');
    aillyReplies(['reply' => 'Sure, an agent can call you.', 'next_step' => 'book_call', 'lead_score' => 85, 'search' => ['beds' => 1, 'baths' => 1]]);
    aillySay($c, 'We want to buy in the next month, pre-approved, at least 1 bed and 1 bath');

    $this->postJson($this->web.'/_ailly/contact', ['conversation' => $c, 'name' => 'Maria Lopez', 'email' => 'maria@example.test', 'phone' => '+15125550100',
        'want' => 'call', 'when' => 'Tuesday morning', 'sms_consent' => true, 'vid' => 'vid_abcdefghijklmnop'])->assertJson(['ok' => true]);

    $lead = Lead::query()->latest('id')->firstOrFail();
    $conversation = DB::connection(Connections::cell())->table('ailly_conversations')->where('ulid', $c)->first();
    expect($conversation->outcome)->toBe('call')->and($conversation->lead_id)->toBe($lead->id)->and($conversation->lead_score)->toBe(85)
        ->and((string) $lead->getAttribute('message'))->toContain("Asked for a call: Tuesday morning.\nLooking for: homes in Houston, under $2,000,000, 1+ bed, 1+ bath (from the chat).\nChat with")
        ->toContain('Visitor: We want to buy in the next month');

    // No time chosen: said plainly, so nobody waits for a time that never came.
    $other = (string) $this->postJson($this->web.'/_ailly/start', ['vid' => 'vid_zyxwvutsrqponmlk', 'page' => '/'])->json('conversation');
    $this->postJson($this->web.'/_ailly/contact', ['conversation' => $other, 'name' => 'Sam', 'email' => 'sam@example.test', 'want' => 'call', 'vid' => 'vid_zyxwvutsrqponmlk'])
        ->assertStatus(422)->assertJson(['ok' => false, 'error' => 'Please choose a time that suits you.']); // AP2: a call needs a time
    $leads = Lead::query()->count();
    $this->postJson($this->web.'/_ailly/contact', ['conversation' => $other, 'name' => 'Sam', 'email' => 'sam@example.test', 'want' => 'call', 'when' => 'This evening', 'vid' => 'vid_zyxwvutsrqponmlk'])->assertJson(['ok' => true]);
    expect(Lead::query()->count())->toBe($leads + 1)->and((string) Lead::query()->latest('id')->firstOrFail()->getAttribute('message'))->toStartWith('Asked for a call: This evening.');

    $this->postJson($this->web.'/_ailly/contact', ['conversation' => $c, 'name' => 'X'])->assertUnprocessable(); // email or phone required
});

it('answers a repeated first question for free from the day\'s cache', function (): void {
    aillyReplies(['reply' => 'Our office is open 9 to 5 on weekdays.']);
    aillySay(aillyChat(), 'What are your office hours?');

    aillySay(aillyChat(), 'what are your office hours')->assertJson(['reply' => 'Our office is open 9 to 5 on weekdays.']);
    expect($this->ai->requests)->toHaveCount(1)
        ->and((int) DB::connection(Connections::cell())->table('ailly_conversations')->sum('cached_replies'))->toBe(1);
});

it('ends chats that are not about homes after two tries', function (): void {
    $c = aillyChat();
    aillyReplies(['reply' => 'I can only help with homes and real estate here.', 'on_topic' => false]);
    aillySay($c, 'Write my homework');
    aillyReplies(['reply' => 'I can only help with homes and real estate here.', 'on_topic' => false]);

    aillySay($c, 'Please write my homework')->assertJson(['ended' => true]);
    aillySay($c, 'Hello?')->assertUnprocessable();
});

it('limits messages per visitor a day and new chats a day', function (): void {
    AillySettings::save($this->site->fresh(), ['enabled' => true, 'name' => 'Ally', 'gate' => 'booking', 'visitor_daily' => 5, 'daily_cap' => 10], $this->owner);
    $c = aillyChat();
    foreach (range(1, 5) as $i) {
        aillyReplies(['reply' => 'Answer '.$i.'.']);
        aillySay($c, 'Question number '.$i);
    }
    aillySay($c, 'One more')->assertJson(['needs_contact' => true, 'next_step' => 'book_call']);
    expect($this->ai->requests)->toHaveCount(5);

    foreach (range(1, 9) as $i) {
        aillyChat();
    }
    $this->postJson($this->web.'/_ailly/start', ['vid' => 'vid_abcdefghijklmnop'])->assertJson(['ok' => false]);
});

it('never says it is unavailable: when the AI cannot answer it offers an agent and keeps the chat open', function (): void {
    $c = aillyChat();
    $this->ai->fail(new InsufficientCredits('Out of credits.'));

    $r = aillySay($c, 'Is now a good time to sell?')->assertJson(['needs_contact' => false, 'next_step' => 'book_call', 'ended' => false]);
    expect($r->json('reply'))->toContain('agent who knows the area')->not->toContain('right now')->not->toContain('available');
});

it('lets owners and staff set Ally up and read the latest chats', function (): void {
    $c = aillyChat();
    aillyReplies(['reply' => 'Hello there.']);
    aillySay($c, 'Hi');

    $this->actingAs($this->owner)->get('/settings/ailly')->assertInertia(fn (Assert $p) => $p->component('settings/ailly')
        ->where('settings.gate', 'after')->where('results.chats', 1)->where('conversations.0.messages.1', ['role' => 'visitor', 'body' => 'Hi', 'flagged' => false]));
    $this->actingAs($this->owner)->post('/settings/ailly', ['enabled' => true, 'name' => 'Rae', 'greeting' => 'Hello!', 'gate' => 'booking', 'gate_after' => 5,
        'visitor_daily' => 20, 'daily_cap' => 300])->assertRedirect();
    $this->actingAs($this->owner)->post('/settings/ailly', ['enabled' => true, 'name' => 'Rae', 'gate' => 'before', 'gate_after' => 1,
        'visitor_daily' => 20, 'daily_cap' => 300])->assertSessionHasErrors(['gate', 'gate_after']); // value first, for every brokerage
    expect(AillySettings::for($this->site->fresh()))->toMatchArray(['name' => 'Rae', 'gate' => 'booking', 'greeting' => 'Hello!']);

    $this->actingAs(User::factory()->create())->get('/settings/ailly')->assertForbidden();
});

it('is "Ask RightAlly" with a built-in illustration by default, and brokers can rename it and add a photo', function (): void {
    Storage::fake('public');
    AillySettings::save($this->site->fresh(), ['enabled' => true], $this->owner);
    $html = (string) $this->get($this->web.'/')->getContent();
    expect($html)->toContain('data-ailly="Ask Acme Realty"')->toContain('<svg class="ailly-avatar"')->toContain('data-ailly-mic');
    // A brokerage still on the earlier default gets the new one; the greeting reads naturally.
    AillySettings::save($this->site->fresh(), ['enabled' => true, 'name' => 'Ask Ally'], $this->owner);
    expect(AillySettings::for($this->site->fresh())['name'])->toBe('Ask RightAlly')
        ->and(AillySettings::greeting(AillySettings::for($this->site->fresh()), 'Ask RightAlly'))->toStartWith("Hi! I'm the RightAlly assistant.")
        ->and(AillySettings::greeting(AillySettings::for($this->site->fresh()), 'Rae'))->toStartWith("Hi! I'm Rae.");

    $photo = app(MediaLibrary::class)->store($this->site, UploadedFile::fake()->image('ally.jpg', 600, 600), 'Our assistant', $this->owner);
    $this->actingAs($this->owner)->post('/settings/ailly', ['enabled' => true, 'name' => 'Ask Acme', 'photo' => $photo->ulid, 'gate' => 'after', 'gate_after' => 5,
        'visitor_daily' => 20, 'daily_cap' => 300])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post('/settings/ailly', ['enabled' => true, 'name' => 'Ask Acme', 'photo' => str_repeat('A', 26), 'gate' => 'after', 'gate_after' => 5,
        'visitor_daily' => 20, 'daily_cap' => 300])->assertSessionHasErrors('photo');

    $html = (string) $this->get($this->web.'/')->getContent();
    expect($html)->toContain('data-ailly="Ask Acme"')->toContain('<img class="ailly-avatar"')->not->toContain('<svg class="ailly-avatar"');
});

it('uses an agent\'s own name and photo for it on their website, or the brokerage\'s', function (): void {
    $jane = User::factory()->create(['first_name' => 'Jane', 'last_name' => 'Doe']);
    $this->actingAs($jane)->post('/settings/my-website')->assertSessionHasNoErrors();
    $this->actingAs($jane)->post('/settings/my-website/publish', ['live' => true])->assertSessionHasNoErrors();
    expect((string) $this->get($this->web.'/agents/jane-doe')->getContent())->toContain('data-ailly="Ally"'); // the brokerage's

    $this->actingAs($jane)->patch('/settings/my-website', ['name' => 'Jane Doe', 'ailly_name' => 'Ask Jane'])->assertSessionHasNoErrors();
    expect((string) $this->get($this->web.'/agents/jane-doe')->getContent())->toContain('data-ailly="Ask Jane"')
        ->and((string) $this->get($this->web.'/')->getContent())->toContain('data-ailly="Ally"');
    $this->actingAs($jane)->get('/settings/my-website')->assertInertia(fn (Assert $p) => $p->where('site.ailly.name', 'Ask Jane')->where('site.ailly.default_name', 'Ally'));
});

it('takes a visitor\'s thumbs up or down on an answer, for a real chat only', function (): void {
    $c = aillyChat();
    $this->postJson($this->web.'/_ailly/feedback', ['conversation' => $c, 'answer' => 1, 'helpful' => false])->assertJson(['ok' => true]);
    $this->postJson($this->web.'/_ailly/feedback', ['conversation' => str_repeat('A', 26), 'answer' => 1, 'helpful' => true])->assertJson(['ok' => false]);
    $row = DB::table('ai_answer_feedback')->sole();
    expect($row->feature_key)->toBe('sites.ailly')->and($row->ref)->toBe($c.':1')->and($row->user_id)->toBeNull();
    expect((string) $this->get($this->web.'/')->getContent())->toContain('/site-assets/ailly.js?v=12');
});

it('finds homes near the visitor once they share their location, and near a named brand within a short walk', function (): void {
    $c = aillyChat();
    $near = ['reply' => 'Here are a few that match.', 'next_step' => 'see_homes', 'search' => ['q' => null, 'near' => ['place' => 'me', 'miles' => 2]]];

    // No location yet: ask for it, never guess.
    aillyReplies($near);
    $r = aillySay($c, 'Homes within 3 km of me')->assertOk()->assertJson(['next_step' => 'use_location', 'homes' => []]);
    expect($r->json('reply'))->toContain('Use my location');

    // Shared for this question: the nearest homes, each with how far.
    aillyReplies($near);
    $r = $this->postJson($this->web.'/_ailly/message', ['conversation' => $c, 'message' => 'Homes within 3 km of me', 'lat' => 30.2612, 'lng' => -97.7501])->assertOk();
    expect($r->json('homes'))->toHaveCount(3)->and($r->json('homes.0.nearby'))->toContain('mi away');

    // Near a Starbucks: only homes within a short walk of one (OpenStreetMap, no key).
    DB::connection(Connections::control())->table('outside_services')->updateOrInsert(['tenant_id' => 0, 'service' => 'nearby_places'],
        ['provider' => 'osm', 'mode' => 'live', 'test_keys' => Crypt::encryptString('{"host":"https://overpass.example/api/interpreter"}'),
            'live_keys' => Crypt::encryptString('{"host":"https://overpass.example/api/interpreter"}'), 'test_contacts' => '', 'created_at' => now(), 'updated_at' => now()]);
    Illuminate\Support\Facades\Http::fake(['overpass.example/*' => Http::response(['elements' => [['type' => 'node', 'lat' => 30.27, 'lon' => -97.75, 'tags' => ['name' => 'Starbucks', 'brand' => 'Starbucks']]]])]);
    aillyReplies(['reply' => 'Here are a few that match.', 'next_step' => 'see_homes', 'search' => ['near' => ['place' => 'me', 'miles' => 5, 'brand' => 'Starbucks', 'brand_within_miles' => 0.5]]]);
    $r = $this->postJson($this->web.'/_ailly/message', ['conversation' => $c, 'message' => 'Near a Starbucks', 'lat' => 30.26, 'lng' => -97.75])->assertOk();
    expect(collect($r->json('homes'))->pluck('nearby')->all())->each->toContain('to Starbucks')
        ->and(count($r->json('homes')))->toBeLessThan(4);
    // Overpass turns away requests that don't say who is asking (HTTP 406), so RightAlly names itself.
    Illuminate\Support\Facades\Http::assertSent(fn ($req) => str_contains((string) ($req->data()['data'] ?? ''), 'Starbucks')
        && str_starts_with($req->header('User-Agent')[0] ?? '', 'RightAlly/1.0 (+') && $req->header('Referer') !== []);

    // A place that is not on the map: ask again, plainly.
    aillyReplies(['reply' => 'Here are a few.', 'next_step' => 'see_homes', 'search' => ['near' => ['place' => 'Nowhereville', 'miles' => 3]]]);
    expect(aillySay($c, 'Near Nowhereville')->json('reply'))->toContain("couldn't find that place");
});

it('tells a visitor on a home\'s page what it would cost a month, as an estimate', function (): void {
    $home = Listing::query()->orderBy('id')->firstOrFail();
    $c = (string) $this->postJson($this->web.'/_ailly/start', ['vid' => 'vid_abcdefghijklmnop', 'page' => '/homes/'.$home->ulid])->json('conversation');
    aillyReplies(['reply' => 'About that per month, as an estimate.']);
    aillySay($c, 'What would I pay a month?');
    expect(json_encode($this->ai->requests[0]))->toContain('Estimated monthly cost of this home: about $');
});

it('adds the drive time from the home on the page to a place the visitor named, as an estimate', function (): void {
    config(['services.mapbox.public_token' => 'pk.test']);
    Illuminate\Support\Facades\Http::fake([
        'api.mapbox.com/search/geocode/*' => Http::response(['features' => [['geometry' => ['coordinates' => [-97.74, 30.27]]]]]),
        'api.mapbox.com/directions/*' => Http::response(['routes' => [['duration' => 1090, 'distance' => 13200]]]),
    ]);
    $home = Listing::query()->orderBy('id')->firstOrFail();
    $c = (string) $this->postJson($this->web.'/_ailly/start', ['vid' => 'vid_abcdefghijklmnop', 'page' => '/homes/'.$home->ulid])->json('conversation');
    aillyReplies(['reply' => 'Good question.', 'commute' => ['to' => 'Downtown Austin']]);

    expect(aillySay($c, 'How long is the drive to downtown?')->json('reply'))
        ->toBe('Good question. Driving to Downtown Austin takes about 18 minutes (8.2 miles) with typical traffic. That\'s an estimate; times change through the day.');
    Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_contains($r->url(), 'driving-traffic/-97.75000,30.26000;-97.74000,30.27000'));

    // Not on a home's page: nothing to measure from, so nothing is added.
    $other = (string) $this->postJson($this->web.'/_ailly/start', ['vid' => 'vid_zyxwvutsrqponmlk', 'page' => '/homes'])->json('conversation');
    aillyReplies(['reply' => 'Good question.', 'commute' => ['to' => 'Downtown Austin']]);
    expect(aillySay($other, 'How long is the drive to downtown?')->json('reply'))->toBe('Good question.');
});

it('alerts the website\'s agent once when a visitor looks ready but has not left details, with a link to join', function (): void {
    $agent = User::factory()->create(['first_name' => 'Pat']);
    $c = aillyChat();
    aillyReplies(['reply' => 'Happy to help.', 'lead_score' => 85]);
    aillySay($c, 'We are pre-approved and want to buy next month');
    aillyReplies(['reply' => 'Sure.', 'lead_score' => 90]);
    aillySay($c, 'Can we see homes this weekend?');

    Notification::assertSentToTimes($this->owner, LeadAlert::class, 1);
    Notification::assertSentTo($this->owner, LeadAlert::class, fn ($n) => str_contains($n->url, '/ailly/chats/'.$c));
    Notification::assertNotSentTo($agent, LeadAlert::class);
});

it('carries what the visitor asked for to the homes page, so "Save a search" saves their needs', function (): void {
    $c = aillyChat();
    aillyReplies(['reply' => 'Here are a few that match.', 'next_step' => 'save_search', 'search' => ['q' => 'Katy', 'max_price' => 450000, 'beds' => 3]]);
    expect(aillySay($c, '3 bed homes in Katy under 450k, send me alerts')->json('search_url'))->toBe('/homes?q=Katy&max_price=450000&beds=3');
    aillyReplies(['reply' => 'Happy to help.']);
    expect(aillySay($c, 'Thanks')->json('search_url'))->toBeNull();
    expect(Assistant::searchUrl(['near' => ['place' => 'me', 'miles' => 3]]))->toBeNull()
        ->and(Assistant::searchUrl(['near' => ['place' => '77081'], 'min_price' => 300000]))->toBe('/homes?q=77081&min_price=300000');
});

it('makes a lead from the name, phone and email a visitor types in the chat, without asking again (QA 17 Dec B046)', function (): void {
    expect(Assistant::detailsIn('I want a 3 bed home under $450,000. I\'m Ally Lead QA, 713-555-0199, Ally.Lead@Example.com'))
        ->toBe(['name' => 'Ally Lead QA', 'email' => 'ally.lead@example.com', 'phone' => '7135550199'])
        ->and(Assistant::detailsIn('Homes under 450000 with 3 beds please'))->toBeNull()
        ->and(Assistant::detailsIn('call me on (713) 555 0142'))->toBe(['name' => '', 'email' => '', 'phone' => '7135550142']);

    $c = aillyChat();
    aillyReplies(['reply' => 'Bellaire has lovely 3 bedroom homes.']);
    $r = aillySay($c, 'I want to buy a 3 bed home in Bellaire. Please have an agent call me. I\'m Ally Lead QA, 713-555-0199, ally.lead@example.com')->assertOk();
    expect($r->json('reply'))->toStartWith('Thanks, Ally! I\'ve passed your details to an agent.')->and($r->json('needs_contact'))->toBeFalse();
    $lead = Lead::query()->sole();
    $contact = Contact::query()->findOrFail($lead->contact_id);
    expect($contact->first_name)->toBe('Ally')->and($contact->primary_email)->toBe('ally.lead@example.com');

    // Typing them again does not make a second lead.
    aillyReplies(['reply' => 'Sure.']);
    aillySay($c, 'Again: 713-555-0199')->assertOk();
    expect(Lead::query()->count())->toBe(1);
});

it('does not offer "keep chatting" on the contact card when the assistant is switched off (Story 0)', function (): void {
    $js = (string) file_get_contents(public_path('site-assets/ailly.js'));
    // The chat box is hidden before the contact card is drawn, and the card only offers "keep chatting" while the box shows.
    expect(strpos($js, 'form.hidden = true;'))->toBeLessThan(strpos($js, "add({ role: 'ailly', text: t('off') });"))
        ->and($js)->toContain('if (!form.hidden) f.appendChild(later);');
});

it('thanks the visitor once, and hands their details to the booking form so it does not ask again (QA 24 Dec BUG-022, FB-25)', function (): void {
    expect(Assistant::withoutThanks('Thanks, Alex! Here are some times.'))->toBe('Here are some times.')
        ->and(Assistant::withoutThanks('Thank you so much. Bellaire is lovely.'))->toBe('Bellaire is lovely.')
        ->and(Assistant::withoutThanks('Bellaire is lovely.'))->toBe('Bellaire is lovely.');

    $c = aillyChat();
    aillyReplies(['reply' => 'Thanks, Alex! Bellaire has lovely 3 bedroom homes.']);
    $r = aillySay($c, 'I want a showing in Bellaire. I\'m Alex Rivera, 713-555-0123, alex@example.com')->assertOk();
    expect($r->json('reply'))->toBe('Thanks, Alex! I\'ve passed your details to an agent. Bellaire has lovely 3 bedroom homes.')
        ->and(substr_count((string) $r->json('reply'), 'Thanks'))->toBe(1)
        ->and($r->json('visitor'))->toBe(['name' => 'Alex Rivera', 'email' => 'alex@example.com', 'phone' => '7135550123']);

    aillyReplies(['reply' => 'Sure.']);
    expect(aillySay($c, 'What schools are near?')->json('visitor'))->toBeNull();
});
