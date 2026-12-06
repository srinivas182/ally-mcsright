<?php

declare(strict_types=1);

namespace Modules\Forms\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Forms\Contracts\ContractCounter;
use Modules\Forms\Contracts\TexasResale;

/**
 * CA4 (Dec 2026): "Seller countered at 480, close February 5" by chat or voice. A counter packet is made from the
 * contract that was sent, with only the changed terms and a plain summary of the changes; it goes to the broker like
 * the contract (unless the brokerage has switched that off). Nothing is sent.
 */
#[Description('Make a counter-offer draft for a Texas buyer deal\'s contract from what the agent said changed (e.g. price, closing date, earnest money, option days). Only the terms the agent said; money in dollars, dates YYYY-MM-DD. Shows the changes first; nothing is sent.')]
final class CounterContract extends RightAllyTool
{
    protected string $name = 'counter_contract';

    protected bool $writes = true;

    public function schema(JsonSchema $schema): array
    {
        $fields = ['deal_id' => $schema->string()->description('The deal id')->required()];
        foreach (ContractCounter::KEYS as $key) {
            $q = collect(TexasResale::questions())->firstWhere('key', $key);
            $fields[$key] = $schema->string()->description('New: '.($q['ask'] ?? $key));
        }

        return $fields;
    }

    protected function allows(User $user): bool
    {
        return $user->kind !== UserKind::HqStaff;
    }

    /** @return array<mixed> */
    protected function preview(Request $request, User $user): array
    {
        $deal = ContractQuestions::deal((string) $request->get('deal_id', ''), $user);
        $lines = app(ContractCounter::class)->preview($deal, self::changes($request));

        return ['action' => 'Make a counter-offer draft', 'deal' => $deal->street, 'changes' => $lines, 'then' => 'A draft to check; nothing is sent.'];
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        $deal = ContractQuestions::deal((string) $request->get('deal_id', ''), $user);
        $ulid = app(ContractCounter::class)->counter($deal, self::changes($request), $user);

        return ['counter' => ['deal' => $deal->street, 'link' => url('/forms/packets/'.$ulid), 'next' => 'Open it, check it, then send it to your broker.']];
    }

    /** @return array<string, string> */
    private static function changes(Request $request): array
    {
        $out = [];
        foreach (ContractCounter::KEYS as $k) {
            $v = $request->get($k);
            if (is_scalar($v) && trim((string) $v) !== '') {
                $out[$k] = trim((string) $v);
            }
        }
        if ($out === []) {
            throw ValidationException::withMessages(['changes' => 'Say what changed in the counter-offer (price, closing date…).']);
        }

        return $out;
    }
}
