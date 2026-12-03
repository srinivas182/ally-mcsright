<?php

declare(strict_types=1);

namespace Modules\Ads\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Ads\Review\AdCheck;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;

/** AI-6: the Marketing check for the assistant: Fair Housing, the brokerage name, MLS facts, promises and financing terms. */
#[Description('Check the words of an ad, flyer, social post, email or sign before it goes out: Fair Housing wording, the brokerage name, facts that don\'t match the MLS listing, promises and financing terms, each with a fix. Give the text, what it is, and the MLS number if it is about a listing.')]
#[IsReadOnly]
final class MarketingCheckTool extends RightAllyTool
{
    protected string $name = 'marketing_check';

    public function schema(JsonSchema $schema): array
    {
        return [
            'text' => $schema->string()->description('The words to check')->required(),
            'kind' => $schema->string()->enum(array_keys(AdCheck::KINDS))->description('flyer, social, ad, email or sign'),
            'mls_number' => $schema->string()->description('The listing\'s MLS number, to check the facts'),
        ];
    }

    protected function allows(User $user): bool
    {
        return $user->kind !== UserKind::HqStaff;
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        $in = $request->validate(['text' => ['required', 'string', 'max:10000'], 'kind' => ['nullable', 'string'], 'mls_number' => ['nullable', 'string', 'max:30']]);
        $kind = isset(AdCheck::KINDS[(string) ($in['kind'] ?? '')]) ? (string) $in['kind'] : 'ad';
        $r = app(AdCheck::class)->run($in['text'], $kind, $in['mls_number'] ?? null);

        return ['ready' => $r['ready'], 'to_fix' => array_map(fn (array $f): array => ['how_serious' => $f['severity'], 'words' => $f['text'], 'why' => $f['why'], 'fix' => $f['fix']], $r['findings']),
            'fixed_version' => $r['fixed'], 'page' => url('/marketing-check')];
    }
}
