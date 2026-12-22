<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Billing\SeatGrace;
use Modules\Core\Identity\Actions\ManageUserStatus;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\DomainResolver;
use Modules\Core\Tenancy\Host;
use Modules\Core\Tenancy\Models\TenantDomain;
use Modules\Core\Tenancy\TenantContext;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Consent;
use Modules\Crm\Inbox\MessageMail;
use Modules\Crm\Leads\LeadAlert;
use Modules\Crm\Leads\LeadRouting;
use Modules\Crm\Models\Activity;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\Conversation;
use Modules\Crm\Models\Lead;
use Modules\Crm\Models\LeadSource;
use Modules\Crm\Models\Message;
use Modules\Crm\Models\Referral;
use Modules\Crm\Models\Task;
use Modules\Crm\Searches\SavedSearches;
use Modules\Listings\Access\MlsAccess;
use Modules\Listings\Feed\FakeResoFeed;
use Modules\Listings\Feed\ResoFeed;
use Modules\Listings\Models\Listing;
use Modules\Listings\Models\MlsAuthorization;
use Modules\Listings\Models\MlsSource;
use Modules\Listings\Models\RulesProfile;
use Modules\Listings\Search\ListingSearch;
use Modules\Listings\Sync\ListingSync;
use Modules\Recruiting\SelfJoin;
use Modules\Roster\Brokerage\BrokerageLicences;
use Modules\Roster\Verification\ServiceVerifier;
use Modules\Sites\Agents\FirmAgents;
use Modules\Sites\AgentSites;
use Modules\Sites\Content\SocialLinks;
use Modules\Sites\Http\Controllers\BusinessCardController;
use Modules\Sites\Mail\SearchInviteMail;
use Modules\Sites\Mail\SignInCodeMail;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SiteEvent;
use Modules\Sites\Models\SitePage;
use Modules\Sites\Models\SitePost;
use Modules\Sites\Models\SiteVisitor;
use Modules\Sites\SiteSetup;
use Modules\Sites\Tools\HomeCalculators;

require_once __DIR__.'/../Contracts/contract-helpers.php';

/* Sprint 17C-3b: agent websites, the brand kit, the agent directory, agent domains and landing pages. */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-06-01 15:00', 'UTC'));
    Notification::fake();
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create();
    $this->ann = User::factory()->create(['first_name' => 'Ann', 'last_name' => 'Router']);
    app(LeadRouting::class)->saveRule(['name' => 'Ann', 'method' => 'agent', 'agent_ids' => [$this->ann->id]], $this->owner);
    $this->jane = User::factory()->create(['first_name' => 'Jane', 'last_name' => 'Doe', 'phone' => '+15125550177']);
    $this->web = 'http://acme.rightally.site';
    $sites = app(SiteSetup::class);
    $this->brokerage = $sites->create('aurum', ['phone' => '(512) 555-0100'], $this->owner);
    $sites->publish($this->brokerage, true, $this->owner);

    // Jane's roster credentials: her licence and MLS id.
    foreach ([['licence', 'TX', '0712345'], ['mls', null, 'AGT1']] as [$kind, $state, $number]) {
        DB::table('roster_credentials')->insert(['ulid' => (string) Str::ulid(), 'tenant_id' => $this->tenant->id, 'user_id' => $this->jane->id, 'kind' => $kind,
            'state_code' => $state, 'number' => $number, 'status' => 'current', 'created_at' => now(), 'updated_at' => now()]);
    }
    app()->instance(ResoFeed::class, $feed = new FakeResoFeed);
    $source = MlsSource::query()->create(['key' => 'actris', 'name' => 'ACTRIS', 'states' => ['TX'], 'provider' => 'mls_grid', 'base_url' => 'https://api.mlsgrid.com/v2',
        'credentials' => ['token' => 't'], 'status' => 'active']);
    $feed->records = [agHome(1, 'AGT1'), agHome(2, 'OTHER'), agHome(3, 'AGT1')];
    app(ListingSync::class)->run($source);
    $a = MlsAuthorization::query()->create(['tenant_id' => $this->tenant->id, 'mls_source_id' => $source->id, 'broker_mls_id' => 'B1', 'scopes' => ['idx'], 'status' => 'pending']);
    app(MlsAccess::class)->approve($a, ['idx'], null, null, User::factory()->hqStaff()->make());
});

function agHome(int $i, string $agent): array
{
    return ['ListingKey' => 'A'.$i, 'ListingId' => 'MLS'.$i, 'StandardStatus' => 'Active', 'PropertyType' => 'Residential', 'ListPrice' => 500000 + $i * 1000, 'BedroomsTotal' => 3,
        'StreetNumber' => (string) (200 + $i), 'StreetName' => 'Pine Rd', 'City' => 'Austin', 'StateOrProvince' => 'TX', 'PostalCode' => '78704', 'ListOfficeName' => 'Acme Realty',
        'ListAgentMlsId' => $agent, 'ModificationTimestamp' => '2026-05-20T00:0'.$i.':00Z'];
}

function janeSite(object $t, bool $live = true): Site
{
    $t->actingAs($t->jane)->post('/settings/my-website')->assertSessionHasNoErrors();
    $site = Site::query()->where('kind', 'agent')->sole();
    $t->actingAs($t->jane)->patch('/settings/my-website', ['name' => 'Jane Doe', 'tagline' => 'South Austin specialist', 'bio' => 'Twelve years helping buyers.',
        'phone' => '(512) 555-0177', 'email' => 'jane@acme.test', 'areas' => '78704, Travis Heights', 'languages' => 'English, Spanish'])->assertSessionHasNoErrors();
    if ($live) {
        $t->actingAs($t->jane)->post('/settings/my-website/publish', ['live' => true])->assertSessionHasNoErrors();
    }

    return $site->refresh();
}

it('gives each agent a website with their own listings, license and brokerage credit', function (): void {
    assertPageContract($this->actingAs($this->jane)->get('/settings/my-website'), 'settings/my-website');
    $site = janeSite($this, false);
    expect($site->slug)->toBe('jane-doe')->and($site->template)->toBe('aurum');
    $this->get($this->web.'/agents/jane-doe')->assertNotFound(); // draft
    $this->actingAs($this->jane)->post('/settings/my-website/publish', ['live' => true]);

    $html = (string) $this->get($this->web.'/agents/jane-doe')->assertOk()->getContent();
    expect($html)->toContain('<title>Jane Doe | Real Estate Agent at ')->toContain('South Austin specialist') // long brokerage names are shortened in the title
        ->toContain('<small>'.e($this->tenant->name).'</small>')->toContain('Brokered by')->toContain('TX license 0712345')
        ->toContain('tel:5125550177')->toContain('201 Pine Rd')->toContain('203 Pine Rd')->not->toContain('202 Pine Rd') // only her listings
        ->toContain('"@type":"RealEstateAgent","@id":"http://acme.rightally.site/agents/jane-doe#agent"')
        ->toContain('"parentOrganization":{"@id":"http://acme.rightally.site/#organization"}')->toContain('"value":"0712345"')
        ->toContain('"knowsLanguage":["English","Spanish"]')->toContain('Equal Housing Opportunity')
        ->toContain('name="agent" value="'.$site->ulid.'"')->toContain('<link rel="canonical" href="http://acme.rightally.site/agents/jane-doe">');

    $dir = (string) $this->get($this->web.'/agents')->assertOk()->getContent();
    expect($dir)->toContain('href="/agents/jane-doe"')->toContain('"@type":"ItemList"')->toContain('Speaks English, Spanish');
    expect((string) $this->get($this->web.'/agents?language=French')->getContent())->not->toContain('href="/agents/jane-doe"');
    expect((string) $this->get($this->web.'/agents?q=travis')->getContent())->toContain('href="/agents/jane-doe"');
    expect((string) $this->get($this->web.'/sitemap.xml')->getContent())->toContain('<loc>http://acme.rightally.site/agents/jane-doe</loc>');
    expect((string) $this->get($this->web.'/llms.txt')->getContent())->toContain('## Our agents')->toContain('[Jane Doe](http://acme.rightally.site/agents/jane-doe): 78704, Travis Heights (speaks English, Spanish)');
});

it('sends leads from an agent website to that agent, not the routing rules', function (): void {
    $site = janeSite($this);
    $form = ['name' => 'Pat Buyer', 'email' => 'pat@x.test', 'message' => 'Hi Jane', 'agent' => $site->ulid, 'return' => '/agents/jane-doe', 't' => Crypt::encryptString((string) (time() - 30))];
    $this->post($this->web.'/_lead', $form)->assertRedirect();
    $lead = Lead::query()->sole();
    expect($lead->assigned_user_id)->toBe($this->jane->id)->and(LeadSource::query()->find($lead->source_id)?->name)->toBe('Agent website');

    // Without an agent, the brokerage's routing applies.
    $this->post($this->web.'/_lead', [...$form, 'email' => 'sam@x.test', 'agent' => null]);
    expect(Lead::query()->latest('id')->first()->assigned_user_id)->toBe($this->ann->id);

    // A forged or offline agent site is ignored.
    $this->actingAs($this->owner)->post('/settings/website/agents/'.$site->ulid.'/publish', ['live' => false])->assertSessionHasNoErrors();
    $this->post($this->web.'/_lead', [...$form, 'email' => 'lee@x.test']);
    expect(Lead::query()->latest('id')->first()->assigned_user_id)->toBe($this->ann->id);
});

