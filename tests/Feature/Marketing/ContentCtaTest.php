<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Ads\Studio\Render\FakeRenderer;
use Modules\Ads\Studio\Render\StudioRenderer;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Enums\TenantType;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Crm\Models\Lead;
use Modules\Crm\Models\LeadSource;
use Modules\Marketing\Blocks;
use Modules\Marketing\Content\Publisher;
use Modules\Marketing\Http\TalkController;
use Modules\Sites\Content\PostCta;
use Modules\Sites\Content\Posts;
use Modules\Sites\Models\SitePost;
use Modules\Sites\SiteSetup;

/*
| CT1: what AI-written posts and pages ask readers to do, and where the answers go. A brokerage's post offers what
| the post is about (homes for a buying post, a home value for a selling post), part-way down and at the end, and its
| leads are named after the post. RightAlly's own posts and landing pages end with "Talk to us", a lead in HQ's CRM.
| Questions become an accordion with FAQPage data; each approved post gets a cover in the website's colours.
*/

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-01 09:00', 'UTC'));
    config(['core.hq_host' => 'app.rightally.io']);
    $this->artisan('tenants:bootstrap-hq');
    Http::fake(['api.indexnow.org/*' => Http::response('', 200)]);
    Storage::fake('public');
    app()->instance(StudioRenderer::class, $this->renderer = new FakeRenderer);
});

