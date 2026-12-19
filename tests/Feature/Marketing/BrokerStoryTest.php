<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Marketing\Blocks;
use Modules\Marketing\BrokerStory;
use Modules\Marketing\Console\StarterContent;
use Modules\Marketing\Content\Topics;
use Modules\Marketing\Highlights;
use Modules\Marketing\Website;

/*
| Owner's request (19 Dec 2026): For brokers and For agents tell a story (a journey across the page, then one section
| per standout feature with a picture of its screen), feature pages, a page per state HQ has opened, and an AI writer
| that says how RightAlly helps from checked facts only.
*/

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 15:00', 'UTC'));
    config(['core.hq_host' => 'app.rightally.io']);
    $this->artisan('tenants:bootstrap-hq');
    $this->staff = app(TenantContext::class)->runAs(Tenant::query()->where('type', 'hq')->sole(), fn () => User::factory()->hqStaff()->create());
});

function storyDesk(string $state, string $mode = 'live'): void
{
    DB::connection(Connections::control())->table('content_desks')->insert(['tenant_id' => 0, 'state' => $state, 'mode' => $mode, 'level' => 1, 'level_since' => now(),
        'created_at' => now(), 'updated_at' => now()]);
    cache()->forget('marketing:open-states');
}

it('tells the broker story on For brokers: the journey, ten sections with their pictures, then the rest', function (): void {
    $this->artisan('marketing:starter')->assertSuccessful();
    $html = (string) $this->get('http://rightally.io/for-brokers')->assertOk()->getContent();

    expect($html)->toContain('Grow your brokerage. Run all of it from one place.')->toContain(BrokerStory::BROKER_JOURNEY)
        ->toContain('class="j-road"')->toContain('href="#recruit"')->toContain('Daniel Brooks just changed brokerage');
    foreach (BrokerStory::brokerSpotlights() as $spot) {
        expect($html)->toContain('id="'.$spot['anchor'].'"')->toContain(e($spot['heading']))->toContain('v-'.$spot['visual']);
    }
    expect(count(BrokerStory::brokerSpotlights()))->toBe(10)
        ->and(strpos($html, 'id="studio"'))->toBeLessThan(strpos($html, 'more you won'))
        ->and($html)->toContain('Live call')->toContain('lonestarrealty.com/homes/frisco');

    $agents = (string) $this->get('http://rightally.io/for-agents')->assertOk()->getContent();
    expect($agents)->toContain(Highlights::AGENT_JOURNEY)->toContain('Write the offer by answering questions')->toContain('id="today"');
    $this->get('http://rightally.io/features/recruiting')->assertOk()->assertSee('likely to move');
    $this->get('http://rightally.io/features/contract-assistant')->assertOk()->assertSee('Texas');
    $this->get('http://rightally.io/features/ai-assistant')->assertOk();
});

it('adds the story to live pages once, after the top, and never again once HQ removes it', function (): void {
    $site = app(Website::class);
    $old = [['type' => 'hero', 'heading' => BrokerStory::OLD_BROKER_HERO, 'text' => 'Agents, deals and money.', 'cta_label' => 'Choose a package', 'cta_href' => '/pricing'],
        ['type' => 'answer', 'question' => 'Why do brokerages choose RightAlly?', 'answer' => 'Because it replaces many separate tools with one system, one login and one bill; it is easy for agents of every age; client data is kept safe and apart; and RightAlly moves your people, agents and deals over for you.'],
        ['type' => 'cta', 'heading' => 'Ready', 'text' => '', 'label' => 'Start now', 'href' => '/start']];
    $ulid = $site->saveDraft(null, 'en', 'for-brokers', 'RightAlly for brokerages: one system, one bill', 'For broker owners: agents, deals and money in one place.', $old, $this->staff);
    $site->publish($ulid, $this->staff);
    $agentsUlid = $site->saveDraft(null, 'en', 'for-agents', 'RightAlly for agents: your business on your phone', 'For agents: contacts, follow-up and deals on your phone.', $old, $this->staff);
    $site->publish($agentsUlid, $this->staff);
    $site->saveDraft($agentsUlid, 'en', 'for-agents', 'RightAlly for agents: your business on your phone', 'HQ is still working on this page draft, so leave it.', $old, $this->staff);

    expect(StarterContent::addHighlights($site, $this->staff))->toBe(2); // For agents has a draft: it gets the story too, and stays a draft
    $agents = $site->page('en', 'for-agents');
    expect($agents->blocks)->toContain(Highlights::AGENT_JOURNEY)->and($agents->draft_blocks)->toContain(Highlights::AGENT_JOURNEY)
        ->and($agents->draft_description)->toBe('HQ is still working on this page draft, so leave it.');
    $blocks = (array) json_decode((string) $site->page('en', 'for-brokers')->blocks, true);
    expect(array_column($blocks, 'type'))->toBe(['hero', 'journey', ...array_fill(0, 10, 'spotlight'), 'features', 'answer', 'cta'])
        ->and($blocks[0]['heading'])->toBe(BrokerStory::brokerHero()['heading']);

    // HQ takes the journey out: it stays out.
    $site->saveDraft($ulid, 'en', 'for-brokers', 'RightAlly for brokerages: one system, one bill', 'For broker owners: agents, deals and money in one place.',
        array_values(array_filter($blocks, fn (array $b): bool => $b['type'] !== 'journey')), $this->staff);
    $site->publish($ulid, $this->staff);
    expect(StarterContent::addHighlights($site, $this->staff))->toBe(0)
        ->and(array_column((array) json_decode((string) $site->page('en', 'for-brokers')->blocks, true), 'type'))->not->toContain('journey');
});