it('applies the broker brand kit to what agents may change', function (): void {
    $site = janeSite($this);
    $page = SitePage::query()->where('site_id', $site->id)->where('path', '/')->sole();
    $brokerHome = SitePage::query()->where('site_id', $this->brokerage->id)->where('path', '/')->sole();
    $sections = [['type' => 'text', 'props' => ['title' => 'Hello from Jane', 'body' => 'My story.']]];

    $this->actingAs($this->jane)->putJson('/settings/website/pages/'.$page->ulid.'/draft', ['sections' => $sections])->assertOk(); // sections allowed by default
    $this->actingAs($this->jane)->putJson('/settings/website/pages/'.$brokerHome->ulid.'/draft', ['sections' => $sections])->assertForbidden();
    $this->actingAs($this->ann)->putJson('/settings/website/pages/'.$page->ulid.'/draft', ['sections' => $sections])->assertForbidden();
    $this->actingAs($this->jane)->patch('/settings/my-website', ['template' => 'modern', 'brand' => ['primary' => '#ff0000']]);
    expect($site->refresh()->template)->toBe('aurum')->and($site->brand['primary'] ?? null)->not->toBe('#ff0000'); // not allowed

    $this->actingAs($this->owner)->post('/settings/website/agents', ['enabled' => true, 'template' => true, 'colours' => true, 'sections' => false, 'domain' => false])->assertSessionHasNoErrors();
    $this->actingAs($this->jane)->putJson('/settings/website/pages/'.$page->ulid.'/draft', ['sections' => $sections])->assertForbidden();
    $this->actingAs($this->jane)->patch('/settings/my-website', ['template' => 'modern', 'brand' => ['primary' => '#ff0000', 'accent' => '#00ff00']]);
    expect($site->refresh()->template)->toBe('modern');
    $html = (string) $this->get($this->web.'/agents/jane-doe')->getContent();
    expect($html)->toContain('class="theme-modern ')->toContain('--brand: #ff0000')->toContain('Equal Housing Opportunity');

    $this->actingAs($this->owner)->post('/settings/website/agents', ['enabled' => false, 'template' => false, 'colours' => false, 'sections' => false, 'domain' => false]);
    $this->get($this->web.'/agents/jane-doe')->assertNotFound();
    expect((string) $this->get($this->web.'/agents')->getContent())->not->toContain('jane-doe');
    $this->actingAs($this->owner)->get('/settings/website')->assertInertia(fn (Assert $p) => $p->where('agent_rules.enabled', false)->where('agent_sites.0.slug', 'jane-doe'));
});

it('serves an agent website on the agent\'s own domain, with leads going to them', function (): void {
    $site = janeSite($this);
    $this->actingAs($this->jane)->post('/settings/my-website/domains', ['host' => 'www.janedoehomes.com'])->assertSessionHasErrors('host'); // not allowed yet
    $this->actingAs($this->owner)->post('/settings/website/agents', ['enabled' => true, 'template' => false, 'colours' => false, 'sections' => true, 'domain' => true]);
    $this->actingAs($this->jane)->post('/settings/my-website/domains', ['host' => 'www.janedoehomes.com'])->assertSessionHasNoErrors();
    $domain = TenantDomain::query()->where('host', 'www.janedoehomes.com')->sole();
    expect($domain->site_ulid)->toBe($site->ulid)->and($domain->purpose)->toBe('website');
    $domain->forceFill(['verification_status' => 'verified'])->save();
    app(DomainResolver::class)->forget('www.janedoehomes.com');

    $home = (string) $this->get('http://www.janedoehomes.com/')->assertOk()->getContent();
    expect($home)->toContain('South Austin specialist')->toContain('<link rel="canonical" href="http://www.janedoehomes.com/">')->toContain('Brokered by');
    expect((string) $this->get('http://www.janedoehomes.com/homes')->assertOk()->getContent())->toContain('<small>'.e($this->tenant->name).'</small>');

    $this->post('http://www.janedoehomes.com/_lead', ['name' => 'Kim', 'email' => 'kim@x.test', 'return' => '/', 't' => Crypt::encryptString((string) (time() - 30))]);
    expect(Lead::query()->sole()->assigned_user_id)->toBe($this->jane->id);

    $this->actingAs($this->jane)->post('/settings/my-website/publish', ['live' => false]);
    $this->get('http://www.janedoehomes.com/')->assertNotFound();
});

it('makes landing pages for ads: no menu, hidden from search engines, leads reported under the page', function (): void {
    $this->actingAs($this->owner)->post('/settings/website/pages', ['path' => '/free-home-value', 'title' => 'Free home value in 78704', 'layout' => 'landing'])->assertRedirect();
    $page = SitePage::query()->where('path', '/free-home-value')->sole();
    expect($page->layout)->toBe('landing')->and($page->noindex)->toBeTrue();
    $this->actingAs($this->owner)->post('/settings/website/pages/'.$page->ulid.'/publish');

    $html = (string) $this->get($this->web.'/free-home-value?utm_source=facebook&utm_campaign=spring')->assertOk()->getContent();
    expect($html)->not->toContain('<nav aria-label="Main">')->not->toContain('data-account')->toContain('content="noindex, follow"')
        ->toContain('Equal Housing Opportunity')->toContain('action="/_lead"');

    $this->post($this->web.'/_lead', ['name' => 'Lu', 'email' => 'lu@x.test', 'return' => '/free-home-value', 'landing_url' => $this->web.'/free-home-value?utm_source=facebook&utm_campaign=spring',
        't' => Crypt::encryptString((string) (time() - 30))])->assertRedirect($this->web.'/free-home-value?sent=1#contact');
    $lead = Lead::query()->sole();
    expect(LeadSource::query()->find($lead->source_id)?->name)->toBe('Landing page: Free home value in 78704')
        ->and($lead->utm['utm_campaign'] ?? null)->toBe('spring');
    expect(AgentSites::rules()['enabled'])->toBeTrue();
});

/* AW1: referral links and QR codes, approval before agent websites go live, and the website calculators (specs/websites/18). */

it('gives agents a referral link and QR code that send later leads to them', function (): void {
    $site = janeSite($this);
    $this->actingAs($this->jane)->get('/settings/my-website')->assertInertia(fn ($p) => $p->where('site.referral', fn ($u) => str_ends_with((string) $u, '/r/jane-doe')));
    $qr = $this->actingAs($this->jane)->get('/settings/my-website/qr.png')->assertOk()->assertHeader('Content-Type', 'image/png');
    expect(substr((string) $qr->getContent(), 1, 3))->toBe('PNG');

    $r = $this->get($this->web.'/r/jane-doe?to=/homes')->assertRedirect($this->web.'/homes')->assertHeader('Cache-Control', 'no-store, private');
    $cookie = collect($r->headers->getCookies())->first(fn ($c) => $c->getName() === 'ra_agent');
    expect($cookie)->not->toBeNull()->and($cookie->isHttpOnly())->toBeTrue();
    $this->get($this->web.'/r/jane-doe?to=//evil.example')->assertRedirect($this->web.'/agents/jane-doe'); // only this site
    $this->get($this->web.'/r/nobody')->assertRedirect($this->web.'/');

    // Days later the visitor sends the brokerage contact form: it goes to Jane, not the routing rules.
    $form = ['name' => 'Ref Buyer', 'email' => 'ref@x.test', 'message' => 'Hello', 'return' => '/contact', 't' => Crypt::encryptString((string) (time() - 30))];
    $this->withUnencryptedCookie('ra_agent', $cookie->getValue())->post($this->web.'/_lead', $form)->assertRedirect();
    expect(Lead::query()->latest('id')->first()->assigned_user_id)->toBe($this->jane->id);

    // The broker can switch referral links off.
    $this->actingAs($this->owner)->post('/settings/website/agents', ['enabled' => true, 'template' => false, 'colours' => false, 'sections' => true, 'domain' => false,
        'referrals' => false, 'approval' => false])->assertSessionHasNoErrors();
    $this->get($this->web.'/r/jane-doe')->assertRedirect($this->web.'/');
    $this->actingAs($this->jane)->get('/settings/my-website/qr.png')->assertNotFound();
});

it('lets the broker approve agent websites before they go live', function (): void {
    $this->actingAs($this->owner)->post('/settings/website/agents', ['enabled' => true, 'template' => false, 'colours' => false, 'sections' => true, 'domain' => false,
        'referrals' => true, 'approval' => true])->assertSessionHasNoErrors();
    $site = janeSite($this);
    expect($site->status)->toBe('review');
    $this->get($this->web.'/agents/jane-doe')->assertNotFound();
    $this->actingAs($this->owner)->get('/settings/website')->assertInertia(fn ($p) => $p->where('agent_sites.0.status', 'review'));
    $this->actingAs($this->owner)->post('/settings/website/agents/'.$site->ulid.'/publish', ['live' => true])->assertSessionHasNoErrors();
    expect($site->refresh()->status)->toBe('live');
    $this->get($this->web.'/agents/jane-doe')->assertOk();
});

