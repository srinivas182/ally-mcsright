<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Actions\Opportunities;
use Modules\Crm\Actions\Pipelines;
use Modules\Crm\Models\Opportunity;
use Modules\Crm\Models\OpportunityView;
use Modules\Crm\Models\Pipeline;
use Modules\Crm\Models\Stage;

/* OP2: CRM › Opportunities: board and list, filters, search, saved views and changes to many cards at once. */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00:00'));
    $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create();
    $this->agent = User::factory()->create(['first_name' => 'Ann']);
    $this->other = User::factory()->create(['first_name' => 'Bob']);
    $contacts = app(ManageContacts::class);
    $this->pat = $contacts->create(['first_name' => 'Pat', 'last_name' => 'Lee', 'email' => 'pat@x.test', 'phone' => '713-555-0101'], $this->agent);
    $this->bea = $contacts->create(['first_name' => 'Bea', 'email' => 'bea@x.test'], $this->other);
    // Company contacts (an agent's personal sphere stays private to them, even from the broker).
    foreach ([$this->pat, $this->bea] as $c) {
        $c->forceFill(['origin' => 'company'])->save();
    }
    $buyers = oppPipeline('Buyers');
    $this->patCard = app(Opportunities::class)->open($this->pat, $buyers, $this->agent, ['value_cents' => 40_000_000, 'source' => 'website']);
    $this->beaCard = app(Opportunities::class)->open($this->bea, $buyers, $this->other, ['value_cents' => 60_000_000, 'source' => 'zillow']);
});

function oppPipeline(string $name): Pipeline
{
    app(Pipelines::class)->all();

    return Pipeline::query()->where('name', $name)->sole();
}

function oppStage(string $pipeline, string $name): Stage
{
    return Stage::query()->where('name', $name)->where('pipeline_id', oppPipeline($pipeline)->id)->sole();
}

it('shows agents only their own cards and brokers every card, with counts and value per stage', function (): void {
    $this->actingAs($this->agent)->get('/opportunities')->assertOk()->assertInertia(fn (Assert $page) => $page->component('crm/opportunities')
        ->where('board.0.name', 'New')->where('board.0.count', 1)->where('board.0.value_cents', 40_000_000)->where('board.0.cards.0.name', 'Pat Lee')
        ->where('totals.count', 1)->where('canAssign', false));

    $this->actingAs($this->owner)->get('/opportunities')->assertInertia(fn (Assert $page) => $page
        ->where('board.0.count', 2)->where('board.0.value_cents', 100_000_000)->where('canAssign', true));
});

it('lists cards with search and filters', function (): void {
    $this->actingAs($this->owner)->get('/opportunities?view=list')->assertInertia(fn (Assert $page) => $page->where('view', 'list')
        ->where('rows.total', 2)->where('rows.data.0.pipeline', 'Buyers')->where('rows.data.0.stage', 'New'));
    $this->actingAs($this->owner)->get('/opportunities?view=list&q=PAT@x')->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)->where('rows.data.0.email', 'pat@x.test'));
    $this->actingAs($this->owner)->get('/opportunities?view=list&q=0101')->assertInertia(fn (Assert $page) => $page->where('rows.total', 1));
    $this->actingAs($this->owner)->get('/opportunities?view=list&source=zillow')->assertInertia(fn (Assert $page) => $page->where('rows.data.0.name', 'Bea'));
    $this->actingAs($this->owner)->get("/opportunities?view=list&agent={$this->other->id}")->assertInertia(fn (Assert $page) => $page->where('rows.total', 1));
    // An agent asking for someone else's cards gets their own.
    $this->actingAs($this->agent)->get("/opportunities?view=list&agent={$this->other->id}")->assertInertia(fn (Assert $page) => $page->where('rows.data.0.name', 'Pat Lee'));

    app(Opportunities::class)->move($this->beaCard, oppStage('Buyers', 'Lost'), $this->owner);
    $this->actingAs($this->owner)->get('/opportunities?view=list')->assertInertia(fn (Assert $page) => $page->where('rows.total', 1));
    $this->actingAs($this->owner)->get('/opportunities?view=list&status=lost')->assertInertia(fn (Assert $page) => $page->where('rows.data.0.name', 'Bea'));
});

