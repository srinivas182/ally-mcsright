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
use Modules\Forms\Contracts\ContractInterview;
use Modules\Transactions\DealAccess;
use Modules\Transactions\Models\Deal;

/**
 * CA2 (Dec 2026): where a deal's contract stands, for the assistant: the next question to ask (in plain words, with
 * its choices), what is answered, what looks wrong, and which TREC forms are needed. The assistant asks the agent one
 * question at a time and saves the answers with contract_answers.
 */
#[Description('The contract assistant for a Texas, Florida, Illinois or Mississippi deal (a buyer\'s offer on the state\'s forms: TREC in Texas, the brokerage\'s uploaded association forms elsewhere; or a listing agreement or lease on the brokerage\'s own forms): the next question to ask the agent (ask it in these plain words, one at a time), the answers so far, warnings and the forms needed. Use with contract_answers. Never suggest amounts to offer or pay, and never write legal wording.')]
final class ContractQuestions extends RightAllyTool
{
    protected string $name = 'contract_questions';

    public function schema(JsonSchema $schema): array
    {
        return ['deal_id' => $schema->string()->description('The deal id (from start_deal or my_deals)')->required()];
    }

    protected function allows(User $user): bool
    {
        return $user->kind !== UserKind::HqStaff;
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        $deal = self::deal((string) $request->get('deal_id', ''), $user);

        return self::status($deal);
    }

    /** @return array<string, mixed> */
    public static function status(Deal $deal): array
    {
        $interview = app(ContractInterview::class);
        $state = $interview->state($deal);
        $summary = $interview->summary($deal);
        $next = collect($state['questions'])->firstWhere('key', $state['next']);

        return [
            'deal' => $deal->street,
            'contract' => $state['name'],
            'next_question' => $next !== null && in_array($next['key'], ContractInterview::set($deal)::PAGE_ONLY, true)
                ? ['ask' => $next['ask'], 'note' => 'The agent types this on the contract page; do not ask for it here.']
                : ($next !== null ? array_filter(['key' => $next['key'], 'ask' => $next['ask'], 'help' => $next['help'], 'choices' => $next['options'] ?? null,
                    'what_rightally_has' => $next['suggestion'] ?? null, 'can_skip' => true]) : null),
            'answered' => array_map(fn (array $l): string => $l['label'].': '.$l['value'], $summary['lines']),
            'left_for_later' => collect($state['questions'])->where('later', true)->pluck('ask')->values()->all(),
            'warnings' => $summary['warnings'],
            'forms' => array_map(fn (array $f): string => $f['name'].($f['template'] === null ? ' (not in the library yet)' : ''), $summary['forms']),
            'done' => $state['done'],
            'page' => url('/forms/deals/'.$deal->ulid.'/contract'),
        ];
    }

    public static function deal(string $ulid, User $user): Deal
    {
        $deal = Deal::query()->where('ulid', $ulid)->first();
        if ($deal === null || ! DealAccess::canSee($user, $deal)) {
            throw ValidationException::withMessages(['deal_id' => 'No deal with that id that you can see.']);
        }
        if (! ContractInterview::supports($deal)) {
            throw ValidationException::withMessages(['deal_id' => 'The contract assistant writes buyer offers, listing agreements and leases in Texas, Florida, Illinois and Mississippi, for now.']);
        }

        return $deal;
    }
}