it('has free calculators that work without JavaScript and are found by search engines', function (): void {
    $hub = (string) $this->get($this->web.'/calculators')->assertOk()->getContent();
    expect($hub)->toContain('href="/calculators/mortgage"')->toContain('href="/calculators/affordability"')->toContain('href="/calculators/rent-vs-buy"');

    $page = (string) $this->get($this->web.'/calculators/mortgage')->assertOk()->assertHeader('Cache-Control', 'max-age=300, public, s-maxage=900')->getContent();
    expect($page)->toContain('"@type":"FAQPage"')->toContain('"@type":"HowTo"')->toContain('<link rel="canonical" href="http://acme.rightally.site/calculators/mortgage">')
        ->toContain('a month');

    $mine = (string) $this->get($this->web.'/calculators/mortgage?price=500,000&down_pct=10&rate=6&years=30&tax_rate=1&insurance=100&hoa=50')->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')->getContent();
    $m = HomeCalculators::mortgage(500000, 10, 6, 30, 1, 100, 50, 0.5);
    expect($m['principal_interest'])->toBe(2698)->and($m['tax'])->toBe(417)->and($m['pmi'])->toBe(188)->and($m['total'])->toBe(3452)
        ->and($mine)->toContain('$3,452')->toContain('Mortgage insurance')->toContain('content="noindex');

    $a = HomeCalculators::affordability(120000, 500, 60000, 6.5, 30, 1.2, 150, 0, HomeCalculators::defaults(null)['pmi_rate']); // B151: with mortgage insurance
    expect($a['monthly'])->toBe(2800)->and($a['price'])->toBeGreaterThan(380000)->toBeLessThan(500000); // less once mortgage insurance is counted
    expect((string) $this->get($this->web.'/calculators/affordability?income=120000&debts=500&down=60000&rate=6.5')->getContent())->toContain('/homes?max_price='.$a['price']);

    $rb = HomeCalculators::rentVsBuy(2500, 400000, 20, 6.5, 30, 10, 1.2, 150, 3, 3);
    expect($rb['better'])->toBeIn(['buy', 'rent'])->and($rb['rent_total'])->toBeGreaterThan(300000);
    $this->get($this->web.'/calculators/nope')->assertNotFound();

    // The brokerage's own figures.
    $this->actingAs($this->owner)->post('/settings/website/calculators', ['rate' => 5.875, 'down_pct' => 15, 'tax_rate' => 2.1, 'insurance' => 175])->assertSessionHasNoErrors();
    expect((string) $this->get($this->web.'/calculators/mortgage')->getContent())->toContain('value="5.875"')->toContain('value="2.1"');
    expect((string) $this->get($this->web.'/sitemap.xml')->getContent())->toContain('/calculators/rent-vs-buy</loc>');
    expect((string) $this->get($this->web.'/llms.txt')->getContent())->toContain('/calculators/affordability');
});

it('remembers the agent whose page a visitor opened, shows "Your agent" on other pages, and sends their leads to the agent (AG2)', function (): void {
    janeSite($this);
    // The agent's page stays cached for everyone; the page itself asks to remember Jane.
    $page = $this->get($this->web.'/agents/jane-doe')->assertOk();
    expect(collect($page->headers->getCookies())->first(fn ($c) => $c->getName() === 'ra_agent'))->toBeNull()
        ->and($page->getContent())->toContain('data-your-agent');

    $this->get($this->web.'/_ref')->assertNoContent(); // a visitor who came with no agent
    $this->get($this->web.'/_ref?remember=nobody')->assertNoContent();
    $r = $this->get($this->web.'/_ref?remember=jane-doe')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJson(['name' => 'Jane Doe', 'url' => '/agents/jane-doe']);
    $cookie = collect($r->headers->getCookies())->first(fn ($c) => $c->getName() === 'ra_agent');
    expect($cookie)->not->toBeNull()->and($cookie->isHttpOnly())->toBeTrue();

    // On any other page: who the visitor is with.
    $this->withUnencryptedCookie('ra_agent', $cookie->getValue())->get($this->web.'/_ref')->assertOk()->assertJson(['first_name' => 'Jane']);

    // Their lead later, from the brokerage's contact form, goes to Jane.
    $form = ['name' => 'Page Buyer', 'email' => 'page@x.test', 'message' => 'Hello', 'return' => '/contact', 't' => Crypt::encryptString((string) (time() - 30))];
    $this->withUnencryptedCookie('ra_agent', $cookie->getValue())->post($this->web.'/_lead', $form)->assertRedirect();
    expect(Lead::query()->latest('id')->first()->assigned_user_id)->toBe($this->jane->id);

    // A broker who switched referral links off: nothing is remembered.
    $this->actingAs($this->owner)->post('/settings/website/agents', ['enabled' => true, 'template' => false, 'colours' => false, 'sections' => true, 'domain' => false,
        'referrals' => false, 'approval' => false]);
    auth()->logout();
    $this->unencryptedCookies = [];
    expect(collect($this->get($this->web.'/_ref?remember=jane-doe')->headers->getCookies())->first(fn ($c) => $c->getName() === 'ra_agent'))->toBeNull();
});

it('opens an agent\'s page with their profile: photo or initials, Call/Text/Email, areas, and their own contact form (AG7)', function (): void {
    janeSite($this);
    $html = (string) $this->get($this->web.'/agents/jane-doe')->assertOk()->getContent();
    expect($html)->toContain('class="agent-hero"')->toContain('<h1 class="agent-name"')->toContain('Jane Doe</h1>')
        ->toContain('Real estate agent with <strong>')->toContain('South Austin specialist')
        ->toContain('<li>Travis Heights</li>')->toContain('href="tel:5125550177"')->toContain('href="sms:5125550177"')->toContain('href="mailto:jane@acme.test"')
        ->toContain('class="agent-monogram"')->toContain('>JD</span>') // no photo yet: her initials
        ->toContain('class="agent-dock"')->toContain('TX real estate license 0712345')
        ->toContain('Twelve years helping buyers.') // "About Jane" uses her bio
        ->toContain('Message Jane')->not->toContain('Office hours')->not->toContain('Send us a message')
        ->not->toContain('Helping you buy and sell with'); // the old opening is gone
});

it('shows an agent\'s own social media, and the office\'s phone, email and social media for what they leave empty (owner, Dec 2026)', function (): void {
    $this->brokerage->forceFill(['info' => ['email' => 'hello@acme.test', 'social' => ['facebook' => 'https://www.facebook.com/acmerealty', 'youtube' => 'https://www.youtube.com/@acme']]
        + $this->brokerage->info])->save();
    $site = janeSite($this);

    // Her own links: an @name, a link without https, a full link; one pointing somewhere else is refused (QA 18 Dec W049) and the rest saved.
    $this->actingAs($this->jane)->patch('/settings/my-website', ['name' => 'Jane Doe', 'phone' => '(512) 555-0177', 'email' => 'jane@acme.test',
        'social' => ['instagram' => '@janesells', 'linkedin' => 'linkedin.com/in/janedoe', 'zillow' => 'https://www.zillow.com/profile/janedoe', 'facebook' => 'https://evil.test/janedoe']])
        ->assertSessionHasErrors('social.facebook');
    expect($site->fresh()->info['social'])->toEqual(['instagram' => 'https://www.instagram.com/janesells', 'linkedin' => 'https://linkedin.com/in/janedoe', 'zillow' => 'https://www.zillow.com/profile/janedoe']);
    $html = (string) $this->get($this->web.'/agents/jane-doe')->assertOk()->getContent();
    expect($html)->toContain('Follow Jane')->toContain('aria-label="Jane Doe on Instagram"')->toContain('href="https://www.instagram.com/janesells"')
        ->toContain('Call Jane')->toContain('href="sms:5125550177"')->not->toContain('evil.test')->not->toContain('Follow Acme')
        ->toContain('"sameAs":["https://www.instagram.com/janesells"'); // search engines link her profiles to her

    // Nothing of her own: the office's phone (no texting a landline), email and social media, said so.
    $this->actingAs($this->jane)->patch('/settings/my-website', ['name' => 'Jane Doe', 'phone' => '', 'email' => '', 'social' => []])->assertSessionHasNoErrors();
    $html = (string) $this->get($this->web.'/agents/jane-doe')->assertOk()->getContent();
    expect($html)->toContain('Call the office')->toContain('href="tel:5125550100"')->not->toContain('href="sms:')
        ->toContain('Email the office')->toContain('href="mailto:hello@acme.test"')
        ->toContain('aria-label="'.e($this->brokerage->displayName()).' on Facebook"')->toContain('rel="noopener"');
});

it('cleans social media links: only the network\'s own site, over https', function (): void {
    expect(SocialLinks::clean(['instagram' => '@jane.sells', 'x' => 'twitter.com/jane', 'tiktok' => '@jane', 'youtube' => 'http://youtu.be/abc',
        'google' => 'javascript:alert(1)', 'linkedin' => 'https://linkedin.com.evil.test/in/x', 'facebook' => 'https://m.facebook.com/jane', 'myspace' => 'https://myspace.com/j']))
        ->toBe(['facebook' => 'https://m.facebook.com/jane', 'instagram' => 'https://www.instagram.com/jane.sells', 'youtube' => 'https://youtu.be/abc', 'tiktok' => 'https://www.tiktok.com/@jane',
            'x' => 'https://twitter.com/jane']);
});

it('lets an agent add ready-made pages, which join their menu and fill themselves in (owner, Dec 2026)', function (): void {
    $site = janeSite($this);
    foreach (['about', 'neighborhoods', 'sold', 'reviews', 'contact'] as $type) {
        $this->actingAs($this->jane)->post('/settings/my-website/pages', ['type' => $type, 'on' => true])->assertSessionHasNoErrors();
    }
    $this->actingAs($this->jane)->get('/settings/my-website')->assertInertia(fn (Assert $p) => $p->where('site.library.2', ['type' => 'sold', 'label' => "Homes I've sold",
        'hint' => 'Your closed sales from the MLS, as your MLS allows on websites.', 'path' => '/sold', 'on' => true]));

    // Her menu: Home, home search and home value inside her website, then her pages, Contact last.
    $html = (string) $this->get($this->web.'/agents/jane-doe')->assertOk()->getContent();
    expect($html)->toContain('Jane Doe is part of <a href="/">')->toContain('href="/agents">Meet our other agents')
        ->toContain('data-base="/agents/jane-doe"')->toContain('href="/agents/jane-doe/homes" >Homes for sale')->toContain('href="/agents/jane-doe/home-value" >Home value')
        ->toContain('href="/agents/jane-doe/about" >About')->toContain('href="/agents/jane-doe/sold" >Sold')->toContain('href="/agents/jane-doe/contact" >Contact');
    $this->get($this->web.'/agents/jane-doe/about')->assertOk()->assertSee('About Jane')->assertSee('Twelve years helping buyers.')->assertSee('How Jane can help');
    $this->get($this->web.'/agents/jane-doe/neighborhoods')->assertOk()->assertSee('Neighborhoods Jane knows')->assertSee('Travis Heights');
    $this->get($this->web.'/agents/jane-doe/reviews')->assertOk();

    // Homes I've sold: none until her MLS allows sold homes on websites; then her closed sale, marked Sold.
    $this->get($this->web.'/agents/jane-doe/sold')->assertOk()->assertSee("Jane's recent sales will show here as they close.", false);
    $rules = RulesProfile::query()->create(['name' => 'ACTRIS', 'program' => 'idx', 'attribution_template' => 'Listing courtesy of {ListOfficeName}', 'sold_allowed' => true,
        'sold_delay_days' => 0, 'freshness_minutes' => 60000]);
    MlsSource::query()->update(['rules_profile_id' => $rules->id]);
    Listing::query()->where('listing_key', 'A3')->update(['standard_status' => 'Closed', 'close_date' => '2026-05-20', 'close_price_cents' => 49000000]);
    $this->get($this->web.'/agents/jane-doe/sold')->assertOk()->assertSee('Sold May 2026')->assertSee('$490,000')->assertSee('203 Pine Rd')->assertDontSee('202 Pine Rd');

    // Taking a page off hides it and takes it out of her menu.
    $this->actingAs($this->jane)->post('/settings/my-website/pages', ['type' => 'sold', 'on' => false])->assertSessionHasNoErrors();
    $this->get($this->web.'/agents/jane-doe/sold')->assertNotFound();
    expect((string) $this->get($this->web.'/agents/jane-doe')->getContent())->not->toContain('href="/agents/jane-doe/sold"');
    expect($site->fresh())->not->toBeNull();
});

