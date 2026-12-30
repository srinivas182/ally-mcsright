<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Modules\Ads\Review\AdCheck;
use Modules\Appointments\Mail\GuideMail;
use Modules\Compensation\Actions\ManagePlans;
use Modules\Compensation\Enums\PlanType;
use Modules\Crm\FairHousing;
use Modules\Transactions\Models\Deal;

/* QA 30 Dec 2026 (Lakshmi, Broker Stories 0–11): the High issues B157–B165. */

beforeEach(function (): void {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-06-01 09:00'));
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create(['first_name' => 'Olive']);
    $this->agent = User::factory()->create(['first_name' => 'Pat']);
    $plans = app(ManagePlans::class);
    $plan = $plans->create(PlanType::Commission, '80/20', ['split' => ['mode' => 'percentage', 'agent_percent' => '80']]);
    $plans->publish($plan->versions()->sole(), CarbonImmutable::parse('2026-01-01'));
    $plans->setDefault($plan->fresh());
});

function q30Deal(): Deal
{
    test()->actingAs(test()->agent)->post('/deals', ['type' => 'listing', 'street' => '9 Elm St', 'city' => 'Austin', 'state_code' => 'TX', 'price' => '400000'])->assertRedirect();

    return Deal::query()->latest('id')->firstOrFail();
}

it('B157: catches "Whites only area", "White neighborhood, no Section 8", but not white cabinets', function (): void {
    expect(FairHousing::flags('Whites only area, great for singles. No wheelchairs. Able-bodied buyers preferred.'))->toContain('whites only', 'no wheelchairs', 'able-bodied')
        ->and(FairHousing::flags('White neighborhood, no Section 8'))->toContain('white neighborhood', 'no section 8')
        ->and(FairHousing::flags('Bright kitchen with white cabinets in a quiet area, single-story.'))->toBe([]);
});

it('B170: marks "result guaranteed" without the comma as a promise', function (): void {
    $findings = collect(app(AdCheck::class)->run('Call me today, result guaranteed.', 'ad')['findings']);
    expect($findings->where('rule', 'claims')->pluck('text')->all())->toContain('result guaranteed');
});

it('B158: a bio that breaks Fair Housing is refused with the words found', function (): void {
    $this->actingAs($this->agent)->post('/profile/finish', ['bio' => 'I help young families find safe Christian neighborhoods in Katy. No Section 8 please.'])
        ->assertSessionHasErrors('bio');
    $message = session('errors')->get('bio')[0];
    expect($message)->toStartWith('Your bio has words that can break Fair Housing rules')
        ->toContain('young families', 'christian', 'no section 8', 'safe neighborhood');
});

it('B161: a commission above the price is refused, and the amounts can be corrected while the deal is open', function (): void {
    $deal = q30Deal();
    $this->actingAs($this->agent)->post("/deals/{$deal->ulid}/status", ['status' => 'under_contract', 'price' => '400000', 'gci' => '900000', 'contract_date' => '2026-06-01', 'closing_date' => '2026-07-01'])
        ->assertSessionHasErrors(['gci' => 'The commission ($900,000) is more than the price ($400,000). Check both numbers.']);
    $this->actingAs($this->agent)->post("/deals/{$deal->ulid}/status", ['status' => 'under_contract', 'price' => '400000', 'gci' => '12000', 'contract_date' => '2026-06-01', 'closing_date' => '2026-07-01'])
        ->assertSessionHasNoErrors();
    $this->actingAs($this->agent)->post("/deals/{$deal->ulid}/money", ['price' => '410000', 'gci' => '900000'])->assertSessionHasErrors('gci');
    $this->actingAs($this->agent)->post("/deals/{$deal->ulid}/money", ['price' => '410000', 'gci' => '12300'])->assertSessionHasNoErrors();
    expect($deal->fresh()->price_cents)->toBe(41_000_000)->and($deal->fresh()->gci_cents)->toBe(1_230_000);
});

it('B162: a contract date in the future or after closing is refused', function (): void {
    $deal = q30Deal();
    $this->actingAs($this->agent)->post("/deals/{$deal->ulid}/status", ['status' => 'under_contract', 'price' => '400000', 'gci' => '12000', 'contract_date' => '2026-06-20', 'closing_date' => '2026-07-01'])
        ->assertSessionHasErrors(['contract_date' => 'The contract date is in the future. Use the day everyone signed (today or earlier).']);
    $this->actingAs($this->agent)->post("/deals/{$deal->ulid}/status", ['status' => 'under_contract', 'price' => '400000', 'gci' => '12000', 'contract_date' => '2026-06-01', 'closing_date' => '2026-05-20'])
        ->assertSessionHasErrors(['contract_date' => 'The contract date is after the closing date. Check both dates.']);
});

it('B165: the plan email replies reach the agent in Messages, not no-reply', function (): void {
    $mail = new GuideMail('listing', 'Linda', [], 'Olive Owner', '(713) 555-0100', 'Acme', null, 'reply-abc@inbound.rightally.app');
    expect($mail->envelope()->replyTo[0]->address)->toBe('reply-abc@inbound.rightally.app');
});
