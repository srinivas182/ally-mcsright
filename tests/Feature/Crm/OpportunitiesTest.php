<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Actions\Pipelines;
use Modules\Crm\Models\Lead;
use Modules\Crm\Models\Opportunity;
use Modules\Crm\Models\Pipeline;
use Modules\Crm\Models\Stage;

/* OP1: pipeline cards (opportunities), new leads landing in the first stage, and CRM › Pipelines (brokerage and private). */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00:00'));
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create();
    $this->agent = User::factory()->create(['first_name' => 'Ann']);
    $this->other = User::factory()->create(['first_name' => 'Bob']);
    $this->pat = app(ManageContacts::class)->create(['first_name' => 'Pat', 'email' => 'pat@x.test'], $this->agent);
});

function opStage(string $pipeline, string $name): Stage
{
    app(Pipelines::class)->all();

    return Stage::query()->where('name', $name)->where('pipeline_id', Pipeline::query()->where('name', $pipeline)->value('id'))->sole();
}

it('gives every new lead a card in the first stage of Buyers or Sellers, for the lead\'s agent', function (): void {
    $lead = Lead::query()->create(['contact_id' => $this->pat->id, 'source' => 'website', 'channel' => 'direct', 'status' => 'new', 'intent' => 'buy', 'zip' => '77081', 'price_max' => 450000]);
    $card = Opportunity::query()->sole();
    expect($card->stage_id)->toBe(opStage('Buyers', 'New')->id)->and($card->title)->toBe('Buying in 77081')->and($card->value_cents)->toBe(45_000_000)
        ->and($card->lead_id)->toBe($lead->id)->and($this->pat->fresh()?->stage_id)->toBe($card->stage_id);

    $lead->forceFill(['status' => 'assigned', 'assigned_user_id' => $this->other->id])->save();
    expect($card->fresh()?->owner_user_id)->toBe($this->other->id);

    // A second enquiry doesn't make a second Buyers card; a seller enquiry gets its own Sellers card.
    Lead::query()->create(['contact_id' => $this->pat->id, 'source' => 'zillow', 'channel' => 'portal', 'status' => 'new', 'intent' => 'buy']);
    Lead::query()->create(['contact_id' => $this->pat->id, 'source' => 'website', 'channel' => 'direct', 'status' => 'new', 'intent' => 'sell', 'property' => '12 Oak St']);
    expect(Opportunity::query()->count())->toBe(2)
        ->and(Opportunity::query()->latest('id')->first()?->stage_id)->toBe(opStage('Sellers', 'New')->id);
});

it('moves a person\'s card; Closed marks it won and Lost marks it lost', function (): void {
    $this->actingAs($this->agent)->post("/contacts/{$this->pat->ulid}/stage", ['stage' => opStage('Buyers', 'Showing')->ulid])->assertSessionHasNoErrors();
    $card = Opportunity::query()->sole();
    expect($card->status)->toBe('open');

    $this->actingAs($this->agent)->post("/contacts/{$this->pat->ulid}/stage", ['stage' => opStage('Buyers', 'Closed')->ulid]);
    expect($card->fresh()?->status)->toBe('won')->and($card->fresh()?->closed_at)->not->toBeNull()->and(Opportunity::query()->count())->toBe(1);
    $this->actingAs($this->agent)->post("/contacts/{$this->pat->ulid}/stage", ['stage' => opStage('Buyers', 'Lost')->ulid]);
    expect($card->fresh()?->status)->toBe('lost');
});