it('shows an agent\'s last 12 months and most recent sales on her page, only as her MLS allows (owner, Dec 2026)', function (): void {
    janeSite($this);
    // Nothing sold (or the MLS doesn't allow sold homes on websites): no numbers, never a zero.
    expect((string) $this->get($this->web.'/agents/jane-doe')->getContent())->not->toContain('in the last 12 months')->not->toContain('Recently sold');

    $rules = RulesProfile::query()->create(['name' => 'ACTRIS', 'program' => 'idx', 'attribution_template' => 'Listing courtesy of {ListOfficeName}', 'sold_allowed' => true,
        'sold_delay_days' => 0, 'freshness_minutes' => 60000]);
    MlsSource::query()->update(['rules_profile_id' => $rules->id]);
    Listing::query()->where('listing_key', 'A3')->update(['standard_status' => 'Closed', 'close_date' => '2026-05-20', 'close_price_cents' => 49000000, 'days_on_market' => 12]);
    // The buyer's side of someone else's listing counts too; a sale from over a year ago doesn't count in the numbers.
    Listing::query()->where('listing_key', 'A2')->update(['standard_status' => 'Closed', 'close_date' => '2026-02-03', 'close_price_cents' => 61000000, 'buyer_agent_mls_id' => 'AGT1', 'days_on_market' => 30]);
    Listing::query()->where('listing_key', 'A1')->update(['standard_status' => 'Closed', 'close_date' => '2025-03-01', 'close_price_cents' => 30000000]);
    expect(app(ListingSearch::class)->soldStats($this->tenant->id, ['AGT1']))
        ->toBe(['sold' => 2, 'listing_side' => 1, 'buyer_side' => 1, 'volume' => 1100000, 'median_days' => 21]);
    Cache::flush(); // the page keeps the numbers for an hour

    $page = (string) $this->get($this->web.'/agents/jane-doe')->assertOk()->getContent();
    expect($page)->toContain('<dd>2</dd>')->toContain('homes sold in the last 12 months')->toContain('$1.1M')->toContain('in sales, last 12 months')
        ->toContain('Recently sold by Jane')->toContain('$490,000')->toContain('$610,000')->toContain('May 2026')->toContain('Listing courtesy of');

    // A non-disclosure MLS (sold prices may not be shown): the sales still count, but no prices and no total.
    $rules->update(['suppressed_fields' => ['close_price']]);
    Cache::flush();
    $page = (string) $this->get($this->web.'/agents/jane-doe')->getContent();
    expect($page)->toContain('homes sold in the last 12 months')->not->toContain('$1.1M')->not->toContain('$490,000')->toContain('Recently sold by Jane');
});

it('keeps visitors inside the agent\'s website when they search homes, open a home or ask for a home value, and the enquiry is theirs (owner, Dec 2026)', function (): void {
    $site = janeSite($this);
    $home = Listing::query()->where('listing_key', 'A1')->firstOrFail();

    $search = (string) $this->get($this->web.'/agents/jane-doe/homes')->assertOk()->getContent();
    expect($search)->toContain('Jane Doe is part of')->toContain('href="/agents/jane-doe/homes/'.$home->ulid)
        ->toContain('<link rel="canonical" href="'.$this->web.'/homes'); // search engines: the brokerage's page is the original
    // A home's address without its words: on to the full address, still inside her website.
    $this->get($this->web.'/agents/jane-doe/homes/'.$home->ulid)->assertRedirectContains('/agents/jane-doe/homes/'.$home->ulid.'/');
    $page = $this->get($this->web.'/agents/jane-doe/homes/'.$home->ulid.'/201-pine-rd-austin-tx-78704')->assertOk();
    expect((string) $page->getContent())->toContain('Jane Doe is part of')->toContain('name="agent" value="'.$site->ulid.'"');

    $value = (string) $this->get($this->web.'/agents/jane-doe/home-value')->assertOk()->getContent();
    expect($value)->toContain('name="agent" value="'.$site->ulid.'"');
    $this->post($this->web.'/_valuation', ['address' => '1 Elm St', 'zip' => '78704', 'name' => 'Val Seller', 'email' => 'val@x.test', 'agent' => $site->ulid,
        't' => Crypt::encryptString((string) (time() - 30))])->assertRedirectContains('/agents/jane-doe/home-value?');
    expect(Lead::query()->latest('id')->firstOrFail()->assigned_user_id)->toBe($this->jane->id);

    // Dec 2026: an agent who left the brokerage: their old links go to Our agents.
    app(ManageUserStatus::class)->deactivate($this->jane, $this->owner);
    $this->get($this->web.'/agents/jane-doe')->assertRedirect('/agents');
    $this->get($this->web.'/agents/jane-doe/about')->assertRedirect('/agents');
    $this->get($this->web.'/agents/jane-doe/homes?beds=3')->assertRedirect('/homes?beds=3');
    app(ManageUserStatus::class)->reactivate($this->jane, $this->owner);

    // An agent whose website isn't live: the brokerage's own page.
    $this->actingAs($this->jane)->post('/settings/my-website/publish', ['live' => false]);
    $this->get($this->web.'/agents/jane-doe/homes?beds=3')->assertRedirect('/homes?beds=3');
});

it('brings existing portals up to date: booking hours for people without any, and Our agents in saved menus (Dec 2026)', function (): void {
    $db = DB::connection(Connections::cell());
    $db->table('agent_availability')->where('tenant_id', $this->tenant->id)->delete();
    $db->table('agent_availability')->insert(['tenant_id' => $this->tenant->id, 'user_id' => $this->ann->id, 'enabled' => false, 'hours' => '{}', 'slot_minutes' => 60,
        'notice_hours' => 4, 'created_at' => now(), 'updated_at' => now()]);
    (require base_path('modules/Crm/database/migrations/2027_08_01_000002_booking_on_for_existing_people.php'))->up();
    expect($db->table('agent_availability')->where('user_id', $this->jane->id)->value('slot_minutes'))->toBe(30)
        ->and($db->table('agent_availability')->where('user_id', $this->ann->id)->value('slot_minutes'))->toBe(60) // her own hours: left alone
        ->and($db->table('user_notices')->where('user_id', $this->jane->id)->where('type', 'booking_started')->exists())->toBeTrue();

    $this->brokerage->forceFill(['menus' => ['main' => [['url' => '/', 'label' => 'Home'], ['url' => '/homes', 'label' => 'Homes'], ['url' => '/about', 'label' => 'About us']]]])->save();
    (require base_path('modules/Sites/database/migrations/2027_08_01_000003_our_agents_in_saved_menus.php'))->up();
    (require base_path('modules/Sites/database/migrations/2027_08_01_000003_our_agents_in_saved_menus.php'))->up();
    expect(array_column($this->brokerage->fresh()->menus['main'], 'url'))->toBe(['/', '/homes', '/agents', '/about']);
});

it('shows the agents of a license as soon as the brokerage adds it (Dec 2026)', function (): void {
    ServiceVerifier::load('TX', "License Type,License Number,Full Name,License Status,License Expiration Date,Related License Number\n"
        ."BLLC,9001234,Acme Realty LLC,Active,2028-01-31,0654321\nSALE,0700001,\"AGENT, ANN MARIE\",Active,2028-01-31,9001234\n");
    // No license on file while payments are in test mode: a test portal, so the sample agents (owner, Dec 2026)…
    expect(collect(app(FirmAgents::class)->all())->every(fn (array $a): bool => ($a['sample'] ?? false) === true))->toBeTrue();
    // …never once payments are live.
    DB::connection(Connections::control())->table('billing_settings')->update(['mode' => 'live']);
    expect(app(FirmAgents::class)->all())->toBe([]);
    DB::connection(Connections::control())->table('billing_settings')->update(['mode' => 'test']);
    app(BrokerageLicences::class)->save('TX', '9001234', 'Acme Realty LLC', 'active', '2028-01-31');
    expect(collect(app(FirmAgents::class)->all())->pluck('slug')->all())->toBe(['ann-marie-agent']);
});

