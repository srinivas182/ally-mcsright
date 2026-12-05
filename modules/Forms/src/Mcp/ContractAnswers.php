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
use Modules\Forms\Contracts\TexasResale;

/**
 * CA2 (Dec 2026): saves the agent's answers to the contract questions, from a typed message or a voice note ("John
 * Smith, 470 thousand, conventional, 20% down, 5,000 earnest, close January 30"). The preview reads back exactly what
 * was understood, in plain words, before anything is saved; then the next question is returned.
 */
#[Description('Save the agent\'s answers to a Texas buyer deal\'s contract questions, from what they typed or said (one answer, or many from a voice note). Only facts the agent said: never guess or suggest amounts. Money in dollars (e.g. 5000), dates as YYYY-MM-DD, days as a number, yes/no as yes or no, choices as their key. Use "later" for questions the agent doesn\'t know yet. Shows what was understood first; then returns the next question to ask.')]
final class ContractAnswers extends RightAllyTool
{
    protected string $name = 'contract_answers';

    protected bool $writes = true;

    public function schema(JsonSchema $schema): array
    {
        $fields = ['deal_id' => $schema->string()->description('The deal id')->required()];
        foreach (TexasResale::questions() as $q) {
            $choices = isset($q['options']) ? ' One of: '.implode(', ', array_map(fn (string $k, string $v): string => "{$k} ({$v})", array_keys($q['options']), $q['options'])).'.' : '';
            $fields[$q['key']] = $schema->string()->description($q['ask'].'.'.$choices);
        }
        $fields['later'] = $schema->array()->items($schema->string())->description('Question keys the agent doesn\'t know yet');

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
        [$given, $later] = self::given($request);
        $lines = [];
        foreach (TexasResale::questions() as $q) {
            if (array_key_exists($q['key'], $given)) {
                $lines[] = $q['ask'].': '.(isset($q['options'][$given[$q['key']]]) ? $q['options'][$given[$q['key']]] : $given[$q['key']]);
            } elseif (in_array($q['key'], $later, true)) {
                $lines[] = $q['ask'].': later';
            }
        }

        return ['action' => 'Save contract answers', 'deal' => $deal->street, 'understood' => $lines, 'then' => 'Nothing is sent. You can change any answer on the summary.'];
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        $deal = ContractQuestions::deal((string) $request->get('deal_id', ''), $user);
        [$given, $later] = self::given($request);
        if ($given === [] && $later === []) {
            throw ValidationException::withMessages(['answers' => 'No answers to save. Ask the next question.']);
        }
        $interview = app(ContractInterview::class);
        $problems = [];
        // In question order, so a loan answer is known before the loan questions.
        foreach (TexasResale::questions() as $q) {
            try {
                if (array_key_exists($q['key'], $given)) {
                    $interview->answer($deal, $q['key'], $given[$q['key']], false, $user);
                } elseif (in_array($q['key'], $later, true)) {
                    $interview->answer($deal, $q['key'], null, true, $user);
                }
            } catch (ValidationException $e) {
                $problems[] = $q['ask'].': '.collect($e->errors())->flatten()->first();
            }
            $deal->refresh();
        }

        return ['saved' => count($given) + count($later) - count($problems), 'please_check' => $problems] + ContractQuestions::status($deal);
    }

    /** @return array{0: array<string, string>, 1: list<string>} */
    private static function given(Request $request): array
    {
        $keys = array_column(TexasResale::questions(), 'key');
        $given = [];
        foreach ($keys as $k) {
            $v = $request->get($k);
            if (is_scalar($v) && trim((string) $v) !== '') {
                $given[$k] = trim((string) $v);
            }
        }
        $later = array_values(array_intersect(array_map('strval', array_filter((array) $request->get('later', []), 'is_scalar')), $keys));

        return [$given, $later];
    }
}
