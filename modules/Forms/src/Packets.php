<?php

declare(strict_types=1);

namespace Modules\Forms;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Support\Connections;
use Modules\Core\Support\Phone;
use Modules\Core\Tenancy\TenantContext;
use Modules\Crm\Models\Contact;
use Modules\Forms\Contracts\BrokerReview;
use Modules\Forms\Contracts\ContractInterview;
use Modules\Forms\Library\FieldMapper;
use Modules\Sites\Models\Site;
use Modules\Transactions\Models\Deal;

/**
 * Packets (specs/forms/01): one or more forms on a deal, auto-filled from the deal, with the people who will
 * sign. The pre-send check (addition 1) lists everything that would stop a clean signing.
 */
final class Packets
{
    /** Bindings that hold the closing date on a contract (it may not go out blank). */
    private const CLOSING_BINDS = ['contract.closing_date', 'contract.closing_month_day', 'contract.closing_year', 'deal.closing_date'];

    public function __construct(private readonly TenantContext $tenants, private readonly Templates $templates) {}

    /**
     * @param  list<string>  $templateUlids  (a list, in order)
     */
    public function create(Deal $deal, string $title, array $templateUlids, User $by): string
    {
        $this->canWork($deal, $by);
        if ($templateUlids === []) {
            throw ValidationException::withMessages(['templates' => 'Choose at least one form.']);
        }
        $db = DB::connection(Connections::cell());
        $ulid = (string) Str::ulid();
        $db->transaction(function () use ($db, $deal, $title, $templateUlids, $by, $ulid): void {
            $id = $db->table('form_packets')->insertGetId(['ulid' => $ulid, 'tenant_id' => $this->tenants->id(), 'deal_id' => $deal->id,
                'title' => mb_substr(trim($title) !== '' ? trim($title) : 'Forms for '.$deal->street, 0, 160), 'status' => 'draft', 'created_by' => $by->id,
                'created_at' => now(), 'updated_at' => now()]);
            foreach ($templateUlids as $i => $t) {
                $template = $this->templates->find($t) ?? throw ValidationException::withMessages(['templates' => 'A chosen form no longer exists.']);
                $db->table('form_packet_forms')->insert(['tenant_id' => $this->tenants->id(), 'packet_id' => $id, 'template_id' => $template['id'],
                    'template_version' => $template['version'], 'values' => json_encode($this->autofill($deal, $template['fields'])), 'sort' => $i]);
            }
            // QA 21 Dec (Lakshmi B123): only people with a box to sign or initial on these forms are asked to sign (the
            // buyer's agent had no box on TREC 20-19, yet the seller waited for her).
            $roles = [];
            foreach ($templateUlids as $t) {
                foreach ((array) ($this->templates->find($t)['fields'] ?? []) as $f) {
                    if (in_array($f['type'] ?? null, Templates::SIGNER_FIELDS, true) && is_string($f['role'] ?? null)) {
                        $roles[$f['role']] = true;
                    }
                }
            }
            $signers = array_values(array_filter($this->suggestedSigners($deal), fn (array $s): bool => $roles === [] || isset($roles[$s['role']])));
            foreach ($signers as $order => $s) {
                $db->table('form_signers')->insert(['ulid' => (string) Str::ulid(), 'tenant_id' => $this->tenants->id(), 'packet_id' => $id] + $s
                    + ['sign_order' => $order + 1, 'created_at' => now(), 'updated_at' => now()]);
            }
        });
        app(AuditLogger::class)->record('forms.packet.created', $deal, metadata: ['packet' => $ulid, 'forms' => count($templateUlids)], label: $deal->street);

        return $ulid;
    }

    /**
     * @param  array<string, string>  $values  field key => value, for one form in the packet
     */
    public function setValues(string $packetUlid, int $formId, array $values, User $by): void
    {
        [$packet, $deal] = $this->packet($packetUlid, $by);
        if ($packet->status !== 'draft') {
            throw ValidationException::withMessages(['packet' => 'Values can only change before sending.']);
        }
        $db = DB::connection(Connections::cell());
        $form = $db->table('form_packet_forms')->where('id', $formId)->where('packet_id', $packet->id)->first()
            ?? throw ValidationException::withMessages(['form' => 'Form not in this packet.']);
        $fields = collect($this->fieldsFor((int) $form->template_id))->keyBy('key');
        $current = (array) json_decode((string) $form->values, true);
        foreach ($values as $key => $value) {
            $field = $fields->get($key);
            if ($field === null || in_array($field['type'], Templates::SIGNER_FIELDS, true)) {
                continue;
            }
            Guard::noWiringInstructions((string) $value, 'values.'.$key);
            $current[$key] = mb_substr((string) $value, 0, 2000);
        }
        $db->table('form_packet_forms')->where('id', $formId)->update(['values' => json_encode($current)]);
    }

