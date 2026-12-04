<?php

declare(strict_types=1);

namespace Modules\ListIq\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;
use Modules\ListIq\Descriptions;
use Modules\ListIq\Models\Prep;
use Modules\ListIq\Preps;
use Modules\Transactions\DealAccess;
use Modules\Transactions\Models\Deal;

/**
 * AI-11: listing descriptions from the assistant, the same as on the List-IQ page: three drafts (warm, crisp, luxury)
 * within the MLS's limit and checked against the Fair Housing word list, from the facts and the agent's notes; a
 * Spanish version of the first on request. They are kept on the home's List-IQ page, where the agent picks and edits
 * one; nothing goes to the MLS from here.
 */
#[Description('Write listing descriptions (warm, crisp and luxury drafts, within the MLS limit, Fair Housing checked) from the agent\'s notes about the home. Give the listing\'s deal id, or the street address with city and state; beds, baths, square feet and year built if known; and notes on what is special or updated. Optionally a Spanish version.')]
final class WriteDescription extends RightAllyTool
{
    protected string $name = 'write_listing_description';

    protected bool $writes = true;

    public function schema(JsonSchema $schema): array
    {
        return [
            'deal_id' => $schema->string()->description('The listing\'s deal id from my_deals (or give the address)'),
            'street' => $schema->string()->description('Street address, when there is no deal'),
            'city' => $schema->string()->description('City'),
            'state' => $schema->string()->description('Two-letter state'),
            'beds' => $schema->integer()->description('Bedrooms'),
            'baths' => $schema->number()->description('Bathrooms'),
            'sqft' => $schema->integer()->description('Living area in square feet'),
            'year_built' => $schema->integer()->description('Year built'),
            'notes' => $schema->string()->description('What is special or updated about the home')->required(),
            'spanish' => $schema->boolean()->description('Also write a Spanish version of the first draft'),
        ];
    }

    protected function allows(User $user): bool
    {
        return $user->isKind(UserKind::Agent) || $user->isKind(UserKind::Owner);
    }

    /** @return array<string, mixed> */
    protected function preview(Request $request, User $user): array
    {
        [, $street] = self::input($request, $user);

        return ['action' => 'Write listing descriptions', 'home' => $street, 'then' => 'Three drafts are saved on the home\'s List-IQ page, where you pick and edit one.'];
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        [$in, , $deal] = self::input($request, $user);
        $preps = app(Preps::class);
        $prep = ($deal !== null ? Prep::query()->where('deal_id', $deal->id)->where('owner_user_id', $user->id)->latest('id')->first() : null)
            ?? $preps->create($user, ['deal' => $deal?->ulid] + $in);
        $prep->refresh(); // the database's defaults, e.g. the MLS character limit
        $preps->update($prep, ['facts' => [...(array) $prep->facts, ...array_filter(['beds' => $in['beds'] ?? null, 'baths' => $in['baths'] ?? null, 'sqft' => $in['sqft'] ?? null,
            'year_built' => $in['year_built'] ?? null], fn ($v): bool => $v !== null)]]);
        $prep->notes = mb_substr(trim((string) $in['notes']), 0, 2000);
        $prep->save();
        $descriptions = app(Descriptions::class);
        $descriptions->write($prep, $user);
        $prep->refresh();
        $es = null;
        $first = ($prep->descriptions ?? [])[0]['text'] ?? null;
        if (($in['spanish'] ?? false) && $first !== null) {
            $prep->description ??= $first;
            $prep->save();
            $descriptions->translate($prep, $user);
            $es = $prep->fresh()?->description_es;
        }

        return ['home' => $prep->street, 'limit' => $prep->remarks_limit.' characters', 'drafts' => $prep->descriptions, 'spanish' => $es, 'page' => url('/list-iq/'.$prep->ulid)];
    }

    /** @return array{0: array<string, mixed>, 1: string, 2: Deal|null} */
    private static function input(Request $request, User $user): array
    {
        $in = $request->validate(['deal_id' => ['nullable', 'string', 'size:26'], 'street' => ['nullable', 'string', 'max:150'], 'city' => ['nullable', 'string', 'max:80'],
            'state' => ['nullable', 'string', 'size:2'], 'beds' => ['nullable', 'integer'], 'baths' => ['nullable', 'numeric'], 'sqft' => ['nullable', 'integer'],
            'year_built' => ['nullable', 'integer'], 'notes' => ['required', 'string', 'min:10', 'max:2000'], 'spanish' => ['nullable', 'boolean']]);
        $deal = null;
        if (($in['deal_id'] ?? null) !== null) {
            $deal = Deal::query()->where('ulid', $in['deal_id'])->first();
            if ($deal === null || ! DealAccess::canSee($user, $deal)) {
                throw ValidationException::withMessages(['deal_id' => 'No deal with that id that you can see.']);
            }
        } elseif (trim((string) ($in['street'] ?? '')) === '') {
            throw ValidationException::withMessages(['street' => 'Give the listing\'s deal id or its street address.']);
        }

        return [$in, $deal !== null ? $deal->street : trim((string) $in['street'].', '.($in['city'] ?? '')), $deal];
    }
}
