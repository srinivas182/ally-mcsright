<?php

declare(strict_types=1);

namespace Modules\Pricing\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Crm\Mcp\McpContacts;
use Modules\Pricing\Cmas;

/**
 * AI-11: a CMA from an address, the same as "New CMA": comparable homes chosen with reasons, the price range with its
 * confidence and a pricing summary written from the figures only. The agent reviews the comps and shares it from the
 * CMA page; nothing goes to the seller from here.
 */
#[Description('Make a CMA (comparative market analysis) for a home: give the street, city, two-letter state and ZIP, and beds, baths and square feet if known (optionally the contact id of the seller). Returns the price range, the most likely price, how confident it is, how many comps, a short pricing summary and a link to review and share it.')]
final class StartCma extends RightAllyTool
{
    protected string $name = 'start_cma';

    protected bool $writes = true;

    public function schema(JsonSchema $schema): array
    {
        return [
            'street' => $schema->string()->description('Street address')->required(),
            'city' => $schema->string()->description('City'),
            'state' => $schema->string()->description('Two-letter state, e.g. TX')->required(),
            'zip' => $schema->string()->description('5-digit ZIP')->required(),
            'beds' => $schema->integer()->description('Bedrooms'),
            'baths' => $schema->number()->description('Bathrooms (full)'),
            'sqft' => $schema->integer()->description('Living area in square feet'),
            'year_built' => $schema->integer()->description('Year built'),
            'contact_id' => $schema->string()->description('The seller\'s contact id from search_contacts (optional)'),
            'spanish' => $schema->boolean()->description('Write the summary in Spanish'),
        ];
    }

    protected function allows(User $user): bool
    {
        return $user->isKind(UserKind::Agent) || $user->isKind(UserKind::Owner);
    }

    /** @return array<string, mixed> */
    protected function preview(Request $request, User $user): array
    {
        $in = self::input($request, $user);

        return ['action' => 'Make a CMA', 'home' => trim($in['street'].', '.($in['city'] ?? '').' '.$in['state'].' '.$in['zip']),
            'then' => 'Comparable homes are chosen for you; you can change them on the CMA page before sharing it.'];
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        $cmas = app(Cmas::class);
        $cma = $cmas->create($user, self::input($request, $user));
        $r = (array) $cma->result;
        if ((int) ($r['likely_cents'] ?? 0) > 0) {
            $cmas->writeSummary($cma, $user);
        }
        $usd = fn (mixed $c): ?string => is_numeric($c) && (int) $c > 0 ? '$'.number_format(intdiv((int) $c, 100)) : null;

        return ['home' => $cma->title, 'low' => $usd($r['low_cents'] ?? null), 'likely' => $usd($r['likely_cents'] ?? null), 'high' => $usd($r['high_cents'] ?? null),
            'confidence' => $r['confidence'] ?? null, 'comps' => count((array) ($r['comps'] ?? [])), 'summary' => $cma->summary,
            'note' => (int) ($r['likely_cents'] ?? 0) > 0 ? null : 'No comparable homes found yet: add some on the CMA page.', 'link' => url('/pricing/cma/'.$cma->ulid)];
    }

    /** @return array<string, mixed> */
    private static function input(Request $request, User $user): array
    {
        $in = $request->validate(['street' => ['required', 'string', 'max:150'], 'city' => ['nullable', 'string', 'max:80'], 'state' => ['required', 'string', 'size:2'],
            'zip' => ['required', 'regex:/^\d{5}$/'], 'beds' => ['nullable', 'integer', 'min:0', 'max:20'], 'baths' => ['nullable', 'numeric', 'min:0', 'max:20'],
            'sqft' => ['nullable', 'integer', 'min:100', 'max:50000'], 'year_built' => ['nullable', 'integer', 'min:1700', 'max:2100'], 'contact_id' => ['nullable', 'string'], 'spanish' => ['nullable', 'boolean']]);
        $contact = isset($in['contact_id']) && $in['contact_id'] !== '' ? McpContacts::visible($user, (string) $in['contact_id']) : null;

        return ['street' => $in['street'], 'city' => $in['city'] ?? null, 'state' => strtoupper($in['state']), 'zip' => $in['zip'], 'beds' => $in['beds'] ?? null,
            'baths_full' => isset($in['baths']) ? (int) floor((float) $in['baths']) : null, 'sqft' => $in['sqft'] ?? null, 'year_built' => $in['year_built'] ?? null,
            'contact' => $contact?->ulid, 'lang' => ($in['spanish'] ?? false) ? 'es' : 'en'];
    }
}