it('lets an agent write blog posts that go live on their website once the broker approves them (owner, Dec 2026)', function (): void {
    $site = janeSite($this);
    $post = ['title' => 'What Does It Cost to Sell a Home in Austin?', 'excerpt' => 'Fees, taxes and repairs, in plain words.',
        'body' => "## The short answer\n\nMost sellers spend 6 to 9 percent of the price.\n\n## The details\n\nCommission, title and repairs."];

    // A draft stays private; "Send to my broker" puts it in the broker's queue (approval is on by default).
    $this->actingAs($this->jane)->post('/my-blog', $post)->assertRedirect();
    $row = SitePost::query()->where('site_id', $site->id)->sole();
    expect($row->status)->toBe('draft');
    $this->actingAs($this->jane)->put("/my-blog/{$row->ulid}", $post + ['send' => true])->assertSessionHasNoErrors();
    expect($row->fresh()->status)->toBe('review');
    expect(DB::connection(Connections::cell())->table('user_notices')->where('user_id', $this->owner->id)->where('type', 'agent_post_review')->exists())->toBeTrue();
    $this->get($this->web.'/agents/jane-doe/blog/what-does-it-cost-to-sell-a-home-in-austin')->assertNotFound();
    $this->actingAs($this->owner)->get('/settings/website/blog')->assertInertia(fn (Assert $p) => $p->where('agent_posts.0.state', 'review')->where('agent_posts.0.agent', 'Jane Doe')
        ->where('agent_posts.0.html', fn ($h) => str_contains((string) $h, 'Most sellers spend')));

    // Sent back with a note: the agent sees it; then approved: live on her website, and Blog joins her menu.
    $this->actingAs($this->owner)->post("/settings/website/blog/agent-posts/{$row->ulid}/decide", ['approve' => false])->assertSessionHasErrors('note');
    $this->actingAs($this->owner)->post("/settings/website/blog/agent-posts/{$row->ulid}/decide", ['approve' => false, 'note' => 'Add our office phone.'])->assertSessionHasNoErrors();
    $this->actingAs($this->jane)->get('/my-blog')->assertInertia(fn (Assert $p) => $p->component('my-blog/index')->where('posts.0.state', 'returned')->where('posts.0.note', 'Add our office phone.'));
    $this->actingAs($this->jane)->put("/my-blog/{$row->ulid}", $post + ['send' => true]);
    $this->actingAs($this->owner)->post("/settings/website/blog/agent-posts/{$row->ulid}/decide", ['approve' => true])->assertSessionHasNoErrors();
    expect($row->fresh()->isLive())->toBeTrue();

    $list = (string) $this->get($this->web.'/agents/jane-doe/blog')->assertOk()->getContent();
    expect($list)->toContain('Jane Doe is part of')->toContain('href="/agents/jane-doe/blog/what-does-it-cost-to-sell-a-home-in-austin"')
        ->toContain('href="/agents/jane-doe/blog" >Blog'); // in her menu now
    $page = (string) $this->get($this->web.'/agents/jane-doe/blog/what-does-it-cost-to-sell-a-home-in-austin')->assertOk()->getContent();
    expect($page)->toContain('Most sellers spend')->toContain('<link rel="canonical" href="'.$this->web.'/agents/jane-doe/blog/what-does-it-cost-to-sell-a-home-in-austin"')
        ->toContain('"author":{"@type":"Person","name":"Jane Doe"}')->toContain('name="agent" value="'.$site->ulid.'"');
    $this->get($this->web.'/blog/what-does-it-cost-to-sell-a-home-in-austin')->assertNotFound(); // not on the brokerage's blog

    // Fair Housing wording is stopped before it reaches the broker; another agent can't touch her post.
    $this->actingAs($this->jane)->put("/my-blog/{$row->ulid}", ['title' => 'Great for young families', 'body' => 'Perfect for young families only.', 'send' => true])
        ->assertSessionHasErrors('body');
    $other = User::factory()->create(['first_name' => 'Ann', 'last_name' => 'Other']);
    app(AgentSites::class)->provision($other);
    $this->actingAs($other)->put("/my-blog/{$row->ulid}", $post)->assertNotFound();
    $this->actingAs($this->jane)->post("/settings/website/blog/agent-posts/{$row->ulid}/decide", ['approve' => true])->assertForbidden();

    // Without approval: published straight away.
    $this->actingAs($this->owner)->post('/settings/website/agents', ['enabled' => true, 'template' => false, 'colours' => false, 'sections' => true, 'domain' => false, 'post_approval' => false]);
    expect(AgentSites::rules()['post_approval'])->toBeFalse()->and(AgentSites::rules()['unjoined'])->toBeTrue(); // switches not sent keep their setting
    $this->actingAs($this->jane)->post('/my-blog', ['title' => 'Second Post', 'body' => 'Hello.', 'send' => true]);
    expect(SitePost::query()->where('slug', 'second-post')->sole()->isLive())->toBeTrue();
});

it('lets agents build blog posts from blocks with a preview in their own website (owner, Dec 2026)', function (): void {
    $site = janeSite($this);
    $in = ['title' => 'Moving to Austin', 'blocks' => [['id' => 'x1', 'type' => 'text', 'text' => 'Austin neighborhoods, in plain words.'], ['id' => 'x2', 'type' => 'tip', 'text' => 'Visit on a weekday.']]];
    $preview = (string) $this->actingAs($this->jane)->post('/my-blog/preview', $in)->assertOk()->getContent();
    expect($preview)->toContain('Austin neighborhoods, in plain words.')->toContain('class="post-tip"')->toContain('Jane Doe');
    $this->actingAs($this->jane)->postJson('/my-blog/blocks', ['body' => "## Hi\n\nThere."])->assertOk()->assertJsonPath('blocks.0.text', 'Hi');

    $this->actingAs($this->jane)->post('/my-blog', $in)->assertRedirect();
    $row = SitePost::query()->where('site_id', $site->id)->sole();
    expect($row->body)->toContain('> **Tip:** Visit on a weekday.')->and($row->blocks[1]['type'])->toBe('tip');

    // Fair Housing wording inside a block is stopped too.
    $this->actingAs($this->jane)->put("/my-blog/{$row->ulid}", ['title' => 'Moving to Austin', 'blocks' => [['id' => 'x1', 'type' => 'tip', 'text' => 'Perfect for young families only.']], 'send' => true])
        ->assertSessionHasErrors('body');
    expect($row->fresh()->status)->toBe('draft');
});

it('moves agents\' existing pages to the profile opening, leaving pages they changed alone (AG7)', function (): void {
    $site = janeSite($this);
    $page = SitePage::query()->where('site_id', $site->id)->where('path', '/')->sole();
    $old = ['type' => 'hero', 'id' => 'hero', 'props' => ['headline' => 'Jane Doe', 'subhead' => 'Helping you buy and sell.', 'search' => true]];
    $page->forceFill(['sections' => [$old, ...array_slice($page->sections, 1)]])->save();
    (require base_path('modules/Sites/database/migrations/2027_07_02_000001_agent_profile_section.php'))->up();
    expect($page->fresh()->sections[0]['type'])->toBe('agent');

    $page->forceFill(['sections' => [array_replace_recursive($old, ['props' => ['headline' => 'Your Austin home, made simple']]), ...array_slice($page->sections, 1)]])->save();
    (require base_path('modules/Sites/database/migrations/2027_07_02_000001_agent_profile_section.php'))->up();
    expect($page->fresh()->sections[0]['props']['headline'])->toBe('Your Austin home, made simple'); // changed by Jane: kept
});

it('suggests the agent whose page the visitor browsed when they click Join us, which they can change (FX4)', function (): void {
    janeSite($this);
    $code = app(SelfJoin::class)->codeFor($this->jane);
    $r = $this->get($this->web.'/r/jane-doe?to=/join-us');
    $cookie = collect($r->headers->getCookies())->first(fn ($c) => $c->getName() === 'ra_agent');

    $join = $this->withUnencryptedCookie('ra_agent', $cookie->getValue())->get($this->web.'/join')->assertRedirect();
    expect($join->headers->get('Location'))->toEndWith('/join/'.$code.'?via=page');
    $this->unencryptedCookies = [];
    expect($this->get($this->web.'/join')->headers->get('Location'))->toEndWith('/join'); // no agent page: the company
});

it('gives every agent the state lists under the brokerage a page, with enquiries to the broker, until they join (B3)', function (): void {
    ServiceVerifier::load('TX', "License Type,License Number,Full Name,License Status,License Expiration Date,Related License Number\n"
        ."BLLC,9001234,Acme Realty LLC,Active,2028-01-31,0654321\nSALE,0700001,\"AGENT, ANN MARIE\",Active,2028-01-31,9001234\n"
        ."SALE,0712345,\"DOE, JANE\",Active,2028-01-31,9001234\nSALE,0700009,\"ELSE, ED\",Active,2028-01-31,0111111\n");
    app(BrokerageLicences::class)->save('TX', '9001234', 'Acme Realty LLC', 'active', '2028-01-31');

    // Jane has joined (her license is on her roster): only Ann is listed as not joined; Ed works elsewhere.
    expect(collect(app(FirmAgents::class)->all())->pluck('slug')->all())->toBe(['ann-marie-agent']);
    $this->get($this->web.'/agents')->assertOk()->assertSee('Ann Marie Agent')->assertSee('TX license 0700001')->assertDontSee('Ed Else');
    $this->get($this->web.'/agents/ann-marie-agent')->assertOk()->assertSee('Ann Marie Agent')->assertSee('Real estate agent with')
        ->assertSee('TX real estate license 0700001')->assertSee('Work with Ann')->assertSee('Make this page yours')->assertDontSee('this is your page')
        ->assertSee('Call the office')->assertSee('href="tel:5125550100"', false);

    $this->post($this->web.'/_lead', ['name' => 'Pat Buyer', 'email' => 'pat-b3@x.test', 'message' => 'Hi Ann', 'return' => '/agents/ann-marie-agent', 't' => Crypt::encryptString((string) (time() - 30))])
        ->assertRedirect();
    $lead = Lead::query()->latest('id')->firstOrFail();
    expect((string) $lead->getAttribute('message'))->toStartWith('Asked about Ann Marie Agent (agent page; Ann is not on RightAlly yet')
        ->and($lead->landing_url)->toBe('/agents/ann-marie-agent');

    // The claim link shows Ann what she is missing.
    $this->get($this->web.'/agents/ann-marie-agent?claim=1')->assertSee('Ann, buyers and sellers are asking for you')->assertSee('<strong>1</strong> enquiry', false)->assertSee('on RightAlly</a>', false);

    // The broker can switch these pages off.
    app(AgentSites::class)->saveRules(['unjoined' => false] + AgentSites::DEFAULT_RULES, $this->owner);
    app(FirmAgents::class)->forget();
    $this->get($this->web.'/agents/ann-marie-agent')->assertNotFound();
});