    /**
     * @param  list<array{role: string, name: string, email: string, phone?: string|null, sign_order: int, met_in_person?: bool|null}>  $signers
     */
    public function setSigners(string $packetUlid, array $signers, User $by): void
    {
        [$packet] = $this->packet($packetUlid, $by);
        if ($packet->status !== 'draft') {
            throw ValidationException::withMessages(['packet' => 'Signers can only change before sending.']);
        }
        $db = DB::connection(Connections::cell());
        $db->transaction(function () use ($db, $packet, $signers): void {
            $db->table('form_signers')->where('packet_id', $packet->id)->delete();
            foreach ($signers as $s) {
                if (trim($s['role']) === '' || trim($s['name']) === '' || ! filter_var($s['email'], FILTER_VALIDATE_EMAIL)) {
                    throw ValidationException::withMessages(['signers' => 'Each signer needs a role, a name and an email address.']);
                }
                $db->table('form_signers')->insert(['ulid' => (string) Str::ulid(), 'tenant_id' => $this->tenants->id(), 'packet_id' => $packet->id,
                    'role' => mb_substr(trim($s['role']), 0, 30), 'name' => mb_substr(trim($s['name']), 0, 160), 'email' => mb_strtolower(trim($s['email'])),
                    'phone' => $s['phone'] ?? null, 'sign_order' => max(1, $s['sign_order']),
                    'met_in_person' => isset($s['met_in_person']) ? (bool) $s['met_in_person'] : null, 'created_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    /** QA 19 Dec (B019, B097): a signer role in plain words ("buyer2" → "the second buyer"). */
    public static function roleLabel(string $role): string
    {
        $n = preg_match('/(\d+)$/', $role, $m) === 1 ? (int) $m[1] : 1;
        $who = (string) preg_replace('/\d+$/', '', $role);
        $base = match ($who) {
            'buyer' => 'buyer', 'seller' => 'seller', 'buyer_agent' => 'buyer\'s agent', 'listing_agent' => 'listing agent', 'broker' => 'broker',
            'tenant' => 'tenant', 'landlord' => 'landlord', default => str_replace('_', ' ', $who),
        };

        return 'the '.($n === 2 ? 'second ' : '').$base;
    }

    /**
     * Pre-send check (addition 1): everything that would stop a clean signing.
     *
     * @return list<string>
     */
    public function check(string $packetUlid, User $by): array
    {
        [$packet] = $this->packet($packetUlid, $by);
        $db = DB::connection(Connections::cell());
        $roles = $db->table('form_signers')->where('packet_id', $packet->id)->pluck('role')->all();
        $problems = [];
        $missing = []; // role => one line, however many boxes are theirs (QA 18 Dec BUG-029: 18 lines became one)
        if ($roles === []) {
            $problems[] = 'Nobody is set to sign.';
        }
        foreach ($db->table('form_packet_forms')->where('packet_id', $packet->id)->orderBy('sort')->get() as $form) {
            $name = (string) $db->table('form_templates')->where('id', $form->template_id)->value('name');
            $values = (array) json_decode((string) $form->values, true);
            $fields = $this->fieldsFor((int) $form->template_id);
            if (! collect($fields)->contains(fn ($f) => $f['type'] === 'signature')) {
                $problems[] = "{$name}: has no signature field.";
            }
            foreach ($fields as $f) {
                if (in_array($f['type'], Templates::SIGNER_FIELDS, true)) {
                    if (($f['optional'] ?? false) && ! in_array($f['role'], $roles, true)) {
                        continue; // QA 18 Dec (BUG-029): a second buyer's or seller's box, only when they sign
                    }
                    if (! in_array($f['role'], $roles, true)) {
                        $who = (string) preg_replace('/\d+$/', '', (string) $f['role']);
                        $missing[$f['role']] = in_array($who, ['buyer', 'seller'], true)
                            ? 'Add the '.$who.' under Who signs (their email, or their agent\'s), so they can sign and initial.'
                            : ($f['role'] === FieldMapper::UNASSIGNED
                                ? "{$name}: the box \"{$f['label']}\" has no signer yet. Your broker sets who signs it once, under Forms › Templates (open the form, choose who signs that box)."
                                : "{$name}: {$f['label']} is for ".self::roleLabel((string) $f['role']).', who is not signing yet. Add them under Who signs.');
                    }
                } elseif ($f['required'] && trim((string) ($values[$f['key']] ?? '')) === '') {
                    $problems[] = "{$name}: {$f['label']} is required but empty.";
                } elseif ((bool) ($packet->contract ?? false) && in_array($f['bind'] ?? null, self::CLOSING_BINDS, true) && trim((string) ($values[$f['key']] ?? '')) === '') {
                    // QA 21 Dec (Lakshmi B115, TX-16): "I don't know yet" leaves the closing date blank; it must be filled in
                    // before the broker approves or the client signs.
                    $problems[] = "{$name}: the closing date is empty. Fill it in on this page before sending.";
                }
            }
            foreach ($values as $key => $value) {
                try {
                    Guard::noWiringInstructions((string) $value, $key);
                } catch (ValidationException) {
                    $problems[] = "{$name}: {$key} contains bank details; forms never carry wiring instructions.";
                }
            }
        }

        if ($packet->status === 'draft') {
            foreach (self::outdated((int) $packet->id) as $o) {
                $problems[] = "{$o['name']}: a newer edition ({$o['edition']}) is out. Switch to it before sending.";
            }
        }
        if ($packet->status === 'draft' && ($identity = app(Identity\IdentityChecks::class)->sendProblem((int) $packet->id)) !== null) {
            $problems[] = $identity;
        }
        if ($packet->status === 'draft' && ($clauses = ClauseCheck::sendProblem($packet)) !== null) {
            $problems[] = $clauses;
        }
        // CA3: a contract from the contract assistant goes to the broker before the client.
        if ($packet->status === 'draft' && ($broker = BrokerReview::sendProblem($packet)) !== null) {
            $problems[] = $broker;
        }

        return array_values(array_unique([...array_values($missing), ...$problems]));
    }

    /** The filled PDF of one form in the packet (values only; signatures come with signing). */
    public function preview(string $packetUlid, int $formId, User $by): string
    {
        [$packet] = $this->packet($packetUlid, $by);
        $db = DB::connection(Connections::cell());
        $form = $db->table('form_packet_forms')->where('id', $formId)->where('packet_id', $packet->id)->first()
            ?? throw ValidationException::withMessages(['form' => 'Form not in this packet.']);
        $path = (string) $db->table('form_templates')->where('id', $form->template_id)->value('path');
        $values = (array) json_decode((string) $form->values, true);
        $stamps = [];
        foreach ($this->fieldsFor((int) $form->template_id) as $f) {
            if (in_array($f['type'], Templates::SIGNER_FIELDS, true)) {
                continue;
            }
            $v = (string) ($values[$f['key']] ?? '');
            $stamps[] = ['page' => (int) $f['page'], 'x' => (float) $f['x'], 'y' => (float) $f['y'], 'w' => (float) $f['w'], 'h' => (float) $f['h'],
                'text' => $f['type'] === 'checkbox' ? ($v !== '' && $v !== '0' ? 'X' : '') : $v];
        }

        return Pdf::fill((string) Storage::disk('local')->get($path), $stamps);
    }

    /**
     * Auto-fill (parity): values for bound fields from the deal, its parties, its agent and the brokerage.
     *
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, string>
     */
    public function autofill(Deal $deal, array $fields): array
    {
        $parties = DB::connection(Connections::cell())->table('tx_parties')->where('deal_id', $deal->id)->orderBy('id')->get();
        $agent = User::query()->find($deal->agent_user_id);
        $money = fn (?int $c): string => $c === null ? '' : '$'.number_format($c / 100, 2);
        $date = fn ($d): string => $d === null ? '' : CarbonImmutable::parse((string) $d)->format('m/d/Y');
        $data = [
            'deal.street' => (string) $deal->street, 'deal.city' => (string) $deal->city, 'deal.state' => (string) $deal->state_code, 'deal.postal_code' => (string) ($deal->postal_code ?? ''),
            'deal.address' => trim("{$deal->street}, {$deal->city}, {$deal->state_code} ".($deal->postal_code ?? '')), 'deal.mls' => (string) ($deal->mls_number ?? ''),
            'deal.price' => $money($deal->price_cents), 'deal.contract_date' => $date($deal->contract_date), 'deal.closing_date' => $date($deal->closing_date),
            'agent.name' => (string) ($agent->name ?? ''), 'agent.email' => (string) ($agent->email ?? ''), 'agent.phone' => Phone::format($agent->phone ?? null), // QA 21 Dec (B110): (713) 555-0172, not +17135550172
            'brokerage.name' => (string) $this->tenants->current()->name, 'today' => CarbonImmutable::today()->format('m/d/Y'),
        ];
        // CA1: the contract assistant's answers (earnest money, option fee, dates…) for fields bound to "contract.…".
        $data += ContractInterview::fieldValues($deal);
        // QA 16 Dec (Lakshmi B018): on a contract, the answers given to the contract assistant are what the form shows:
        // the offer price and closing date, and the buyer and seller names when they are not on the deal as people.
        foreach (['deal.price' => 'contract.price', 'deal.closing_date' => 'contract.closing_date'] as $field => $answer) {
            if (($data[$answer] ?? '') !== '') {
                $data[$field] = $data[$answer];
            }
        }
        // QA 28 Dec (#34, #35): the agent's phone (their own, else the office's) and license, the firm's address and
        // license, and paragraph 21's notices from the people on the deal.
        $office = Site::query()->where('kind', 'brokerage')->first();
        $info = (array) ($office->info ?? []);
        if ($data['agent.phone'] === '') {
            $data['agent.phone'] = Phone::format((string) ($info['phone'] ?? ''));
        }
        $db = DB::connection(Connections::cell());
        $data['agent.licence'] = $agent !== null ? (string) ($db->table('roster_credentials')->where('user_id', $agent->id)->where('kind', 'licence')->where('status', 'current')
            ->orderByRaw('case when state_code = ? then 0 else 1 end', [strtoupper((string) $deal->state_code)])->value('number') ?? '') : '';
        $data['brokerage.licence'] = (string) ($info['licence'] ?? '') ?: (string) ($db->table('brokerage_licences')->where('state', strtoupper((string) $deal->state_code))->orderBy('id')->value('number') ?? '');
        // QA 28 Dec: no street means no address to give ("Address: TX" helps nobody); the box stays for the agent.
        $data['brokerage.address'] = trim((string) ($info['street'] ?? '')) === '' ? '' : trim(implode(', ', array_filter([(string) ($info['street'] ?? ''), (string) ($info['city'] ?? ''),
            trim(((string) ($info['state'] ?? '')).' '.((string) ($info['zip'] ?? '')))])));
        $contact = $deal->contact_id !== null ? Contact::query()->find($deal->contact_id) : null;
        foreach (['buyer' => $deal->type !== 'listing', 'seller' => $deal->type === 'listing'] as $role => $client) {
            $first = $parties->where('role', $role)->first();
            $email = (string) ($first->email ?? '') ?: ($client && $contact !== null ? (string) ($contact->primary_email ?? '') : '');
            $phone = (string) ($first->phone ?? '') ?: ($client && $contact !== null ? (string) ($contact->primary_phone ?? '') : '');
            $address = $client && $contact !== null ? trim(implode(', ', array_filter([(string) ($contact->address_line1 ?? ''), (string) ($contact->city ?? ''),
                trim(((string) ($contact->state ?? '')).' '.((string) ($contact->zip ?? '')))]))) : '';
            $data["notice.{$role}.email"] = $email;
            $data["notice.{$role}.phone"] = Phone::format($phone);
            $data["notice.{$role}.address"] = $address;
            $ours = $client;
            $data["notice.{$role}_agent.email"] = $ours ? $data['agent.email'] : '';
            $data["notice.{$role}_agent.phone"] = $ours ? $data['agent.phone'] : '';
            $data["notice.{$role}_agent.address"] = $ours ? $data['brokerage.address'] : '';
        }
        // Each side's firm only for the side we act for ("Other broker firm" on a buyer deal; never both).
        $data['brokerage.listing_firm'] = $deal->type === 'listing' ? $data['brokerage.name'] : '';
        $data['brokerage.buyer_firm'] = $deal->type === 'listing' ? '' : $data['brokerage.name'];
        // QA 18 Dec (BUG-030): the agent's name, email and phone on their own side of TREC's broker information only.
        foreach (['seller' => $deal->type === 'listing', 'buyer' => $deal->type !== 'listing'] as $side => $ours) {
            foreach (['name', 'email', 'phone', 'licence'] as $k) {
                $data["side.{$side}.agent_{$k}"] = $ours ? $data['agent.'.$k] : '';
            }
            $data["side.{$side}.firm_address"] = $ours ? $data['brokerage.address'] : '';
            $data["side.{$side}.firm_licence"] = $ours ? $data['brokerage.licence'] : '';
        }
        foreach (['buyer', 'seller'] as $role) {
            $people = $parties->where('role', $role)->values();
            $data["{$role}.names"] = $people->pluck('name')->implode(' and ') ?: (string) ($data["contract.{$role}s"] ?? '');
            foreach ($people as $i => $p) {
                $data["{$role}.".($i + 1).'.name'] = (string) $p->name;
                $data["{$role}.".($i + 1).'.email'] = (string) ($p->email ?? '');
            }
        }
        $values = [];
        foreach ($fields as $f) {
            if (! in_array($f['type'], Templates::SIGNER_FIELDS, true) && ($f['bind'] ?? null) !== null && isset($data[$f['bind']])) {
                $values[$f['key']] = $data[$f['bind']];
            }
        }

        return self::flowSpecialTerms($fields, $values);
    }

    /**
     * QA 21 Dec (Lakshmi B111): the special terms run over the form's lines by how much each line really holds. TREC's
     * first line is a short blank after "…party's attorney.)", so a fixed 95 characters ran off the page and words were
     * lost. Words go onto each line while they fit its width (at the size the PDF prints them); the last line takes the
     * rest, and the PDF makes its letters smaller if it must, so nothing is ever cut off.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, string>  $values
     * @return array<string, string>
     */
    public static function flowSpecialTerms(array $fields, array $values): array
    {
        $lines = [];
        foreach ($fields as $f) {
            if (preg_match('/^contract\.special_(\d)$/', (string) ($f['bind'] ?? ''), $m) === 1 && isset($values[$f['key']])) {
                $lines[(int) $m[1]] = $f;
            }
        }
        if (count($lines) < 2) {
            return $values;
        }
        ksort($lines);
        $words = preg_split('/\s+/', trim(implode(' ', array_map(fn (array $f): string => (string) $values[$f['key']], $lines)))) ?: [];
        $words = array_values(array_filter($words, fn (string $w): bool => $w !== ''));
        $last = array_key_last($lines);
        foreach ($lines as $n => $f) {
            $line = '';
            while ($words !== [] && ($n === $last || Pdf::fits(trim($line.' '.$words[0]), (float) $f['w'], (float) $f['h']))) {
                $line = trim($line.' '.array_shift($words));
            }
            $values[$f['key']] = $line;
        }

        return $values;
    }

    /**
     * Forms in this packet whose template has been replaced by a newer edition.
     *
     * @return list<array{form_id: int, name: string, edition: string, newest_id: int}>
     */
    public static function outdated(int $packetId): array
    {
        $db = DB::connection(Connections::cell());
        $out = [];
        foreach ($db->table('form_packet_forms')->where('packet_id', $packetId)->get() as $f) {
            $t = $db->table('form_templates')->where('id', $f->template_id)->first();
            if ($t === null || $t->superseded_by === null) {
                continue;
            }
            $newest = $t;
            for ($i = 0; $i < 20 && $newest->superseded_by !== null; $i++) {
                $newest = $db->table('form_templates')->where('id', $newest->superseded_by)->first() ?? $newest;
            }
            $out[] = ['form_id' => (int) $f->id, 'name' => (string) $t->name, 'edition' => (string) ($newest->edition ?? 'new'), 'newest_id' => (int) $newest->id];
        }

        return $out;
    }

    /** Switches a draft's forms to their newest editions, keeping filled-in values whose fields still exist. */
    public function useNewestEditions(string $packetUlid, User $by): int
    {
        [$packet, $deal] = $this->packet($packetUlid, $by);
        if ($packet->status !== 'draft') {
            throw ValidationException::withMessages(['packet' => 'Only a draft can change editions; a sent packet keeps the edition it was sent with.']);
        }
        $db = DB::connection(Connections::cell());
        $outdated = self::outdated((int) $packet->id);
        foreach ($outdated as $o) {
            $form = $db->table('form_packet_forms')->where('id', $o['form_id'])->first();
            $template = $db->table('form_templates')->where('id', $o['newest_id'])->first();
            if ($form === null || $template === null) {
                continue;
            }
            $fields = $this->fieldsFor((int) $template->id);
            $keys = array_column($fields, 'key');
            $values = array_intersect_key((array) json_decode((string) $form->values, true), array_flip($keys));
            $values += $this->autofill($deal, $fields);
            $db->table('form_packet_forms')->where('id', $form->id)->update(['template_id' => $template->id, 'template_version' => $template->version, 'values' => json_encode($values)]);
        }

        return count($outdated);
    }

    /** @return list<string> the bindings forms can use */
    public static function bindings(): array
    {
        return ['deal.street', 'deal.city', 'deal.state', 'deal.postal_code', 'deal.address', 'deal.mls', 'deal.price', 'deal.contract_date', 'deal.closing_date',
            'agent.name', 'agent.email', 'agent.phone', 'brokerage.name', 'today', 'buyer.names', 'buyer.1.name', 'buyer.1.email', 'buyer.2.name',
            'seller.names', 'seller.1.name', 'seller.1.email', 'seller.2.name', 'brokerage.listing_firm', 'brokerage.buyer_firm',
            'side.buyer.agent_name', 'side.buyer.agent_email', 'side.buyer.agent_phone', 'side.seller.agent_name', 'side.seller.agent_email', 'side.seller.agent_phone',
            ...self::MORE_BINDINGS, ...array_keys(self::NOTICE_LABELS),
            ...ContractInterview::bindings()];
    }

    /** QA 28 Dec (#34, #35): license numbers and firm details on each side, and paragraph 21's notices. */
    private const MORE_BINDINGS = ['side.buyer.agent_licence', 'side.seller.agent_licence', 'side.buyer.firm_address', 'side.seller.firm_address',
        'side.buyer.firm_licence', 'side.seller.firm_licence', 'agent.licence', 'brokerage.licence', 'brokerage.address'];

    private const NOTICE_LABELS = ['notice.buyer.address' => 'Notices: buyer address', 'notice.buyer.phone' => 'Notices: buyer phone', 'notice.buyer.email' => 'Notices: buyer email',
        'notice.seller.address' => 'Notices: seller address', 'notice.seller.phone' => 'Notices: seller phone', 'notice.seller.email' => 'Notices: seller email',
        'notice.buyer_agent.address' => 'Notices: buyer\'s agent address', 'notice.buyer_agent.phone' => 'Notices: buyer\'s agent phone', 'notice.buyer_agent.email' => 'Notices: buyer\'s agent email',
        'notice.seller_agent.address' => 'Notices: seller\'s agent address', 'notice.seller_agent.phone' => 'Notices: seller\'s agent phone', 'notice.seller_agent.email' => 'Notices: seller\'s agent email'];

    /** @return array<string, string> */
    private static function moreLabels(): array
    {
        return self::NOTICE_LABELS + ['side.buyer.agent_licence' => 'Buyer\'s agent license number', 'side.seller.agent_licence' => 'Listing agent license number',
            'side.buyer.firm_address' => 'Buyer\'s broker firm address', 'side.seller.firm_address' => 'Listing broker firm address',
            'side.buyer.firm_licence' => 'Buyer\'s broker firm license number', 'side.seller.firm_licence' => 'Listing broker firm license number',
            'agent.licence' => 'Agent\'s license number', 'brokerage.licence' => 'Brokerage license number', 'brokerage.address' => 'Brokerage office address'];
    }

    /**
     * QA 21 Dec (Lakshmi FL-02): each "Fill from" choice in plain words ("Seller names", not "seller.names").
     *
     * @return array<string, string>
     */
    public static function bindingLabels(): array
    {
        $plain = ['deal.street' => 'Street', 'deal.city' => 'City', 'deal.state' => 'State', 'deal.postal_code' => 'ZIP code', 'deal.address' => 'Full property address',
            'deal.mls' => 'MLS number', 'deal.price' => 'Price', 'deal.contract_date' => 'Contract date', 'deal.closing_date' => 'Closing date', 'agent.name' => 'Agent\'s name',
            'agent.email' => 'Agent\'s email', 'agent.phone' => 'Agent\'s phone', 'brokerage.name' => 'Brokerage name', 'today' => 'Today\'s date', 'buyer.names' => 'Buyer names (all)',
            'buyer.1.name' => 'First buyer\'s name', 'buyer.1.email' => 'First buyer\'s email', 'buyer.2.name' => 'Second buyer\'s name', 'seller.names' => 'Seller names (all)',
            'seller.1.name' => 'First seller\'s name', 'seller.1.email' => 'First seller\'s email', 'seller.2.name' => 'Second seller\'s name',
            'brokerage.listing_firm' => 'Listing firm (when you list)', 'brokerage.buyer_firm' => 'Buyer\'s firm (when you represent the buyer)',
            'side.buyer.agent_name' => 'Buyer\'s agent name', 'side.buyer.agent_email' => 'Buyer\'s agent email', 'side.buyer.agent_phone' => 'Buyer\'s agent phone',
            'side.seller.agent_name' => 'Listing agent name', 'side.seller.agent_email' => 'Listing agent email', 'side.seller.agent_phone' => 'Listing agent phone',
            'contract.loan_amount' => 'Contract: loan amount', 'contract.cash_portion' => 'Contract: cash part of the price', 'contract.sales_price' => 'Contract: sales price'] + self::moreLabels();
        $asks = [];
        foreach (ContractInterview::allQuestions() as $q) {
            $asks['contract.'.$q['key']] = 'Contract: '.rtrim((string) $q['ask'], '?');
        }
        $out = [];
        foreach (self::bindings() as $b) {
            $out[$b] = $plain[$b] ?? $asks[$b] ?? 'Contract: '.str_replace(['contract.check.', 'contract.', '_', '.'], ['tick ', '', ' ', ' '], $b);
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fieldsFor(int $templateId): array
    {
        /** @var list<array<string, mixed>> $fields */
        $fields = array_values((array) json_decode((string) DB::connection(Connections::cell())->table('form_templates')->where('id', $templateId)->value('fields'), true));

        return $fields;
    }

    /**
     * @return list<array{role: string, name: string, email: string, phone: string|null}>
     */
    private function suggestedSigners(Deal $deal): array
    {
        $out = [];
        foreach (DB::connection(Connections::cell())->table('tx_parties')->where('deal_id', $deal->id)->whereIn('role', ['buyer', 'seller'])->whereNotNull('email')->orderBy('id')->get() as $p) {
            $n = count(array_filter($out, fn ($s) => str_starts_with($s['role'], (string) $p->role))) + 1;
            $out[] = ['role' => $p->role.$n, 'name' => (string) $p->name, 'email' => (string) $p->email, 'phone' => $p->phone !== null ? (string) $p->phone : null];
        }
        $agent = User::query()->find($deal->agent_user_id);
        if ($agent !== null) {
            $out[] = ['role' => $deal->type === 'buyer' ? 'buyer_agent' : 'listing_agent', 'name' => $agent->name, 'email' => $agent->email, 'phone' => $agent->phone];
        }

        return $out;
    }

    /**
     * @return array{0: \stdClass, 1: Deal}
     */
    public function packet(string $ulid, User $by): array
    {
        $packet = DB::connection(Connections::cell())->table('form_packets')->where('ulid', $ulid)->first();
        if (! $packet instanceof \stdClass) {
            throw ValidationException::withMessages(['packet' => 'Packet not found.']);
        }
        $deal = Deal::query()->findOrFail((int) $packet->deal_id);
        $this->canWork($deal, $by);

        return [$packet, $deal];
    }

    private function canWork(Deal $deal, User $by): void
    {
        $acting = $by->kind === UserKind::Assistant && $by->assisted_user_id !== null ? $by->assisted_user_id : $by->id;
        if (! (Templates::manages($by) || $deal->agent_user_id === $acting)) {
            throw ValidationException::withMessages(['packet' => 'Only the deal\'s agent or the brokerage can prepare its forms.']);
        }
    }
}