it('keeps a headline HQ wrote itself', function (): void {
    $site = app(Website::class);
    $ulid = $site->saveDraft(null, 'en', 'for-brokers', 'RightAlly for brokerages: one system, one bill', 'For broker owners: agents, deals and money in one place.', [
        ['type' => 'hero', 'heading' => 'Our own words for brokers', 'text' => '', 'cta_label' => '', 'cta_href' => ''],
        ['type' => 'cta', 'heading' => 'Ready', 'text' => '', 'label' => 'Start now', 'href' => '/start']], $this->staff);
    $site->publish($ulid, $this->staff);
    StarterContent::addHighlights($site, $this->staff);

    expect(json_decode((string) $site->page('en', 'for-brokers')->blocks, true)[0]['heading'])->toBe('Our own words for brokers');
});

it('shows a page for each state HQ has opened, and only those', function (): void {
    $this->artisan('marketing:starter')->assertSuccessful();
    $this->get('http://rightally.io/tx')->assertNotFound();
    storyDesk('TX');
    storyDesk('CA', 'off');

    $this->get('http://rightally.io/tx')->assertOk()->assertSee('Run your Texas brokerage in one place')->assertSee('TREC forms are built in');
    $this->get('http://rightally.io/texas')->assertRedirect('/tx');
    $this->get('http://rightally.io/ca')->assertNotFound();
    expect((string) $this->get('http://rightally.io/sitemap.xml')->getContent())->toContain('rightally.io/tx<');

    storyDesk('GA');
    $this->get('http://rightally.io/ga')->assertOk()->assertSee('Forms and e-signatures')->assertDontSee('Contracts from a conversation');
});

it('writes contract topics only where the assistant works, county pages from listings, and RightAlly facts for HQ only', function (): void {
    storyDesk('GA');
    $desk = DB::connection(Connections::control())->table('content_desks')->where('state', 'GA')->first();
    $topics = [];
    while (($t = Topics::next($desk, Topics::HQ)) !== null && count($topics) < 400) {
        $topics[] = $t['topic'];
    }
    expect($topics)->not->toContain('contracts')->toContain('recruiting-ready');

    expect(Highlights::forWriter('recruiting', 'TX'))->toContain('How RightAlly helps')->toContain('likely to move')
        ->and(Highlights::forWriter('contracts', 'GA'))->toBe('')
        ->and(Highlights::forWriter('contracts', 'TX'))->toContain('TREC')
        ->and(Highlights::forWriter('open-house-weather', 'TX'))->toBe('');
});

it('checks the new blocks: links stay on this site or https, and pictures come from the known set', function (): void {
    expect(fn () => Blocks::clean([['type' => 'features', 'heading' => 'X', 'items' => [['title' => 'A', 'text' => 'B', 'href' => 'javascript:alert(1)']]]]))
        ->toThrow(ValidationException::class);
    $clean = Blocks::clean([['type' => 'spotlight', 'anchor' => 'Bad Anchor!', 'kicker' => '', 'heading' => 'H', 'text' => '', 'items' => [['title' => 'T', 'text' => '']],
        'cta_label' => '', 'cta_href' => '', 'visual' => '../../etc/passwd']]);
    expect($clean[0]['anchor'])->toBe('')->and($clean[0]['visual'])->toBe('recruiting');
});