it('gives an agent without a seat a grace period, then shows what they are missing and sends enquiries to the broker (B3, grace period)', function (): void {
    config(['billing.no_seat_from' => '2026-05-01', 'billing.no_seat_grace_days' => 14]);
    $site = janeSite($this);
    $tenant = app(TenantContext::class)->current();
    $tenant->forceFill(['billing_model' => 'agent_pays'])->save();
    app(TenantContext::class)->set($tenant->fresh());
    DB::table('roster_credentials')->insert(['ulid' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $this->jane->id, 'kind' => 'licence', 'state_code' => 'TX',
        'number' => '0712345', 'status' => 'current', 'created_at' => now(), 'updated_at' => now()]);
    $form = fn (string $email): array => ['name' => 'Pat Buyer', 'email' => $email, 'message' => 'Hi Jane', 'agent' => $site->ulid, 'return' => '/agents/jane-doe', 't' => Crypt::encryptString((string) (time() - 30))];

    // Jane joined on 1 June: until 15 June her page is hers and so are its enquiries.
    $this->post($this->web.'/_lead', $form('pat-grace@x.test'))->assertRedirect();
    expect(Lead::query()->latest('id')->firstOrFail()->assigned_user_id)->toBe($this->jane->id);
    expect(app(SeatGrace::class)->ends($this->jane)?->toDateString())->toBe('2026-06-15');
    // She is told, once, that her enquiries will go to the broker unless she chooses a plan.
    $this->artisan('billing:seat-grace')->assertSuccessful();
    $this->artisan('billing:seat-grace')->assertSuccessful();
    expect(DB::table('user_notices')->where('user_id', $this->jane->id)->where('type', 'seat_grace')->count())->toBe(1);

    // After the grace period: the page shows what she is missing; enquiries go to the broker, saying whose page it was.
    $this->travelTo(CarbonImmutable::parse('2026-06-16 15:00', 'UTC'));
    $this->get($this->web.'/agents/jane-doe')->assertOk()->assertSee('Real estate agent with')->assertSee('TX real estate license 0712345')->assertDontSee('buyers and sellers are asking for you');
    $this->get($this->web.'/agents/jane-doe?claim=1')->assertSee('Jane, buyers and sellers are asking for you')->assertSee('Choose my plan')->assertSee(Host::platformHostFor('acme').'/plans');
    $this->post($this->web.'/_lead', $form('pat-seat@x.test'))->assertRedirect();
    $lead = Lead::query()->latest('id')->firstOrFail();
    expect($lead->assigned_user_id)->not->toBe($this->jane->id)
        ->and((string) $lead->getAttribute('message'))->toStartWith("Asked on Jane Doe's page (Jane has no RightAlly seat yet, so this comes to you).")
        ->and($lead->landing_url)->toBe('/agents/jane-doe');
});

it('shows ten sample agents for a test license, in an "Our agents" page with search, area and sort, linked from the menu (owner, Dec 2026)', function (): void {
    app(BrokerageLicences::class)->save('TX', 'test', 'Acme Realty LLC', 'test', null);

    $agents = app(FirmAgents::class)->all();
    expect($agents)->toHaveCount(10)->and($agents[0])->toMatchArray(['name' => 'Avery Brooks', 'number' => 'SAMPLE-1', 'sample' => true]);
    // The menu gets "Our agents"; the page lists the joined agent first, then the samples, marked as samples.
    $page = $this->get($this->web.'/agents')->assertOk()->assertSee('href="/agents"', false)->assertSee('Our agents')
        ->assertSee('Avery Brooks')->assertSee('Example profile')->assertSee('View profile');
    $page->assertSeeInOrder(['Avery Brooks', 'Omar Haddad']);
    $this->get($this->web.'/agents?q=priya')->assertSee('Priya Raman')->assertDontSee('Avery Brooks');
    $this->get($this->web.'/agents?sort=za')->assertSeeInOrder(['Omar Haddad', 'Avery Brooks']);
    $this->get($this->web.'/agents?q=nobody-by-this-name')->assertSee('Clear filters');
    $this->get($this->web.'/agents/priya-raman')->assertOk()->assertSee('Example profile, shown while')->assertDontSee('is a licensed real estate agent')
        ->assertSee('<main id="main" class="agent-page">', false); // closer sections on agent pages (owner, Dec 2026)
    $this->get($this->web.'/')->assertDontSee('class="agent-page"', false); // the brokerage's own pages keep their spacing

    // QA 18 Dec (Lakshmi B069): once a real agent's page is live, visitors see only real agents.
    janeSite($this);
    expect(app(FirmAgents::class)->all())->toBe([]);
    $this->get($this->web.'/agents')->assertOk()->assertSee('Jane Doe')->assertDontSee('Avery Brooks');
});

it('shows an agent without a seat their homes for sale in a sliding row, found by MLS id (B3)', function (): void {
    config(['billing.no_seat_from' => '2026-05-01', 'billing.no_seat_grace_days' => 14]);
    janeSite($this);
    $tenant = app(TenantContext::class)->current();
    $tenant->forceFill(['billing_model' => 'agent_pays'])->save();
    app(TenantContext::class)->set($tenant->fresh());
    $this->travelTo(CarbonImmutable::parse('2026-06-16 15:00', 'UTC'));

    $this->get($this->web.'/agents/jane-doe')->assertOk()->assertSee("Jane's homes for sale", false)->assertSee('cards-row', false)
        ->assertSee('201 Pine Rd')->assertSee('203 Pine Rd')->assertDontSee('202 Pine Rd');
});

it('gives a house contact who writes to an agent to that agent, starts the conversation and thanks them (QA: Lakshmi B038, B039, B043)', function (): void {
    Mail::fake();
    $site = janeSite($this);
    // Sam asked the brokerage earlier, so the owner holds him as a house contact.
    $sam = app(ManageContacts::class)->create(['first_name' => 'Sam', 'last_name' => 'Seller', 'email' => 'sam-b39@x.test', 'origin' => 'company', 'owner_user_id' => $this->owner->id], $this->owner);
    expect($sam->owner_user_id)->toBe($this->owner->id);

    $this->post($this->web.'/_lead', ['name' => 'Sam Seller', 'email' => 'sam-b39@x.test', 'message' => 'Hi Jane, I want to sell', 'agent' => $site->ulid,
        'return' => '/agents/jane-doe', 't' => Crypt::encryptString((string) (time() - 30))])->assertRedirect();
    $lead = Lead::query()->latest('id')->firstOrFail();
    expect($lead->assigned_user_id)->toBe($this->jane->id)->and($sam->fresh()->owner_user_id)->toBe($this->jane->id);

    // The message starts Sam's conversation, and he gets a "we got your message" email that replies come back to.
    $conversation = Conversation::query()->where('contact_id', $sam->id)->sole();
    expect(Message::query()->where('conversation_id', $conversation->id)->where('channel', 'web')->value('body'))->toContain('Hi Jane, I want to sell')
        ->and($conversation->assigned_user_id)->toBe($this->jane->id);
    Mail::assertSent(MessageMail::class, fn ($m): bool => $m->hasTo('sam-b39@x.test') && str_contains($m->text, 'Jane will be in touch soon'));

    // Another agent's client stays with that agent.
    $sam->forceFill(['owner_user_id' => $this->ann->id])->save();
    $this->post($this->web.'/_lead', ['name' => 'Sam Seller', 'email' => 'sam-b39@x.test', 'message' => 'Hi again', 'agent' => $site->ulid,
        'return' => '/agents/jane-doe', 't' => Crypt::encryptString((string) (time() - 30))])->assertRedirect();
    expect($sam->fresh()->owner_user_id)->toBe($this->ann->id);
});

it('tells the agent when a contact is given to them, and their open lead follows (QA: Lakshmi B041, B042)', function (): void {
    $this->post($this->web.'/_lead', ['name' => 'Bella Buyer', 'email' => 'bella-b41@x.test', 'message' => 'Hello', 'return' => '/', 't' => Crypt::encryptString((string) (time() - 30))]);
    $lead = Lead::query()->latest('id')->firstOrFail();
    $bella = $lead->contact;
    app(ManageContacts::class)->assignOwner($bella, $this->jane, $this->owner);
    expect($lead->fresh()->assigned_user_id)->toBe($this->jane->id);
    Notification::assertSentTo($this->jane, LeadAlert::class, fn ($n): bool => $n->subject === 'Bella Buyer is now yours');
});

