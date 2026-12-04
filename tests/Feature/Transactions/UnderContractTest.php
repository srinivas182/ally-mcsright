<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Compensation\Actions\ManagePlans;
use Modules\Compensation\Enums\PlanType;
use Modules\Core\Support\Connections;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Actions\Opportunities;
use Modules\Crm\Actions\Pipelines;
use Modules\Crm\Models\Opportunity;
use Modules\Crm\Models\Pipeline;
use Modules\Crm\Models\Stage;
use Modules\Crm\Models\Task;
use Modules\Transactions\Deals;
use Modules\Transactions\Models\Deal;
use Modules\Transactions\Pipeline\UnderContract;

/*
| OP3: a card and its transaction stay in step: a transaction started from a card is linked to it, the card follows the
| transaction (under contract, closed, fell through), a contract everyone signed in RightAlly starts the transaction
| when nothing is missing, each stage can give the agent a task, and the board shows a forecast (an estimate).
*/

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00:00'));
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create();
    $this->agent = User::factory()->create(['first_name' => 'Ann']);
    $plans = app(ManagePlans::class);
    $plan = $plans->create(PlanType::Commission, '80/20', ['split' => ['mode' => 'percentage', 'agent_percent' => '80']]);
    $plans->publish($plan->versions()->sole(), CarbonImmutable::parse('2026-01-01'));
    $plans->setDefault($plan->fresh());
    $this->pat = app(ManageContacts::class)->create(['first_name' => 'Pat', 'email' => 'pat@x.test'], $this->agent);
    app(Pipelines::class)->all();
    $this->buyers = Pipeline::query()->where('name', 'Buyers')->sole();
    $this->card = app(Opportunities::class)->open($this->pat, $this->buyers, $this->agent, ['value_cents' => 45_000_000]);
});

function ucStage(Pipeline $p, string $name): Stage
{
    return Stage::query()->where('pipeline_id', $p->id)->where('name', $name)->sole();
}

function ucUnderContractStage(Pipeline $p): Stage
{
    return Stage::query()->where('pipeline_id', $p->id)->where('under_contract', true)->sole();
}

it('links a transaction typed in from a card, and moves the card as the transaction goes under contract and falls through', function (): void {
    $this->actingAs($this->agent)->post('/deals', ['type' => 'buyer', 'street' => '412 Elm St', 'city' => 'Austin', 'state_code' => 'TX', 'price' => '450000',
        'contact' => $this->pat->ulid, 'opportunity' => $this->card->ulid])->assertRedirect();
    $deal = Deal::query()->latest('id')->sole();
    expect($this->card->fresh()?->deal_id)->toBe($deal->id)->and(Opportunity::query()->count())->toBe(1);
    $this->actingAs($this->agent)->get("/opportunities/{$this->card->ulid}/transaction")->assertRedirect('/deals/'.$deal->ulid);

    app(Deals::class)->moveTo($deal, 'under_contract', $this->agent, ['price_cents' => 45_000_000, 'gci_cents' => 1_350_000, 'contract_date' => '2026-11-20', 'closing_date' => '2026-12-30']);
    expect($this->card->fresh()?->stage_id)->toBe(ucUnderContractStage($this->buyers)->id);

    app(Deals::class)->moveTo($deal->fresh(), 'fell_through', $this->agent, ['reason' => 'Buyer lost the loan']);
    expect($this->card->fresh()?->status)->toBe('lost');
});

it('does not link someone else\'s card', function (): void {
    $other = User::factory()->create();
    $this->actingAs($other)->post('/deals', ['type' => 'buyer', 'street' => '9 Oak Ave', 'state_code' => 'TX', 'opportunity' => $this->card->ulid])->assertRedirect();
    expect($this->card->fresh()?->deal_id)->toBeNull();
    $this->actingAs($other)->get("/opportunities/{$this->card->ulid}/transaction")->assertNotFound();
});

