<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Compensation\Actions\ManagePlans;
use Modules\Compensation\Enums\PlanType;
use Modules\Core\Support\Connections;
use Modules\Crm\VoiceUpdates;
use Modules\Transactions\EarnestMoney;
use Modules\Transactions\Models\Deal;
use Modules\Transactions\Offers\Compare;

/* QA 30 Dec 2026 (Lakshmi, Broker Stories 0–11): Medium issues. */

beforeEach(function (): void {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-06-03 15:00', 'America/Chicago'));
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create(['first_name' => 'Olive']);
    $this->agent = User::factory()->create(['first_name' => 'Pat']);
    $plans = app(ManagePlans::class);
    $plan = $plans->create(PlanType::Commission, '80/20', ['split' => ['mode' => 'percentage', 'agent_percent' => '80']]);
    $plans->publish($plan->versions()->sole(), CarbonImmutable::parse('2026-01-01'));
    $plans->setDefault($plan->fresh());
});

function q30mDeal(): Deal
{
    test()->actingAs(test()->agent)->post('/deals', ['type' => 'listing', 'street' => '9 Elm St', 'city' => 'Austin', 'state_code' => 'TX', 'price' => '925000'])->assertRedirect();

    return Deal::query()->latest('id')->firstOrFail();
}

it('B171: reads "Sunday 2pm" as the next Sunday at 2pm, so the follow-up is due before it', function (): void {
    $now = CarbonImmutable::parse('2026-12-30 15:00', 'America/Chicago'); // a Wednesday
    expect(VoiceUpdates::appointment('wants to see the house Sunday 2pm', $now)?->format('D Y-m-d H:i'))->toBe('Sun 2027-01-03 14:00')
        ->and(VoiceUpdates::appointment('call tomorrow at 10:30 am', $now)?->format('Y-m-d H:i'))->toBe('2026-12-31 10:30')
        ->and(VoiceUpdates::appointment('has 3 beds and 2 baths', $now))->toBeNull()
        ->and(VoiceUpdates::appointment('today 1pm', $now))->toBeNull(); // already past
});

it('B195: a deposit above the price is questioned, a wrong one can be removed, and only this brokerage\'s deposits are found', function (): void {
    $deal = q30mDeal();
    $money = app(EarnestMoney::class);
    expect(fn () => $money->expect($deal, 9_999_999_900, 'title', 'Title Co', null, $this->owner))->toThrow(ValidationException::class, 'more than the price');
    $ulid = $money->expect($deal, 1_000_000, 'title', 'Title Co', null, $this->owner);
    $money->remove($ulid, $this->owner);
    expect(DB::connection(Connections::cell())->table('tx_deposits')->where('ulid', $ulid)->exists())->toBeFalse();

    // A deposit id that is not this brokerage's (or a received one) is never removed.
    expect(fn () => $money->remove((string) Str::ulid(), $this->owner))->toThrow(ValidationException::class);
});

it('B190: an expired offer is not rated Strong or Fair', function (): void {
    $o = (object) ['price_cents' => 92_500_000, 'financing' => 'cash', 'proof' => 'proof_of_funds', 'contingencies' => '[]', 'appraisal_gap_cents' => null, 'option_days' => null,
        'closing_date' => '2026-07-01', 'expires_at' => '2026-06-01 10:00:00', 'down_percent' => null, 'earnest_cents' => null];
    $certainty = (new ReflectionMethod(Compare::class, 'certainty'))->invoke(null, $o, 92_500_000);
    expect($certainty['grade'])->toBe('Expired')->and($certainty['score'])->toBe(0);
});
