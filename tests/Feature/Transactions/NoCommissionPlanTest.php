<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Validation\ValidationException;
use Modules\Transactions\Deals;

/* Watchtower WT-G7J0J5: going under contract with no commission plan for the agent and no default plan was an error page. */

it('says plainly when there is no commission plan to work out the commission', function (): void {
    $this->onTenantHost('acme');
    $agent = User::factory()->create(['first_name' => 'Pat', 'last_name' => 'Lee']);
    $deal = app(Deals::class)->create(['type' => 'buyer', 'street' => '412 Elm St', 'city' => 'Austin', 'state_code' => 'TX'], $agent, $agent);

    try {
        app(Deals::class)->moveTo($deal, 'under_contract', $agent, ['price_cents' => 45_000_000, 'gci_cents' => 1_350_000, 'contract_date' => '2026-11-20', 'closing_date' => '2026-12-30']);
        $this->fail('Expected a validation message.');
    } catch (ValidationException $e) {
        expect($e->errors()['status'][0])->toContain('no commission plan for Pat Lee')->toContain('Commissions › Commission plans');
    }
    expect($deal->fresh()?->status)->toBe('pre_contract');
});