it('lets a past client refer a friend from the agent\'s page: the friend is her lead, the referral is recorded, no texts without consent (owner, Dec 2026)', function (): void {
    $site = janeSite($this);
    $page = (string) $this->get($this->web.'/agents/jane-doe')->assertOk()->getContent();
    expect($page)->toContain('href="/agents/jane-doe/refer-a-friend"')->toContain('Refer a friend to Jane');
    $form = (string) $this->get($this->web.'/agents/jane-doe/refer-a-friend')->assertOk()->getContent();
    expect($form)->toContain('Refer a friend to Jane')->toContain('name="agent" value="'.$site->ulid.'"')->toContain('action="/_refer"');

    $t = Crypt::encryptString((string) (time() - 30));
    $base = ['agent' => $site->ulid, 't' => $t, 'friend_name' => 'Fran Friend', 'friend_phone' => '(512) 555-0188', 'note' => 'Moving in spring',
        'you_name' => 'Pat Past', 'you_email' => 'pat@x.test'];
    // The friend must have agreed to be contacted.
    $this->post($this->web.'/_refer', $base)->assertRedirectContains('error=');
    expect(Lead::query()->count())->toBe(0);

    $this->post($this->web.'/_refer', $base + ['friend_ok' => '1'])->assertRedirect($this->web.'/agents/jane-doe/refer-a-friend?sent=1#refer');
    $lead = Lead::query()->latest('id')->firstOrFail();
    expect($lead->assigned_user_id)->toBe($this->jane->id)->and($lead->message)->toContain('Referred by Pat Past');
    $friend = Contact::query()->findOrFail($lead->contact_id);
    expect($friend->first_name)->toBe('Fran');
    expect(collect($friend->phones)->every(fn (array $p): bool => ($p['can_text'] ?? false) === false || ! app(Consent::class)->canText($friend)))->toBeTrue();
    $referral = Referral::query()->sole();
    expect($referral->referred_contact_id)->toBe($friend->id);
    $pat = Contact::query()->findOrFail($referral->referrer_contact_id);
    expect($pat->first_name)->toBe('Pat')->and($pat->owner_user_id)->toBe($this->jane->id);
    expect(Task::query()->where('contact_id', $pat->id)->where('title', 'like', 'Thank Pat%')->exists())->toBeTrue();

    // An agent whose website isn't live: the brokerage's own agents page, nothing to refer through.
    $this->actingAs($this->jane)->post('/settings/my-website/publish', ['live' => false]);
    $this->get($this->web.'/agents/jane-doe/refer-a-friend')->assertRedirect('/agents/jane-doe');
});

it('gives each live agent a digital business card: call, text, email, save the contact, a QR code, and their details to her as a lead (owner, Dec 2026)', function (): void {
    $site = janeSite($this);
    expect((string) $this->get($this->web.'/agents/jane-doe')->assertOk()->getContent())->toContain('href="/agents/jane-doe/card.vcf"');

    $card = (string) $this->get($this->web.'/agents/jane-doe/card')->assertOk()->getContent();
    expect($card)->toContain('<h1>Jane Doe</h1>')->toContain('South Austin specialist')->toContain('Real estate agent with '.e($this->tenant->name))
        ->toContain('TX license 0712345')->toContain('href="tel:5125550177"')->toContain('href="sms:5125550177"')->toContain('href="mailto:jane@acme.test"')
        ->toContain('href="/agents/jane-doe/card.vcf"')->toContain('<svg')->toContain('noindex')
        ->toContain('name="agent" value="'.$site->ulid.'"')->toContain('name="return" value="/agents/jane-doe/card"');

    $file = $this->get($this->web.'/agents/jane-doe/card.vcf')->assertOk();
    expect((string) $file->headers->get('Content-Type'))->toContain('text/vcard')
        ->and((string) $file->headers->get('Content-Disposition'))->toContain('filename="Jane-Doe.vcf"');
    $vcf = (string) $file->getContent();
    expect($vcf)->toStartWith("BEGIN:VCARD\r\nVERSION:3.0\r\n")->toContain("N:Doe;Jane;;;\r\n")->toContain('FN:Jane Doe')
        ->toContain('TEL;TYPE=CELL,VOICE:5125550177')->toContain('EMAIL;TYPE=INTERNET,WORK:jane@acme.test')->toContain('TX license 0712345')->toEndWith("END:VCARD\r\n");
    foreach (explode("\r\n", rtrim($vcf)) as $line) {
        expect(strlen($line))->toBeLessThanOrEqual(75);
    }

    // Someone leaves their details on the card: her lead, marked as from her business card.
    $this->post($this->web.'/_lead', ['name' => 'Cara Card', 'phone' => '(512) 555-0190', 'intent' => 'sell', 'agent' => $site->ulid,
        'return' => '/agents/jane-doe/card', 't' => Crypt::encryptString((string) (time() - 30))])->assertRedirect($this->web.'/agents/jane-doe/card?sent=1#contact');
    $lead = Lead::query()->latest('id')->firstOrFail();
    expect($lead->assigned_user_id)->toBe($this->jane->id)->and(LeadSource::query()->find($lead->source_id)?->name)->toBe('Business card');
    expect((string) $this->get($this->web.'/agents/jane-doe/card?sent=1')->getContent())->toContain('Jane has your details');

    // Not live: no card, the brokerage's page for her instead.
    $this->actingAs($this->jane)->post('/settings/my-website/publish', ['live' => false]);
    $this->get($this->web.'/agents/jane-doe/card')->assertRedirect('/agents/jane-doe');
    $this->get($this->web.'/agents/jane-doe/card.vcf')->assertRedirect('/agents/jane-doe');
});

it('reads well in any brokerage color: dark writing on light colors, white on dark ones', function (): void {
    expect(BusinessCardController::onBrand('#c9a45c'))->toBe('#16181d')
        ->and(BusinessCardController::onBrand('#1d4ed8'))->toBe('#ffffff')
        ->and(BusinessCardController::onBrand('nonsense'))->toBe('#ffffff');
});

it('lets an agent add an intro video and what she helps with: on her page, and people can find her by it in Our agents (owner, Dec 2026)', function (): void {
    janeSite($this);
    $this->actingAs($this->jane)->get('/settings/my-website')->assertInertia(fn ($p) => $p->where('specialties.2.key', 'first_time')->where('specialties.2.label', 'First-time buyers')->etc());
    // Only YouTube or Vimeo, and at most 6.
    $this->actingAs($this->jane)->patch('/settings/my-website', ['video' => 'https://example.com/me.mp4'])->assertSessionHasErrors('video');
    $this->actingAs($this->jane)->patch('/settings/my-website', ['specialties' => array_slice(array_keys(AgentSites::SPECIALTIES), 0, 7)])->assertSessionHasErrors('specialties');

    $this->actingAs($this->jane)->patch('/settings/my-website', ['name' => 'Jane Doe', 'phone' => '(512) 555-0177', 'email' => 'jane@acme.test', 'areas' => '78704',
        'video' => 'https://youtu.be/dQw4w9WgXcQ', 'specialties' => ['luxury', 'first_time', 'nonsense-is-ignored-by-rules-so-left-out']])->assertSessionHasErrors('specialties.2');
    $this->actingAs($this->jane)->patch('/settings/my-website', ['name' => 'Jane Doe', 'phone' => '(512) 555-0177', 'email' => 'jane@acme.test', 'areas' => '78704',
        'video' => 'https://youtu.be/dQw4w9WgXcQ', 'specialties' => ['luxury', 'first_time']])->assertSessionHasNoErrors();
    $site = Site::query()->where('kind', 'agent')->sole();
    expect($site->info['video'])->toBe('https://www.youtube.com/watch?v=dQw4w9WgXcQ')->and($site->info['specialties'])->toBe(['first_time', 'luxury']);

    $page = (string) $this->get($this->web.'/agents/jane-doe')->assertOk()->getContent();
    expect($page)->toContain('Jane helps with')->toContain('<li>First-time buyers</li><li>Luxury homes</li>')
        ->toContain('Meet Jane')->toContain('youtube-nocookie.com/embed/dQw4w9WgXcQ')->not->toContain('<iframe');

    $dir = (string) $this->get($this->web.'/agents')->assertOk()->getContent();
    expect($dir)->toContain('<option value="Luxury homes"')->toContain('Helps with First-time buyers, Luxury homes')->not->toContain('<option value="Investors"');
    expect((string) $this->get($this->web.'/agents?help=Luxury+homes')->getContent())->toContain('href="/agents/jane-doe"');
    expect((string) $this->get($this->web.'/agents?q=luxury')->getContent())->toContain('href="/agents/jane-doe"');

    // Saving the form without them (an older screen) keeps them; clearing the link takes the video off.
    $this->actingAs($this->jane)->patch('/settings/my-website', ['name' => 'Jane Doe', 'video' => ''])->assertSessionHasNoErrors();
    expect($site->refresh()->info['specialties'])->toBe(['first_time', 'luxury'])->and($site->info['video'])->toBeNull();
    expect((string) $this->get($this->web.'/agents/jane-doe')->getContent())->not->toContain('Meet Jane');
});

