<?php

declare(strict_types=1);

namespace Modules\Payouts;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Compensation\Models\Calculation;
use Modules\Core\Support\Connections;
use Modules\Ledger\ChartOfAccounts;
use Modules\Ledger\LedgerService;
use Modules\Transactions\Models\Deal;

/**
 * An agent's money: commission payable from deals whose money has arrived (in the ledger), commission
 * still on its way (deals closed or under contract without matched money), and the revenue share wallet.
 */
final class Balances
{
    /**
     * @return array{commission_cents: int, revenue_share_cents: int, available_cents: int, pending_cents: int, pending_deals: int, contract_cents: int, contract_deals: int}
     */
    public function for(User $user): array
    {
        $accounts = app(ChartOfAccounts::class);
        $accounts->seed();
        $ledger = app(LedgerService::class);
        $commission = $ledger->balance($accounts->subAccount('2000', 'user', $user->id, 'Commission payable — '.$user->first_name))->cents;
        $revenueShare = $ledger->balance($accounts->subAccount('2100', 'user', $user->id, 'Revenue share — '.$user->first_name))->cents;

        // QA (Lakshmi B053): "on its way" is closed deals waiting for title's payment; deals still under contract are
        // shown on their own, as they may not close.
        $pending = 0;
        $deals = 0;
        $contract = 0;
        $contractDeals = 0;
        $settled = DB::connection(Connections::cell())->table('pay_recognitions')->pluck('deal_id')->all();
        $receiving = DB::connection(Connections::cell())->table('pay_receipts')->pluck('deal_id')->map(fn ($v): int => (int) $v)->all(); // money already arriving
        foreach (Deal::query()->whereIn('status', ['under_contract', 'closed'])->whereNotIn('id', $settled)->whereNotNull('calculation_id')->where('agent_paid_outside', false)->get() as $deal) {
            $calc = Calculation::query()->find($deal->calculation_id);
            // QA 30 Dec (B201): when the cap moved after another deal closed, the deal's figures were redone; use the
            // redone ones (as "Deals on their way" and the deal page do), not the replaced calculation.
            if ($calc !== null && $calc->status === 'superseded') {
                $calc = Calculation::query()->where('deal_ref', $deal->ulid)->where('side', $calc->side)->whereIn('status', ['pending', 'final'])->orderByDesc('id')->first() ?? $calc;
            }
            foreach ((array) ($calc?->result['agents'] ?? []) as $row) {
                if ((int) $row['user_id'] === $user->id) {
                    if ($deal->status === 'closed' || in_array($deal->id, $receiving, true)) {
                        $pending += (int) $row['agent_net_cents'];
                        $deals++;
                    } else {
                        $contract += (int) $row['agent_net_cents'];
                        $contractDeals++;
                    }
                }
            }
        }

        // QA2: revenue share from a deal is paid once that deal's commission money has arrived.
        $waiting = self::revenueShareWaiting($user->id);

        return ['commission_cents' => $commission, 'revenue_share_cents' => $revenueShare - $waiting, 'available_cents' => $commission + $revenueShare - $waiting,
            'pending_cents' => $pending + $waiting, 'pending_deals' => $deals, 'contract_cents' => $contract, 'contract_deals' => $contractDeals];
    }

    /**
     * QA2: revenue share credited to someone from deals whose commission money hasn't arrived yet (it is paid once it
     * has). Deals where the agent was paid outside RightAlly count as arrived.
     */
    public static function revenueShareWaiting(int $userId): int
    {
        $db = DB::connection(Connections::cell());
        $funded = $db->table('tx_deals')->where(fn ($q) => $q->whereIn('id', $db->table('pay_recognitions')->select('deal_id'))->orWhere('agent_paid_outside', true))->pluck('ulid')->all();

        return max(0, (int) $db->table('rs_entries')->where('recipient_user_id', $userId)->whereNotNull('journal_id')->whereIn('kind', ['share', 'root', 'bonus'])
            ->whereNotIn('deal_ref', $funded)->sum('amount_cents'));
    }
}