/** A brokerage with a live website and a blog-writer desk, and one draft waiting for the broker. */
function ctBrokerage(string $title, string $body): array
{
    $tenant = test()->onTenantHost('acme');
    $owner = User::factory()->owner()->create();
    $sites = app(SiteSetup::class);
    $site = $sites->create('modern', ['name' => 'Acme Realty', 'area' => 'Austin', 'state' => 'TX', 'licence' => '9001234'], $owner);
    SitePost::query()->where('site_id', $site->id)->delete();
    $sites->publish($site, true, $owner);
    $db = DB::connection(Connections::control());
    $desk = $db->table('content_desks')->insertGetId(['tenant_id' => $tenant->id, 'user_id' => null, 'state' => 'TX', 'mode' => 'live', 'level' => 1,
        'level_since' => now(), 'cities' => '["Austin"]', 'inputs' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $ulid = (string) Str::ulid();
    $db->table('content_drafts')->insert(['ulid' => $ulid, 'desk_id' => $desk, 'tenant_id' => $tenant->id, 'state' => 'TX', 'city' => 'Austin', 'kind' => 'post',
        'topic' => $title, 'title' => $title, 'slug' => Str::slug($title), 'description' => 'A plain guide for Austin.', 'body' => $body,
        'faq' => json_encode([['q' => 'How long does it take?', 'a' => 'Usually 30 to 45 days.'], ['q' => 'Do I need an agent?', 'a' => 'It helps.']]),
        'facts' => '[]', 'checks' => '[]', 'similarity' => 0.05, 'status' => 'review', 'created_at' => now(), 'updated_at' => now()]);

    return [$tenant, $owner, $site, $ulid];
}

function ctBody(): string
{
    $p = fn (string $s): string => str_repeat($s.' ', 30);

    return $p('Most sellers in Austin start with a price.')."\n\n## Price it right\n\n".$p('Look at recent sales.')."\n\n## Get it ready\n\n".$p('Fix what buyers notice.')
        ."\n\n## Pick your timing\n\n".$p('Spring brings more buyers.')."\n\n## After the offer\n\n".$p('Inspections come next.');
}

it('ends a selling post with a home value offer, adds one part-way down, a cover and FAQ data, and names its leads after the post', function (): void {
    [$tenant, $owner, $site, $ulid] = ctBrokerage('Selling your Austin home this spring', ctBody());
    $url = app(Publisher::class)->approveForTenant($tenant->id, $ulid, $owner);
    $post = SitePost::query()->sole();

    expect($post->cover_media)->not->toBeNull() // drawn in the website's colours, no photos
        ->and($this->renderer->pages[0])->toContain('Selling your Austin home this spring')->toContain('Acme Realty')->not->toContain('<img');

    $host = (string) parse_url($url, PHP_URL_HOST);
    $html = $this->get('http://'.$host.'/blog/'.$post->slug)->assertOk()->getContent();
    expect($html)->toContain('Thinking of selling?')->toContain('href="/home-value"')->toContain('class="post-cta"')
        ->toContain('<details class="faq-item" open><summary>How long does it take?</summary>')->toContain('"@type":"FAQPage"')
        ->toContain('<option value="sell" selected>')->toContain('Ask an agent');
    // The short offer sits before the third main heading, never above the first.
    expect(strpos($html, 'class="post-cta"'))->toBeGreaterThan(strpos($html, 'id="get-it-ready"'))->toBeLessThan(strpos($html, 'id="pick-your-timing"'));

    $this->post('http://'.$host.'/_lead', ['name' => 'Sam Seller', 'email' => 'sam@x.test', 'intent' => 'sell', 'return' => '/blog/'.$post->slug,
        't' => Crypt::encryptString((string) (time() - 30))])->assertRedirect('http://'.$host.'/blog/'.$post->slug.'?sent=1#contact');
    app(TenantContext::class)->set($tenant);
    $lead = Lead::query()->sole();
    expect(LeadSource::query()->find($lead->source_id)?->name)->toBe('Blog: Selling your Austin home this spring')->and($lead->intent)->toBe('sell');
});

it('matches the offer to what the post is about', function (): void {
    $post = fn (string $title, ?string $category = null, string $body = 'Some words.'): SitePost => new SitePost(['title' => $title, 'category' => $category, 'body' => $body]);

    expect(PostCta::intent($post('Buying your first home in Round Rock')))->toBe('buy')
        ->and(PostCta::intent($post('Getting your Austin home ready to sell')))->toBe('sell')
        ->and(PostCta::intent($post('A local guide', 'Selling')))->toBe('sell')
        ->and(PostCta::intent($post('Austin homes this month')))->toBe('general')
        ->and(PostCta::intent($post('Places to live', null, 'If you are buying a home here, start with the commute.')))->toBe('buy');
    // A post too short for a part-way offer gets none.
    expect(PostCta::insertMid('<p>a</p><h2 id="x">X</h2><p>b</p>', ['title' => 'T', 'text' => 'x', 'label' => 'Go', 'href' => '/homes']))->not->toContain('post-cta');
});

it('turns a Questions section into an accordion and FAQ data, and leaves other bold text alone', function (): void {
    $r = Posts::render("Intro.\n\n**Tip:** keep receipts.\n\n## Questions\n\n**How much down?** About 3%.\n\n**How long?** 30 days.\n\n---\n\n*Written for X.*");

    expect($r['faq'])->toBe([['q' => 'How much down?', 'a' => 'About 3%.'], ['q' => 'How long?', 'a' => '30 days.']])
        ->and($r['html'])->toContain('<p><strong>Tip:</strong> keep receipts.</p>')->toContain('<p><em>Written for X.</em></p>');
});

it('ends RightAlly\'s own posts and landing pages with "Talk to us", a lead in HQ\'s CRM with its own consent wording', function (): void {
    $hq = Tenant::query()->where('type', TenantType::Hq)->sole();
    $by = app(TenantContext::class)->runAs($hq, fn () => User::factory()->owner()->create());
    $db = DB::connection(Connections::control());
    $desk = $db->table('content_desks')->insertGetId(['tenant_id' => 0, 'user_id' => null, 'state' => 'TX', 'mode' => 'live', 'level' => 1, 'level_since' => now(),
        'cities' => '["Austin"]', 'inputs' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $draft = function (string $kind, string $title, string $body) use ($db, $desk): string {
        $ulid = (string) Str::ulid();
        $db->table('content_drafts')->insert(['ulid' => $ulid, 'desk_id' => $desk, 'tenant_id' => 0, 'state' => 'TX', 'city' => 'Austin', 'kind' => $kind, 'topic' => $title,
            'title' => $title, 'slug' => 'tx-'.Str::slug($title), 'description' => 'Leads, deals, forms and commissions in one system for Texas brokerages and their agents.',
            'body' => $body, 'faq' => json_encode([['q' => 'Is it one system?', 'a' => 'Yes, one system.']]), 'facts' => '[]', 'checks' => '[]', 'similarity' => 0.05,
            'status' => 'review', 'created_at' => now(), 'updated_at' => now()]);

        return $ulid;
    };
    $answer = 'A Texas brokerage platform keeps leads, deals, TREC forms, e-sign and commissions in one system, with broker review on every file, so agents stop retyping the same client into separate tools every day.';
    $post = app(Publisher::class)->approve($draft('post', 'Transaction management for Texas brokerages', $answer."\n\n## One system\n\nEverything together."), $by);
    $page = app(Publisher::class)->approve($draft('landing', 'Brokerage software for Texas', $answer."\n\n## Built for Texas\n\nTREC forms on every deal."), $by);

    $postHtml = $this->get(str_replace('https://', 'http://', $post))->assertOk()->getContent();
    expect($postHtml)->toContain('id="talk"')->toContain('action="/talk"')->toContain(TalkController::CONSENT)->toContain('"@type":"FAQPage"')
        ->toContain('https://app.rightally.io/start')->not->toContain('name="sms_consent" value="1" checked');
    $pageHtml = $this->get(str_replace('https://', 'http://', $page))->assertOk()->getContent();
    expect($pageHtml)->toContain('href="#talk"')->toContain('Talk to us')->toContain('action="/talk"');

    $path = (string) parse_url($post, PHP_URL_PATH);
    $form = ['name' => 'Dana Broker', 'brokerage' => 'Hill Country Homes', 'email' => 'dana@x.test', 'phone' => '(512) 555-0142', 'agents' => '11-50',
        'message' => 'Commission plans.', 'sms_consent' => '1', 'return' => $path, 'page' => 'Blog: Transaction management for Texas brokerages',
        't' => Crypt::encryptString((string) (time() - 30))];
    $this->post('http://rightally.io/talk', [...$form, 'website' => 'http://spam'])->assertRedirect('http://rightally.io'.$path.'?sent=1#talk'); // trap: kept nothing
    $this->post('http://rightally.io/talk', [...$form, 't' => Crypt::encryptString((string) time())])->assertRedirect('http://rightally.io'.$path.'?sent=1#talk'); // too fast
    $this->post('http://rightally.io/talk', $form)->assertRedirect('http://rightally.io'.$path.'?sent=1#talk');

    app(TenantContext::class)->set($hq);
    $lead = Lead::query()->with('contact')->sole();
    $source = LeadSource::query()->findOrFail($lead->source_id);
    expect($source->name)->toBe('RightAlly blog: Transaction management for Texas brokerages')
        ->and($source->consent_wording)->toBe(TalkController::CONSENT)
        ->and($lead->contact->first_name)->toBe('Dana')->and((bool) $lead->contact->sms_opt_in)->toBeTrue();
    expect($this->get('http://rightally.io'.$path.'?sent=1')->getContent())->toContain('We will be in touch within one business day');

    // A missing name comes back as a plain message, and nothing is kept.
    $this->post('http://rightally.io/talk', [...$form, 'name' => '', 'email' => 'x@x.test'])->assertRedirect()->assertRedirectContains('talk_error=');
    expect(Lead::query()->count())->toBe(1);
});

it('lets a page button point to the "Talk to us" form or a section of the page, and nothing else that starts with #', function (): void {
    $hero = fn (string $href): array => [['type' => 'hero', 'heading' => 'Hello there', 'text' => '', 'cta_label' => 'Talk', 'cta_href' => $href, 'second_label' => '', 'second_href' => '']];

    expect(Blocks::clean($hero('#talk'))[0]['cta_href'])->toBe('#talk');
    expect(Blocks::clean($hero('#recruit'))[0]['cta_href'])->toBe('#recruit'); // 19 Dec 2026: a section on the same page
    expect(fn () => Blocks::clean($hero('#not a section!')))->toThrow(ValidationException::class);
});