it('invites a contact to the agent\'s home search with one link that signs them in, so what they look at shows on their timeline (owner, Dec 2026)', function (): void {
    Mail::fake();
    janeSite($this);
    $pat = app(ManageContacts::class)->create(['first_name' => 'Pat', 'last_name' => 'Buyer', 'email' => 'pat@x.test'], $this->jane);
    $theirs = app(ManageContacts::class)->create(['first_name' => 'Ann', 'last_name' => 'Owned', 'email' => 'ao@x.test'], $this->ann);

    expect($this->actingAs($this->jane)->postJson('/contacts/'.$theirs->ulid.'/search-invite', ['send' => false])->status())->toBeIn([404, 422]); // not hers
    $link = (string) $this->actingAs($this->jane)->postJson('/contacts/'.$pat->ulid.'/search-invite', ['send' => true, 'note' => 'Here are homes in 78704.'])->assertOk()->json('link');
    expect($link)->toContain('/_invite/')->not->toContain('+')->not->toContain('/', 20 + (int) strpos($link, '/_invite/'));
    Mail::assertSent(SearchInviteMail::class, fn ($m): bool => $m->hasTo('pat@x.test') && $m->agent === 'Jane Doe' && $m->note === 'Here are homes in 78704.');
    expect(Activity::query()->where('contact_id', $pat->id)->where('body', 'like', 'Invited to search homes%')->exists())->toBeTrue();

    $token = substr($link, (int) strpos($link, '/_invite/') + 9);
    $this->get($this->web.'/_invite/'.$token)->assertOk()->assertSee('Opening your home search')->assertHeader('X-Robots-Tag', 'noindex');
    $this->postJson($this->web.'/_auth/invite', ['token' => 'nonsense-token', 'vid' => 'vid_invite_00000000'])->assertStatus(422);
    $r = $this->postJson($this->web.'/_auth/invite', ['token' => $token, 'vid' => 'vid_invite_00000000'])->assertOk();
    expect($r->json('to'))->toBe('/agents/jane-doe/homes')->and($r->json('token'))->toBeString()->and($r->json('email'))->toBe('pat@x.test');
    $visitor = SiteVisitor::query()->where('vid', 'vid_invite_00000000')->sole();
    expect($visitor->contact_id)->toBe($pat->id)->and($visitor->verified_at)->not->toBeNull();

    // With a saved search, it opens on that search; after 14 days the link no longer works.
    app(SavedSearches::class)->create($pat, ['q' => '78704', 'beds' => 3], '78704, 3 beds', 'daily', $this->jane);
    expect($this->postJson($this->web.'/_auth/invite', ['token' => $token, 'vid' => 'vid_invite_11111111'])->json('to'))->toBe('/agents/jane-doe/homes?q=78704&beds=3');
    $this->travel(15)->days();
    $this->postJson($this->web.'/_auth/invite', ['token' => $token, 'vid' => 'vid_invite_22222222'])->assertStatus(422);
});

it('lets an agent who hasn\'t joined claim their page with their license number and an emailed code, then join with the form filled in (Dec 2026)', function (): void {
    Mail::fake();
    ServiceVerifier::load('TX', "License Type,License Number,Full Name,License Status,License Expiration Date,Related License Number\n"
        ."BLLC,9001234,Acme Realty LLC,Active,2028-01-31,0654321\nSALE,0700001,\"AGENT, ANN MARIE\",Active,2028-01-31,9001234\n");
    app(BrokerageLicences::class)->save('TX', '9001234', 'Acme Realty LLC', 'active', '2028-01-31');

    $this->get($this->web.'/agents/ann-marie-agent')->assertOk()->assertSee('Are you Ann? Claim this page')->assertSee('href="/agents/ann-marie-agent/claim"', false);
    $this->get($this->web.'/agents/ann-marie-agent/claim')->assertOk()->assertSee('Are you Ann Marie Agent?')->assertSee('Email me a code');

    // The wrong license number: no code.
    $this->post($this->web.'/_claim/start', ['slug' => 'ann-marie-agent', 'licence' => '0799999', 'email' => 'ann@x.test'])->assertRedirectContains('error=');
    Mail::assertNothingSent();
    // The right one (leading zeros don't matter): a code to her email.
    $to = $this->post($this->web.'/_claim/start', ['slug' => 'ann-marie-agent', 'licence' => '700001', 'email' => 'Ann@X.test'])->headers->get('Location');
    expect($to)->toContain('/agents/ann-marie-agent/claim?e=');
    $code = null;
    Mail::assertSent(SignInCodeMail::class, function ($m) use (&$code): bool {
        $code = $m->code;

        return $m->hasTo('ann@x.test');
    });
    $this->get($to)->assertOk()->assertSee('We emailed a 6-digit code to')->assertSee('ann@x.test');
    parse_str((string) parse_url((string) $to, PHP_URL_QUERY), $q);
    $this->post($this->web.'/_claim/verify', ['slug' => 'ann-marie-agent', 'e' => $q['e'], 'code' => '000000'])->assertRedirectContains('error=');
    $done = (string) $this->post($this->web.'/_claim/verify', ['slug' => 'ann-marie-agent', 'e' => $q['e'], 'code' => $code])->headers->get('Location');
    expect($done)->toContain('/agents/ann-marie-agent?claim=1&v=');
    $panel = (string) $this->get($done)->assertOk()->getContent();
    expect($panel)->toContain('Ann, buyers and sellers are asking for you')->toContain(Host::platformHostFor('acme').'/join?claim=');

    // The join form arrives filled in.
    parse_str((string) parse_url($done, PHP_URL_QUERY), $v);
    $this->get('/join?claim='.urlencode($v['v']))->assertOk()
        ->assertInertia(fn (AssertableInertia $p) => $p->where('prefill.first_name', 'Ann')->where('prefill.last_name', 'Marie Agent')
            ->where('prefill.email', 'ann@x.test')->where('prefill.licence_number', '0700001'));
    // A forged proof fills in nothing.
    $this->get('/join?claim=nope')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('prefill', null));
});

it('shows an agent without a plan how many enquiries went to the broker, in the back office and once a week (Dec 2026)', function (): void {
    config(['billing.no_seat_from' => '2026-05-01', 'billing.no_seat_grace_days' => 14]);
    $site = janeSite($this);
    $tenant = app(TenantContext::class)->current();
    $tenant->forceFill(['billing_model' => 'agent_pays'])->save();
    app(TenantContext::class)->set($tenant->fresh());
    $this->actingAs($this->jane)->get('/dashboard')->assertInertia(fn (AssertableInertia $p) => $p->where('missedEnquiries', null)); // grace period

    $this->travelTo(CarbonImmutable::parse('2026-06-16 15:00', 'UTC'));
    $this->get($this->web.'/agents/jane-doe/claim')->assertOk()->assertSee('Sign in and choose my plan');
    $this->post($this->web.'/_lead', ['name' => 'Pat Buyer', 'email' => 'pat-missed@x.test', 'agent' => $site->ulid, 'return' => '/agents/jane-doe',
        't' => Crypt::encryptString((string) (time() - 30))])->assertRedirect();
    $this->actingAs($this->jane)->get('/dashboard')->assertInertia(fn (AssertableInertia $p) => $p->where('missedEnquiries.asked', 1));
    $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn (AssertableInertia $p) => $p->where('missedEnquiries', null));

    $this->artisan('sites:missed-enquiries')->assertSuccessful();
    $this->artisan('sites:missed-enquiries')->assertSuccessful();
    expect(DB::table('user_notices')->where('user_id', $this->jane->id)->where('type', 'missed_enquiries')->count())->toBe(1);
});

it('shows the agent how their page did this week, with ways to share it (owner, Dec 2026)', function (): void {
    $site = janeSite($this);
    $this->actingAs($this->jane)->get('/agent')->assertInertia(fn ($p) => $p->where('pageScore.views', 0)->where('pageScore.enquiries', 0)
        ->where('pageScore.url', fn (string $u) => str_ends_with($u, '/agents/jane-doe'))->where('pageScore.card', fn (string $u) => str_ends_with($u, '/agents/jane-doe/card'))->where('pageScore.share', fn (string $u) => str_ends_with($u, '/r/jane-doe')));

    foreach (['v-one', 'v-two'] as $vid) {
        $visitor = SiteVisitor::query()->create(['site_id' => $this->brokerage->id, 'vid' => str_pad($vid, 32, 'x'), 'visits' => 1]);
        SiteEvent::query()->create(['tenant_id' => $this->tenant->id, 'visitor_id' => $visitor->id, 'type' => 'page', 'path' => '/agents/jane-doe', 'created_at' => now()]);
        SiteEvent::query()->create(['tenant_id' => $this->tenant->id, 'visitor_id' => $visitor->id, 'type' => 'page', 'path' => '/agents/jane-doe/homes', 'created_at' => now()]);
    }
    $this->post($this->web.'/_lead', ['name' => 'Pat Buyer', 'email' => 'pat-score@x.test', 'agent' => $site->ulid, 'return' => '/agents/jane-doe',
        't' => Crypt::encryptString((string) (time() - 30))])->assertRedirect();
    Cache::flush();
    $this->actingAs($this->jane)->get('/agent')->assertInertia(fn ($p) => $p->where('pageScore.views', 2)->where('pageScore.enquiries', 1));
    $this->actingAs($this->ann)->get('/agent')->assertInertia(fn ($p) => $p->where('pageScore', null)); // no page of her own
});

it('saves the boxes that are right and refuses only the wrong ones, in plain words, and keeps sample text off a live page (QA 18 Dec W045–W054)', function (): void {
    $site = janeSite($this, false);
    $this->actingAs($this->jane)->patch('/settings/my-website', ['name' => 'Jane Doe', 'tagline' => 'Katy first-time buyers', 'bio' => 'Twelve years helping buyers.',
        'phone' => '01917621609', 'video' => 'https://example.com/not-a-video', 'social' => ['facebook' => 'Eaque accusamus dolo', 'instagram' => '@janedoe'],
        'ailly_name' => 'whitney'])
        ->assertSessionHasErrors(['phone', 'video', 'social.facebook', 'form'])
        ->assertSessionDoesntHaveErrors(['ailly_name', 'ailly_photo']);
    $info = $site->refresh()->info;
    expect($info['tagline'])->toBe('Katy first-time buyers')       // saved
        ->and($info['phone'])->toBe('(512) 555-0177')                // kept as it was
        ->and($info['social'])->toBe(['instagram' => 'https://www.instagram.com/janedoe'])
        ->and($site->settings['ailly']['name'])->toBe('whitney');
    expect(session('errors')->get('social.facebook')[0])->toContain('Facebook');

    $this->actingAs($this->jane)->patch('/settings/my-website', ['name' => 'Jane Doe', 'bio' => 'Lorem ipsum dolor sit amet.'])->assertSessionHasNoErrors();
    $this->actingAs($this->jane)->post('/settings/my-website/publish', ['live' => true])->assertSessionHasErrors('live');
    expect($site->refresh()->status)->toBe('draft');
});
