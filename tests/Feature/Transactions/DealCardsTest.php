<?php

declare(strict_types=1);

use App\Models\User;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Models\Opportunity;
use Modules\Crm\Models\Stage;
use Modules\Transactions\Models\Deal;

/* OP1: a deal started before the contract is signed is a card in the CRM pipelines, linked to the deal. */

it('puts a new deal on the pipeline as a card for its contact: a listing in Sellers, a buyer deal in Buyers', function (): void {
    $this->onTenantHost('acme');
    $agent = User::factory()->create();
    $bella = app(ManageContacts::class)->create(['first_name' => 'Bella', 'email' => 'bella@x.test'], $agent);

    $this->actingAs($agent)->post('/deals', ['type' => 'listing', 'street' => '12 Oak St', 'city' => 'Austin', 'state_code' => 'TX', 'price' => '500000', 'contact' => $bella->ulid])
        ->assertSessionHasNoErrors();
    $deal = Deal::query()->latest('id')->sole();
    $card = Opportunity::query()->sole();
    expect($card->deal_id)->toBe($deal->id)->and($card->owner_user_id)->toBe($agent->id)->and($card->value_cents)->toBe(50_000_000)
        ->and($card->title)->toBe('Selling: 12 Oak St')->and(Stage::query()->find($card->stage_id)?->name)->toBe('New');

    // A deal with no contact is not a card.
    $this->actingAs($agent)->post('/deals', ['type' => 'buyer', 'street' => '9 Elm St', 'city' => 'Austin', 'state_code' => 'TX', 'price' => '300000']);
    expect(Opportunity::query()->count())->toBe(1);
});
