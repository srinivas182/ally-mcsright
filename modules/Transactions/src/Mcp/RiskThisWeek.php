<?php

declare(strict_types=1);

namespace Modules\Transactions\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Transactions\DealAccess;
use Modules\Transactions\Risk\RiskRegister;

/** AI-6: the broker's risk register for the assistant ("who is at risk this week and why"); brokers and reviewers only. */
#[Description('The brokerage\'s open risks: missing documents, broken brokerage rules, missed dates, license and E&O lapses, wire-fraud flags and late reviews, with the deal, the agent and the date. For brokers and file reviewers.')]
#[IsReadOnly]
final class RiskThisWeek extends RightAllyTool
{
    protected string $name = 'risk_register';

    public function schema(JsonSchema $schema): array
    {
        return ['level' => $schema->string()->enum(['high', 'all'])->description('Only high risks, or all')];
    }

    protected function allows(User $user): bool
    {
        return $user->kind !== UserKind::HqStaff && DealAccess::reviewer($user);
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        $all = RiskRegister::all();
        $risks = $request->get('level') === 'all' ? $all : array_values(array_filter($all, fn (array $r): bool => $r['level'] === 'high'));

        return ['open' => count($all), 'shown' => array_map(fn (array $r): array => ['how_serious' => $r['level'], 'what' => $r['title'], 'kind' => $r['category'],
            'deal' => $r['street'], 'agent' => $r['owner'], 'due' => $r['due'], 'link' => url($r['link'])], array_slice($risks, 0, 25)), 'page' => url('/deals/risk')];
    }
}