/** A sealed packet on the deal with the price and dates filled in. */
function ucSignedPacket(Deal $deal, User $by, array $values): string
{
    $db = DB::connection(Connections::cell());
    $template = $db->table('form_templates')->insertGetId(['ulid' => (string) Str::ulid(), 'tenant_id' => $deal->tenant_id, 'name' => 'Purchase contract', 'path' => 'x.pdf',
        'sha256' => str_repeat('a', 64), 'pages' => 1, 'page_sizes' => '[[612,792]]', 'created_by' => $by->id, 'created_at' => now(), 'updated_at' => now(),
        'fields' => json_encode([['key' => 'price', 'type' => 'text', 'bind' => 'deal.price'], ['key' => 'eff', 'type' => 'text', 'bind' => 'deal.contract_date'],
            ['key' => 'close', 'type' => 'text', 'bind' => 'deal.closing_date'], ['key' => 'sig', 'type' => 'signature', 'role' => 'buyer1']])]);
    $ulid = (string) Str::ulid();
    $packet = $db->table('form_packets')->insertGetId(['ulid' => $ulid, 'tenant_id' => $deal->tenant_id, 'deal_id' => $deal->id, 'title' => 'Purchase contract',
        'status' => 'completed', 'created_by' => $by->id, 'created_at' => now(), 'updated_at' => now()]);
    $db->table('form_packet_forms')->insert(['tenant_id' => $deal->tenant_id, 'packet_id' => $packet, 'template_id' => $template, 'template_version' => 1,
        'values' => json_encode($values), 'sort' => 1]);

    return $ulid;
}

it('starts the transaction by itself from a contract everyone signed, when nothing is missing', function (): void {
    $deal = app(Deals::class)->create(['type' => 'buyer', 'street' => '412 Elm St', 'city' => 'Austin', 'state_code' => 'TX'], $this->agent, $this->agent, $this->pat);
    app(UnderContract::class)->link($deal, $this->card->ulid, $this->agent);
    $deal->update(['gci_cents' => 1_350_000]);

    $result = app(UnderContract::class)->fromSignedContract(ucSignedPacket($deal, $this->agent, ['price' => '$455,000.00', 'eff' => '11/20/2026', 'close' => '12/30/2026']));

    expect($result)->toBe('started')->and($deal->fresh()?->status)->toBe('under_contract')->and($deal->fresh()?->price_cents)->toBe(45_500_000)
        ->and($deal->fresh()?->closing_date?->toDateString())->toBe('2026-12-30')
        ->and($this->card->fresh()?->stage_id)->toBe(ucUnderContractStage($this->buyers)->id);
});

it('asks the agent to confirm when the signed contract leaves something out (the commission here)', function (): void {
    $deal = app(Deals::class)->create(['type' => 'buyer', 'street' => '412 Elm St', 'city' => 'Austin', 'state_code' => 'TX'], $this->agent, $this->agent, $this->pat);
    app(UnderContract::class)->link($deal, $this->card->ulid, $this->agent);

    $result = app(UnderContract::class)->fromSignedContract(ucSignedPacket($deal, $this->agent, ['price' => '455000', 'eff' => '2026-11-20', 'close' => '2026-12-30']));

    expect($result)->toBe('task')->and($deal->fresh()?->status)->toBe('pre_contract')->and($deal->fresh()?->price_cents)->toBe(45_500_000)
        ->and($this->card->fresh()?->stage_id)->toBe(ucUnderContractStage($this->buyers)->id);
    $task = Task::query()->sole();
    expect($task->assigned_to)->toBe($this->agent->id)->and($task->title)->toContain('412 Elm St')->and($task->notes)->toContain('the commission');

    // A signed form with no price or dates on it (a disclosure) changes nothing.
    expect(app(UnderContract::class)->fromSignedContract(ucSignedPacket($deal, $this->agent, [])))->toBeNull();
});

it('gives the agent the stage\'s task when a card arrives, and shows a forecast labelled as an estimate', function (): void {
    $showing = ucStage($this->buyers, 'Showing');
    app(Pipelines::class)->updateStage($showing, ['entry_task' => 'Send the buyer guide', 'entry_task_days' => 2, 'probability' => 40], $this->owner);

    $this->actingAs($this->agent)->post("/opportunities/{$this->card->ulid}/stage", ['stage' => $showing->ulid])->assertRedirect();
    $task = Task::query()->sole();
    expect($task->title)->toBe('Send the buyer guide')->and($task->assigned_to)->toBe($this->agent->id)
        ->and($task->due_at->toDateString())->toBe('2026-11-22');

    $this->actingAs($this->agent)->get('/opportunities')->assertInertia(fn (Assert $page) => $page
        ->where('totals.forecast_cents', 18_000_000)
        ->where('board', fn ($board): bool => collect($board)->firstWhere('name', 'Showing')['forecast_cents'] === 18_000_000));
    $this->actingAs($this->owner)->get('/pipelines')->assertInertia(fn (Assert $page) => $page->where('pipelines', fn ($p): bool => collect($p)->flatMap(fn ($x) => $x['stages'])->firstWhere('name', 'Showing')['entry_task'] === 'Send the buyer guide'));
});
