<?php

declare(strict_types=1);

namespace Modules\Forms\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Forms\Contracts\ContractInterview;

/**
 * CA2 (Dec 2026): when the questions are answered, makes the contract packet from the brokerage's TREC forms, filled
 * from the answers. A draft only: the agent checks it, and it goes to the broker before the client.
 */
#[Description('Make the contract (filled from the contract answers: TREC forms for a Texas buyer offer, the brokerage\'s uploaded association forms for a Florida, Illinois or Mississippi offer, the brokerage\'s own forms for a listing or lease) once contract_questions says it is done. Only a draft: nothing is sent; the agent checks it and the broker approves it before it goes to the client.')]
final class PrepareContract extends RightAllyTool
{
    protected string $name = 'prepare_contract';

    protected bool $writes = true;

    public function schema(JsonSchema $schema): array
    {
        return ['deal_id' => $schema->string()->description('The deal id')->required()];
    }

    protected function allows(User $user): bool
    {
        return $user->kind !== UserKind::HqStaff;
    }

    /** @return array<mixed> */
    protected function preview(Request $request, User $user): array
    {
        $deal = ContractQuestions::deal((string) $request->get('deal_id', ''), $user);
        $summary = app(ContractInterview::class)->summary($deal);

        return ['action' => 'Prepare the contract', 'deal' => $deal->street, 'forms' => array_column($summary['forms'], 'name'), 'warnings' => $summary['warnings'],
            'then' => 'A draft to check. Nothing is sent.'];
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        $deal = ContractQuestions::deal((string) $request->get('deal_id', ''), $user);
        $packet = app(ContractInterview::class)->prepare($deal, $user);

        return ['prepared' => ['deal' => $deal->street, 'link' => url('/forms/packets/'.$packet), 'next' => 'Open it, check every page, then send it to your broker.']];
    }
}
