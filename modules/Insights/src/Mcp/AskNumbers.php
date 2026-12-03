<?php

declare(strict_types=1);

namespace Modules\Insights\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Insights\AskYourNumbers;

/** AI-6: "Ask your numbers" for the assistant: the same report, limited to what this person's role may see. */
#[Description('Ask the brokerage\'s numbers in plain words, e.g. "which agents closed the most volume this year?" or "how many leads came from Zillow last month?". Answers with the first rows of the report, only what this person\'s role may see, and a link to the full report.')]
#[IsReadOnly]
final class AskNumbers extends RightAllyTool
{
    protected string $name = 'ask_numbers';

    public function schema(JsonSchema $schema): array
    {
        return ['question' => $schema->string()->description('The question, in plain words')->required()];
    }

    protected function allows(User $user): bool
    {
        return $user->kind !== UserKind::HqStaff;
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        $q = (string) $request->validate(['question' => ['required', 'string', 'min:3', 'max:500']])['question'];
        $r = app(AskYourNumbers::class)->ask($q, $user)
            ?? throw ValidationException::withMessages(['question' => 'I couldn\'t turn that into a report. Try naming deals, contacts, leads or agents, and a time.']);
        $cols = array_column($r['result']['columns'], 'label', 'key');
        $rows = array_map(fn (array $row): array => array_combine(array_map(fn ($k): string => (string) ($cols[$k] ?? $k), array_keys($row)), array_values($row)),
            array_slice($r['result']['rows'], 0, 15));

        return ['intro' => $r['intro'], 'total' => $r['result']['total'], 'groups' => $r['result']['groups'] !== null ? array_slice($r['result']['groups'], 0, 15) : null,
            'rows' => $rows, 'hidden_columns' => $r['result']['hidden'], 'link' => url('/insights/reports')];
    }
}
