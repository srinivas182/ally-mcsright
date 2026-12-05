<?php

declare(strict_types=1);

namespace Modules\Forms\Contracts;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Support\Connections;
use Modules\Forms\Negotiations;
use Modules\Transactions\Models\Deal;
use stdClass;

/**
 * CA4 (Dec 2026): a counter-offer from the agent's words. The changed terms become the contract assistant's answers
 * and a counter packet (Negotiations) of the contract that was sent, changing only the fields bound to those terms.
 */
final class ContractCounter
{
    /** The terms a counter usually changes. */
    public const KEYS = ['price', 'closing_date', 'earnest_money', 'option_fee', 'option_days', 'seller_contribution', 'down_payment', 'loan_days', 'possession', 'warranty'];

    public function __construct(private readonly ContractInterview $interview, private readonly Negotiations $negotiations) {}

    /**
     * Plain lines of what would change ("Offer price: $470,000 → $480,000").
     *
     * @param  array<string, string>  $changes
     * @return list<string>
     */
    public function preview(Deal $deal, array $changes): array
    {
        $before = ContractInterview::answers($deal);
        $lines = [];
        foreach ($changes as $key => $value) {
            $q = collect(TexasResale::questions())->firstWhere('key', $key);
            if ($q === null) {
                continue;
            }
            $lines[] = $q['ask'].': '.(array_key_exists($key, $before) ? ContractInterview::shown($q, $before[$key]) : '—').' → '.$value;
        }

        return $lines;
    }

    /** @param array<string, string> $changes */
    public function counter(Deal $deal, array $changes, User $by): string
    {
        $source = DB::connection(Connections::cell())->table('form_packets')->where('deal_id', $deal->id)->where('contract', true)
            ->whereIn('status', ['sent', 'declined', 'completed'])->orderByDesc('round')->orderByDesc('id')->first();
        if (! $source instanceof stdClass) {
            throw ValidationException::withMessages(['deal_id' => 'There is no sent contract on this deal to counter yet.']);
        }
        foreach ($changes as $key => $value) {
            if (in_array($key, self::KEYS, true)) {
                $this->interview->answer($deal, $key, $value, false, $by);
                $deal->refresh();
            }
        }
        $values = ContractInterview::fieldValues($deal);
        $byForm = [];
        $db = DB::connection(Connections::cell());
        foreach ($db->table('form_packet_forms')->where('packet_id', $source->id)->get() as $f) {
            $fields = (array) json_decode((string) $db->table('form_templates')->where('id', $f->template_id)->value('fields'), true);
            foreach ($fields as $field) {
                $bind = is_array($field) ? (string) ($field['bind'] ?? '') : '';
                $changed = str_starts_with($bind, 'contract.') && (in_array(substr($bind, 9), array_keys($changes), true)
                    || (in_array($bind, ['contract.loan_amount', 'contract.cash_portion'], true) && array_intersect(array_keys($changes), ['price', 'down_payment']) !== []));
                if ($changed && isset($values[$bind])) {
                    $byForm[(int) $f->id][(string) $field['key']] = $values[$bind];
                }
            }
        }
        if ($byForm === []) {
            throw ValidationException::withMessages(['changes' => 'None of those terms are on the contract\'s forms. Change them on the counter-offer page instead.']);
        }
        $ulid = $this->negotiations->counter((string) $source->ulid, $byForm, $by);
        // A counter is a contract too: it goes to the broker first, like the first offer.
        $db->table('form_packets')->where('ulid', $ulid)->update(['contract' => true]);

        return $ulid;
    }
}
