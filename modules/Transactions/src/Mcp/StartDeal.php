<?php

declare(strict_types=1);

namespace Modules\Transactions\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Crm\Mcp\McpContacts;
use Modules\Transactions\DealAccess;
use Modules\Transactions\Deals;

/**
 * Starts a deal for a contact, the same as "New deal" on the screen: the person's own deal (or, for an assistant, the
 * agent they help), the client as a party, and the brokerage's checklist. It starts before contract; going under
 * contract, with the commission, is done on the deal.
 */
#[Description('Start a deal (transaction) for a contact: a buyer deal for a buyer, a listing for a seller. Needs the contact id from search_contacts, the property address with its two-letter state, and the price if known. Then prepare_forms makes its contract forms. Never sets a commission.')]
final class StartDeal extends RightAllyTool
{
    protected string $name = 'start_deal';

    protected bool $writes = true;

    private const KINDS = ['buyer' => 'Buyer deal', 'listing' => 'Listing', 'lease' => 'Lease'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'contact_id' => $schema->string()->description('The client\'s contact id from search_contacts')->required(),
            'type' => $schema->string()->enum(array_keys(self::KINDS))->description('buyer, listing or lease')->required(),
            'street' => $schema->string()->description('Street address, e.g. 1408 Wren Ln')->required(),
            'city' => $schema->string(),
            'state_code' => $schema->string()->description('Two-letter state, e.g. TX')->required(),
            'postal_code' => $schema->string(),
            'price' => $schema->number()->description('Price in dollars, if known'),
        ];
    }

    protected function allows(User $user): bool
    {
        return $user->kind !== UserKind::HqStaff;
    }

    /** @return array<string, mixed> */
    protected function preview(Request $request, User $user): array
    {
        $in = self::input($request);
        $c = McpContacts::visible($user, $in['contact_id']);

        return ['action' => 'Start a deal', 'kind' => self::KINDS[$in['type']], 'client' => trim($c->first_name.' '.$c->last_name),
            'address' => self::address($in), 'price' => isset($in['price']) ? '$'.number_format((float) $in['price']) : 'not given yet'];
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        $in = self::input($request);
        $c = McpContacts::visible($user, $in['contact_id']);
        if ($c->practice) {
            throw ValidationException::withMessages(['contact_id' => 'Practice people cannot be put on a real deal. Choose a real client.']);
        }
        $agent = User::query()->findOrFail(DealAccess::actingFor($user));
        $deal = app(Deals::class)->create(['type' => $in['type'], 'street' => $in['street'], 'city' => $in['city'] ?? null, 'state_code' => $in['state_code'],
            'postal_code' => $in['postal_code'] ?? null, 'price_cents' => (int) round((float) ($in['price'] ?? 0) * 100)], $agent, $user, $c);

        return ['started' => ['deal_id' => $deal->ulid, 'kind' => self::KINDS[$in['type']], 'client' => trim($c->first_name.' '.$c->last_name),
            'address' => self::address($in), 'link' => url('/deals/'.$deal->ulid)]];
    }

    /** @return array<string, mixed> */
    private static function input(Request $request): array
    {
        $in = $request->validate(['contact_id' => ['required', 'string'], 'type' => ['required', 'in:buyer,listing,lease'], 'street' => ['required', 'string', 'max:160'],
            'city' => ['nullable', 'string', 'max:80'], 'state_code' => ['required', 'string', 'size:2'], 'postal_code' => ['nullable', 'string', 'max:10'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:1000000000']]);
        $in['state_code'] = strtoupper($in['state_code']);

        return $in;
    }

    /** @param array<string, mixed> $in */
    private static function address(array $in): string
    {
        return trim($in['street'].', '.trim(($in['city'] ?? '').' '.$in['state_code'].' '.($in['postal_code'] ?? '')), ', ');
    }
}