it('moves a card only for people who can see it', function (): void {
    $showing = oppStage('Buyers', 'Showing');
    $this->actingAs($this->agent)->post("/opportunities/{$this->patCard->ulid}/stage", ['stage' => $showing->ulid])->assertRedirect();
    expect($this->patCard->fresh()?->stage_id)->toBe($showing->id)->and($this->pat->fresh()?->stage_id)->toBe($showing->id);

    $this->actingAs($this->agent)->post("/opportunities/{$this->beaCard->ulid}/stage", ['stage' => $showing->ulid])->assertNotFound();
    // A stage from another pipeline is not a move.
    $this->actingAs($this->agent)->post("/opportunities/{$this->patCard->ulid}/stage", ['stage' => oppStage('Sellers', 'New')->ulid])->assertNotFound();
});

it('moves, assigns and tags many cards at once; only brokers assign', function (): void {
    $showing = oppStage('Buyers', 'Showing');
    $cards = [$this->patCard->ulid, $this->beaCard->ulid];

    // An agent's bulk move skips the card they cannot see.
    $this->actingAs($this->agent)->post('/opportunities/bulk', ['cards' => $cards, 'action' => 'move', 'stage' => $showing->ulid])->assertRedirect();
    expect($this->patCard->fresh()?->stage_id)->toBe($showing->id)->and($this->beaCard->fresh()?->stage_id)->not->toBe($showing->id);
    $this->actingAs($this->agent)->post('/opportunities/bulk', ['cards' => $cards, 'action' => 'assign', 'owner' => $this->agent->id])->assertForbidden();

    $this->actingAs($this->owner)->post('/opportunities/bulk', ['cards' => $cards, 'action' => 'assign', 'owner' => $this->agent->id])->assertRedirect();
    expect(Opportunity::query()->where('owner_user_id', $this->agent->id)->count())->toBe(2);

    $this->actingAs($this->owner)->post('/opportunities/bulk', ['cards' => $cards, 'action' => 'tag', 'tag' => 'hot'])->assertRedirect();
    expect($this->pat->fresh()?->tags->pluck('name')->all())->toContain('hot');
});

it('saves views; brokers can share them, and each person removes only their own', function (): void {
    $this->actingAs($this->agent)->post('/opportunities/views', ['name' => 'Zillow', 'filters' => ['view' => 'list', 'source' => 'zillow', 'junk' => 'x'], 'shared' => true])->assertRedirect();
    $mine = OpportunityView::query()->sole();
    expect($mine->shared)->toBeFalse()->and($mine->filters)->toBe(['view' => 'list', 'source' => 'zillow']);

    $this->actingAs($this->owner)->post('/opportunities/views', ['name' => 'Team', 'filters' => ['view' => 'board'], 'shared' => true]);
    $this->actingAs($this->agent)->get('/opportunities')->assertInertia(fn (Assert $page) => $page->has('views', 2));
    $this->actingAs($this->other)->get('/opportunities')->assertInertia(fn (Assert $page) => $page->has('views', 1)->where('views.0.name', 'Team'));

    $this->actingAs($this->other)->delete("/opportunities/views/{$mine->ulid}")->assertNotFound();
    $this->actingAs($this->agent)->delete("/opportunities/views/{$mine->ulid}")->assertRedirect();
    expect(OpportunityView::query()->count())->toBe(1);
});

it('puts Opportunities in the CRM menu and sends the old board there', function (): void {
    $this->actingAs($this->agent)->get('/contacts/board')->assertRedirect('/opportunities');
});