it('lets the broker add pipelines and set stages; agents keep private pipelines only they see', function (): void {
    $this->actingAs($this->owner)->post('/pipelines', ['name' => 'Rentals', 'kind' => 'other', 'private' => false])->assertSessionHasNoErrors();
    $rentals = Pipeline::query()->where('name', 'Rentals')->sole();
    expect($rentals->owner_user_id)->toBeNull()->and($rentals->stages->pluck('name')->all())->toBe(['New', 'Working', 'Under contract', 'Closed', 'Lost']);

    // Agents can't change the brokerage's pipelines, but can make their own.
    $this->actingAs($this->agent)->post("/pipelines/{$rentals->ulid}/stages", ['name' => 'Applied'])->assertSessionHasErrors('pipeline');
    $this->actingAs($this->agent)->post('/pipelines', ['name' => 'My investors', 'kind' => 'buyer', 'private' => false])->assertSessionHasErrors('pipeline');
    $this->actingAs($this->agent)->post('/pipelines', ['name' => 'My investors', 'kind' => 'buyer', 'private' => true])->assertSessionHasNoErrors();
    $mine = Pipeline::query()->where('name', 'My investors')->sole();
    expect($mine->owner_user_id)->toBe($this->agent->id);
    $this->actingAs($this->other)->get('/pipelines')->assertInertia(fn (Assert $p) => $p->component('crm/pipelines')
        ->where('pipelines', fn ($list) => collect($list)->pluck('name')->all() === ['Buyers', 'Sellers', 'Rentals']));
    $this->actingAs($this->agent)->get('/pipelines')->assertInertia(fn (Assert $p) => $p->where('pipelines.3.name', 'My investors')->where('pipelines.3.canChange', true)
        ->where('pipelines.0.canChange', false));

    // A card in a private pipeline doesn't change the person's brokerage stage.
    $this->actingAs($this->agent)->post("/contacts/{$this->pat->ulid}/stage", ['stage' => Stage::query()->where('pipeline_id', $mine->id)->where('name', 'Showing')->value('ulid')]);
    expect($this->pat->fresh()?->stage_id)->toBeNull()->and(Opportunity::query()->where('pipeline_id', $mine->id)->count())->toBe(1);
    $this->actingAs($this->other)->post("/contacts/{$this->pat->ulid}/stage", ['stage' => Stage::query()->where('pipeline_id', $mine->id)->value('ulid')])->assertNotFound();

    // The broker can switch private pipelines off.
    $this->actingAs($this->owner)->post('/pipelines/agents', ['on' => false]);
    $this->actingAs($this->other)->post('/pipelines', ['name' => 'Mine too', 'kind' => 'buyer', 'private' => true])->assertSessionHasErrors('pipeline');
});

it('sets how likely each stage is to close, one Under contract stage, and moves cards when a stage is removed', function (): void {
    $working = opStage('Buyers', 'Showing');
    $this->actingAs($this->owner)->patch("/stages/{$working->ulid}/settings", ['probability' => 40, 'under_contract' => true])->assertSessionHasNoErrors();
    expect($working->fresh()?->probability)->toBe(40)->and($working->fresh()?->under_contract)->toBeTrue()
        ->and(opStage('Buyers', 'Under contract')->under_contract)->toBeFalse();
    $this->actingAs($this->owner)->patch("/stages/{$working->ulid}/settings", ['probability' => 140])->assertSessionHasErrors('probability');
    $this->actingAs($this->agent)->patch("/stages/{$working->ulid}/settings", ['probability' => 10])->assertSessionHasErrors('pipeline');

    $this->actingAs($this->agent)->post("/contacts/{$this->pat->ulid}/stage", ['stage' => $working->ulid]);
    $this->actingAs($this->owner)->delete("/stages/{$working->ulid}", ['move_to' => opStage('Buyers', 'Nurture')->ulid])->assertSessionHasNoErrors();
    expect(Opportunity::query()->sole()->stage_id)->toBe(opStage('Buyers', 'Nurture')->id);

    // A pipeline with open cards stays until they are moved or closed.
    $buyers = Pipeline::query()->where('name', 'Buyers')->sole();
    $this->actingAs($this->owner)->delete("/pipelines/{$buyers->ulid}")->assertSessionHasErrors('pipeline');
});

it('keeps pipeline and stage names unique, so two "Buyers" or two "Showing" cannot be mixed up', function (): void {
    $pipelines = app(Pipelines::class);
    $pipelines->all();
    expect(fn () => $pipelines->create('buyers', 'buyer', false, $this->owner))->toThrow(ValidationException::class);
    $buyers = Pipeline::query()->where('name', 'Buyers')->sole();
    expect(fn () => $pipelines->addStage($buyers, 'showing', $this->owner))->toThrow(ValidationException::class)
        ->and(fn () => $pipelines->updateStage(opStage('Buyers', 'New'), ['name' => 'Showing'], $this->owner))->toThrow(ValidationException::class);
    // An agent's own pipeline may share a name with the brokerage's.
    expect($pipelines->create('Buyers', 'buyer', true, $this->agent)->name)->toBe('Buyers');
});
