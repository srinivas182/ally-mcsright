<?php

declare(strict_types=1);

namespace Modules\Roster\Http;

use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\CustomFields\CustomFields;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Support\Connections;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Enums\Origin;
use Modules\Crm\Leads\LeadAlert;
use Modules\Crm\Models\Contact;
use Modules\Roster\Agreements;
use Modules\Roster\Compliance;
use Modules\Roster\ContinuingEducation;
use Modules\Roster\Flows;
use Modules\Roster\LicenceExpiries;
use Modules\Roster\LicenceGuard;
use Modules\Roster\MlsIds;
use Modules\Roster\Roster;
use Modules\Roster\UpdateRequests;
use Modules\Roster\Verification;
use Modules\Transactions\Deals;
use Modules\Transactions\Models\Deal;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class RosterController
{
    public function index(Request $request, Compliance $compliance, Roster $roster): Response
    {
        $this->manager($request);

        $agreements = app(Agreements::class);

        return Inertia::render('roster/index', ['dashboard' => $compliance->dashboard(), 'settings' => $roster->settings(),
            'isOwner' => self::user($request)->isKind(UserKind::Owner), 'requests' => app(UpdateRequests::class)->pending(),
            'agreements' => ['agreement' => $agreements->latest('agreement'), 'policy' => $agreements->latest('policy')],
            'ceRules' => DB::connection(Connections::cell())->table('roster_ce_rules')->orderBy('state_code')->get()
                ->map(fn ($r): array => ['state' => $r->state_code, 'hours' => (string) BigDecimal::of((string) $r->hours_required)->toScale(1), 'cycle_months' => (int) $r->cycle_months, 'topics' => json_decode((string) $r->topics, true)])]);
    }

    /** An agent's records: managers see anyone; an agent sees their own (read-only). */
    /** Custom field values on an agent (specs/core/10, N1): the roster's managers fill them in. */
    public function saveFields(Request $request, string $agent): RedirectResponse
    {
        $user = self::user($request);
        abort_unless(Roster::manages($user), 403);
        $target = User::query()->where('ulid', $agent)->firstOrFail();
        $data = $request->validate(['fields' => ['required', 'array']]);
        app(CustomFields::class)->save('agent', $target->id, (array) $data['fields'], $user, $target->id);

        return back();
    }

    public function show(Request $request, string $agent, Roster $roster): Response
    {
        $user = self::user($request);
        $target = $agent === 'me' ? $user : User::query()->where('ulid', $agent)->firstOrFail();
        abort_unless(Roster::manages($user) || $target->id === $user->id, 403);

        $flows = app(Flows::class);
        $agreements = app(Agreements::class);

        return Inertia::render('roster/agent', ['agent' => ['ulid' => $target->ulid, 'name' => $target->name], 'records' => $roster->forUser($target),
            'canManage' => Roster::manages($user), 'isSelf' => $target->id === $user->id, 'isOwner' => $user->isKind(UserKind::Owner),
            'customFields' => app(CustomFields::class)->valuesFor('agent', $target->id, $user, $target->id),
            // ML1: the agent sees and changes their own MLS ID here (checked against the MLS, like on the dashboard).
            'mlsId' => $target->id === $user->id ? app(MlsIds::class)->forAgent($user) : null,
            'onboarding' => $flows->view($target, 'onboarding'), 'offboarding' => $offboarding = $flows->view($target, 'offboarding'),
            'handover' => Roster::manages($user) && ($offboarding['status'] ?? null) === 'open' ? $this->openWork($target) : null,
            'toSign' => $target->id === $user->id ? array_values(array_filter([$agreements->latest('agreement'), $agreements->latest('policy')],
                fn ($a) => $a !== null && ! $agreements->signed($target, $a['kind']))) : [],
            'requests' => app(UpdateRequests::class)->pending($target->id),
            // QA 28 Dec (N024): every update sent, with what happened to it, for the agent and the broker alike.
            'updates' => app(UpdateRequests::class)->recent($target->id),
            'ce' => app(ContinuingEducation::class)->progress($target),
            'canVerify' => Roster::manages($user) && app(Verification::class)->available()]);
    }

    /**
     * Story 12: what a leaving agent still has in their name — open deals and the brokerage's clients — so the broker
     * can hand each one over before finishing offboarding (deactivating leaves them with someone who cannot sign in).
     *
     * @return array{deals: list<array{ulid: string, street: string, status: string}>, contacts: list<array{ulid: string, name: string}>, contacts_total: int, choices: list<array{ulid: string, name: string}>}
     */
    private function openWork(User $agent): array
    {
        $cell = DB::connection(Connections::cell());
        $deals = Deal::query()->where('agent_user_id', $agent->id)->whereIn('status', ['pre_contract', 'under_contract'])->orderBy('id')->limit(25)->get()
            ->map(fn (Deal $d): array => ['ulid' => (string) $d->ulid, 'street' => (string) $d->street, 'status' => $d->status === 'under_contract' ? 'Under contract' : 'Before contract'])->all();
        // The agent's own (personal) contacts leave with them; the brokerage's stay and need a new agent.
        $contacts = $cell->table('crm_contacts')->where('tenant_id', $agent->tenant_id)->where('owner_user_id', $agent->id)->where('origin', '!=', 'personal')->whereNull('deleted_at');
        $total = (clone $contacts)->count();
        $list = $contacts->orderBy('id')->limit(10)->get(['ulid', 'first_name', 'last_name'])
            ->map(fn (object $c): array => ['ulid' => (string) $c->ulid, 'name' => trim($c->first_name.' '.$c->last_name)])->all();

        $choices = User::query()->whereIn('kind', [UserKind::Agent, UserKind::Owner])->where('status', UserStatus::Active)->whereKeyNot($agent->id)
            ->orderBy('first_name')->get()->map(fn (User $u): array => ['ulid' => (string) $u->ulid, 'name' => $u->name])->all();

        return ['deals' => array_values($deals), 'contacts' => array_values($list), 'contacts_total' => $total, 'choices' => array_values($choices)];
    }

    /**
     * Story 12: hands everything still in a leaving agent's name — open deals and the brokerage's clients — to one
     * agent, while offboarding is open. Each client's open leads and conversations follow, and the agent is told.
     */
    public function handOver(Request $request, string $agent): RedirectResponse
    {
        $by = $this->manager($request);
        $from = User::query()->where('ulid', $agent)->firstOrFail();
        $data = $request->validate(['to' => ['required', 'string']]);
        $to = User::query()->where('ulid', $data['to'])->first();
        if (! $to instanceof User || $to->id === $from->id) {
            throw ValidationException::withMessages(['to' => 'Choose the agent who takes over.']);
        }
        if ((app(Flows::class)->view($from, 'offboarding')['status'] ?? null) !== 'open') {
            throw ValidationException::withMessages(['to' => 'Start offboarding first.']);
        }
        $deals = Deal::query()->where('agent_user_id', $from->id)->whereIn('status', ['pre_contract', 'under_contract'])->whereNull('locked_at')->get();
        foreach ($deals as $deal) {
            app(Deals::class)->handOver($deal, $to, $by);
        }
        $contacts = Contact::query()->where('owner_user_id', $from->id)->where('origin', Origin::Company)->get();
        foreach ($contacts as $contact) {
            app(ManageContacts::class)->assignOwner($contact, $to, $by, tell: false);
        }
        // One message for the lot, not one email per client.
        if (($deals->count() > 0 || $contacts->count() > 0) && $to->id !== $by->id) {
            $what = self::count($deals->count(), 'open deal').' and '.self::count($contacts->count(), 'client');
            $to->notify(new LeadAlert("{$from->first_name}'s work is now yours", "{$by->name} gave you {$from->name}'s {$what}, as {$from->first_name} is leaving. "
                .'Say hello to each client soon, so they know who is looking after them now.', url('/contacts'), 'Open your contacts'));
        }
        app(AuditLogger::class)->record('roster.handover', $from, metadata: ['to' => $to->id, 'deals' => $deals->count(), 'contacts' => $contacts->count()],
            severity: 'notice', label: $from->name);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Handed to {$to->name}: ".self::count($deals->count(), 'open deal').' and '.self::count($contacts->count(), 'client').'.']);

        return back();
    }

    private static function count(int $n, string $word): string
    {
        return $n.' '.$word.($n === 1 ? '' : 's');
    }

    public function add(Request $request, string $agent, Roster $roster): RedirectResponse
    {
        $data = $request->validate(['kind' => ['required', 'in:licence,eo,association,mls'], 'state_code' => ['nullable', 'string', 'size:2'], 'number' => ['nullable', 'string', 'max:40'],
            'issuer' => ['nullable', 'string', 'max:120'], 'coverage' => ['nullable', 'numeric', 'min:0'], 'expires_on' => ['nullable', 'date']]);
        $roster->add(User::query()->where('ulid', $agent)->firstOrFail(), $data['kind'], ['state_code' => $data['state_code'] ?? null, 'number' => $data['number'] ?? null,
            'issuer' => $data['issuer'] ?? null, 'coverage_cents' => isset($data['coverage']) ? (int) round((float) $data['coverage'] * 100) : null,
            'expires_on' => $data['expires_on'] ?? null], $this->manager($request));

        return back();
    }

    public function verify(Request $request, string $credential, Roster $roster): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:300'], 'evidence' => ['nullable', 'string', 'size:26']]);
        $roster->verify($credential, $data['note'], $data['evidence'] ?? null, $this->manager($request));

        return back();
    }

    public function upload(Request $request, string $agent, Roster $roster): RedirectResponse
    {
        $data = $request->validate(['kind' => ['required', 'string'], 'file' => ['required', 'file', 'max:15360']]);
        $roster->upload(User::query()->where('ulid', $agent)->firstOrFail(), $data['kind'], $request->file('file'), $this->manager($request));

        return back();
    }

    public function download(Request $request, string $document): StreamedResponse
    {
        $user = self::user($request);
        $doc = DB::connection(Connections::cell())->table('roster_documents')->where('ulid', $document)->first();
        abort_if($doc === null, 404);
        abort_unless(Roster::manages($user) || (int) $doc->user_id === $user->id, 403);
        app(AuditLogger::class)->record('roster.document.downloaded', metadata: ['document' => $document, 'kind' => $doc->kind]);

        return Storage::disk('local')->download((string) $doc->path, (string) $doc->filename);
    }

    public function settings(Request $request, Roster $roster): RedirectResponse
    {
        $data = $request->validate(['guard_licence' => ['required', 'boolean'], 'eo_required' => ['required', 'boolean']]);
        $roster->saveSettings((bool) $data['guard_licence'], (bool) $data['eo_required'], self::user($request));

        return back();
    }

    public function override(Request $request, Deal $deal, LicenceGuard $guard): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:300']]);
        $guard->override($deal, $data['reason'], self::user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'This deal is allowed past the license guard.']);

        return back();
    }

    private function manager(Request $request): User
    {
        $user = self::user($request);
        abort_unless(Roster::manages($user), 403);

        return $user;
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    public function publishAgreement(Request $request, Agreements $agreements): RedirectResponse
    {
        $data = $request->validate(['kind' => ['required', 'in:agreement,policy'], 'title' => ['required', 'string', 'max:120'], 'body' => ['required', 'string', 'max:200000']]);
        $agreements->publish($data['kind'], $data['title'], $data['body'], self::user($request));

        return back();
    }

    public function sign(Request $request, string $kind, Agreements $agreements): RedirectResponse
    {
        $data = $request->validate(['typed_name' => ['required', 'string', 'max:120'], 'agree' => ['accepted']]);
        $agreements->sign(self::user($request), $kind, $data['typed_name'], true, $request->ip(), $request->userAgent());
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Signed. A copy is in your documents.']);

        return back();
    }

    public function startFlow(Request $request, string $agent, Flows $flows): RedirectResponse
    {
        $data = $request->validate(['kind' => ['required', 'in:onboarding,offboarding'], 'leaving_on' => ['nullable', 'date'], 'reason' => ['nullable', 'string', 'max:200']]);
        $flows->start(User::query()->where('ulid', $agent)->firstOrFail(), $data['kind'], self::user($request),
            isset($data['leaving_on']) ? CarbonImmutable::parse($data['leaving_on']) : null, $data['reason'] ?? null);

        return back();
    }

    public function cancelFlow(Request $request, string $agent, string $kind, Flows $flows): RedirectResponse
    {
        abort_unless(in_array($kind, ['onboarding', 'offboarding'], true), 404);
        $data = $request->validate(['why' => ['required', 'string', 'max:200']], ['why.required' => 'Say why it is cancelled.']);
        $flows->cancel(User::query()->where('ulid', $agent)->firstOrFail(), $kind, self::user($request), $data['why']);
        Inertia::flash('toast', ['type' => 'success', 'message' => ucfirst($kind).' cancelled.']);

        return back();
    }

    public function markTask(Request $request, int $task, Flows $flows): RedirectResponse
    {
        $data = $request->validate(['done' => ['required', 'boolean']]);
        $flows->mark($task, (bool) $data['done'], self::user($request));

        return back();
    }

    public function completeFlow(Request $request, string $agent, string $kind, Flows $flows): RedirectResponse
    {
        abort_unless(in_array($kind, ['onboarding', 'offboarding'], true), 404);
        $target = User::query()->where('ulid', $agent)->firstOrFail();
        $data = $request->validate(['leave_open' => ['nullable', 'string', 'max:500']]);
        $flows->complete($target, $kind, $this->manager($request), $data['leave_open'] ?? null);
        // Story 12: say what finishing did, especially that a leaving agent can no longer sign in.
        Inertia::flash('toast', ['type' => 'success', 'message' => $kind === 'offboarding'
            ? "Offboarding is complete. {$target->name} is deactivated and signed out; you can reactivate them if they come back."
            : "Onboarding is complete for {$target->name}."]);

        return back();
    }

    public function submitRequest(Request $request, UpdateRequests $requests): RedirectResponse
    {
        // QA 28 Dec (N026, N028): what the broker's approval needs is asked for here. A license sent without its state,
        // number or expiry used to wait forever: Approve could not file it and said nothing.
        $data = $request->validate(['kind' => ['required', 'in:licence,eo,association,mls'], 'state_code' => ['nullable', 'required_if:kind,licence', 'string', 'size:2',
            // QA 30 Dec (B215): a real US state (ZZ was sent to the broker).
            Rule::in(['AL', 'AK', 'AZ', 'AR', 'CA', 'CO', 'CT', 'DE', 'DC', 'FL', 'GA', 'HI', 'ID', 'IL', 'IN', 'IA', 'KS', 'KY', 'LA', 'ME', 'MD', 'MA', 'MI', 'MN', 'MS',
                'MO', 'MT', 'NE', 'NV', 'NH', 'NJ', 'NM', 'NY', 'NC', 'ND', 'OH', 'OK', 'OR', 'PA', 'PR', 'RI', 'SC', 'SD', 'TN', 'TX', 'UT', 'VT', 'VA', 'WA', 'WV', 'WI', 'WY'])],
            'number' => ['nullable', 'required_if:kind,licence', 'string', 'max:40'], 'issuer' => ['nullable', 'required_if:kind,eo,association,mls', 'string', 'max:120'],
            'expires_on' => ['nullable', 'required_if:kind,licence,eo', 'date', 'after:today'], 'file' => ['required', 'file', 'max:15360']],
            // Story 1: an expired licence sent by mistake is caught here, not left for the broker to spot.
            ['expires_on.after' => 'That date has already passed. Send your renewed document with its new expiry date.',
                'state_code.required_if' => 'Choose the state on your license.', 'state_code.in' => 'Choose the US state on your license, for example TX.', 'number.required_if' => 'Type your license number.',
                'issuer.required_if' => 'Type the insurer, association or MLS name.', 'expires_on.required_if' => 'Type the expiry date on the document.',
                'file.required' => 'Attach the document (a PDF or photo).']);
        $requests->submit(self::user($request), $data['kind'], ['state_code' => $data['state_code'] ?? null, 'number' => $data['number'] ?? null,
            'issuer' => $data['issuer'] ?? null, 'expires_on' => $data['expires_on'] ?? null], $request->file('file'));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Sent to your brokerage for approval.']);

        return back();
    }

    public function decideRequest(Request $request, string $update, UpdateRequests $requests): RedirectResponse
    {
        $data = $request->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:300']]);
        $requests->decide($update, (bool) $data['approve'], $data['note'] ?? null, $this->manager($request));

        return back();
    }

    public function ceRule(Request $request, ContinuingEducation $ce): RedirectResponse
    {
        $data = $request->validate(['state' => ['required', 'string', 'size:2'], 'hours' => ['required', 'numeric', 'min:0.5'], 'cycle_months' => ['required', 'integer'],
            'topics' => ['array', 'max:10'], 'topics.*.topic' => ['nullable', 'string', 'max:60'], 'topics.*.hours' => ['nullable', 'numeric']]);
        $ce->saveRule($data['state'], (string) $data['hours'], (int) $data['cycle_months'], array_values(array_map(fn ($t) => ['topic' => (string) ($t['topic'] ?? ''), 'hours' => (string) ($t['hours'] ?? '0')],
            $data['topics'] ?? [])), self::user($request));

        return back();
    }

    public function ceLog(Request $request, string $agent, ContinuingEducation $ce): RedirectResponse
    {
        $user = self::user($request);
        $target = $agent === 'me' ? $user : User::query()->where('ulid', $agent)->firstOrFail();
        $data = $request->validate(['state' => ['required', 'string', 'size:2'], 'title' => ['required', 'string', 'max:160'], 'provider' => ['nullable', 'string', 'max:120'],
            'topic' => ['nullable', 'string', 'max:60'], 'hours' => ['required', 'numeric', 'min:0.5', 'max:100'], 'completed_on' => ['required', 'date'], 'file' => ['nullable', 'file', 'max:15360']]);
        $ce->log($target, $data['state'], $data['title'], $data['provider'] ?? null, $data['topic'] ?? null, (string) $data['hours'],
            CarbonImmutable::parse($data['completed_on']), $request->file('file'), $user);

        return back();
    }

    public function ceRemove(Request $request, string $course, ContinuingEducation $ce): RedirectResponse
    {
        $ce->remove($course, self::user($request));

        return back();
    }

    public function check(Request $request, string $credential, Verification $verification): RedirectResponse
    {
        $result = $verification->check($credential, $this->manager($request));
        Inertia::flash('toast', ['type' => $result === 'active' ? 'success' : 'error', 'message' => $result === 'active' ? 'Active per state records.' : 'State records disagree — owners have been told.']);

        return back();
    }

    /** CSV of the roster for the brokerage (audited). */
    public function export(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $this->manager($request);
        $db = DB::connection(Connections::cell());
        $rows = ['name,email,phone,status,licences,eo_insurer,eo_expires,memberships,onboarding'];
        foreach (User::query()->where('kind', UserKind::Agent)->orderBy('first_name')->get() as $a) {
            $creds = $db->table('roster_credentials')->where('user_id', $a->id)->where('status', 'current')->get();
            $eo = $creds->firstWhere('kind', 'eo');
            $q = fn (string $v): string => '"'.str_replace('"', '""', $v).'"';
            $rows[] = implode(',', [$q($a->name), $q($a->email), $q((string) $a->phone), $a->status->value,
                $q($creds->where('kind', 'licence')->map(fn ($c) => "{$c->state_code} {$c->number} (exp {$c->expires_on})")->implode('; ')),
                $q((string) ($eo->issuer ?? '')), (string) ($eo->expires_on ?? ''),
                $q($creds->whereIn('kind', ['association', 'mls'])->map(fn ($c) => trim("{$c->issuer} {$c->number}"))->implode('; ')),
                (string) ($db->table('roster_flows')->where('user_id', $a->id)->where('kind', 'onboarding')->orderByDesc('id')->value('status') ?? '')]);
        }
        app(AuditLogger::class)->record('roster.exported', metadata: ['agents' => count($rows) - 1], severity: 'notice');

        return response(implode("\n", $rows)."\n", 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="roster.csv"']);
    }

    /** Broker's request (Dec 2026): every license at the brokerage with its expiry date, the soonest first. */
    public function expiries(Request $request, LicenceExpiries $expiries): Response
    {
        $this->manager($request);

        return Inertia::render('roster/licenses', ['rows' => $expiries->all()]);
    }

    /** The same list as a spreadsheet. */
    public function expiriesCsv(Request $request, LicenceExpiries $expiries): \Symfony\Component\HttpFoundation\Response
    {
        $this->manager($request);
        // Quoted, and a leading = + - @ neutralised, so a name can never run as a spreadsheet formula.
        $q = fn (?string $v): string => '"'.str_replace('"', '""', (string) preg_replace('/^([=+\-@])/', "'$1", (string) $v)).'"';
        $lines = ['name,role,state,license,expires,days_left,on_rightally,date_from'];
        foreach ($expiries->all() as $r) {
            $lines[] = implode(',', [$q($r['who']), $r['role'], (string) $r['state'], $q($r['number']), (string) $r['expires_on'], (string) ($r['days'] ?? ''),
                $r['on_rightally'] ? 'yes' : 'no', $r['source']]);
        }
        app(AuditLogger::class)->record('roster.expiries_exported', metadata: ['rows' => count($lines) - 1], severity: 'notice');

        return response(implode("\n", $lines)."\n", 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="license-expiry-dates.csv"']);
    }

    /** Internal directory: everyone in the brokerage can find a colleague. */
    public function directory(Request $request): Response
    {
        self::user($request);
        $db = DB::connection(Connections::cell());
        $q = trim((string) $request->query('q', ''));
        $people = User::query()->where('status', UserStatus::Active)->whereIn('kind', [UserKind::Owner, UserKind::Staff, UserKind::Agent])
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('first_name', 'like', "%{$q}%")->orWhere('last_name', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%")))
            ->orderBy('first_name')->limit(300)->get();

        // PS1: three queries for everyone instead of three per person.
        $ids = $people->pluck('id')->all();
        $offices = $db->table('user_offices')->join('offices', 'offices.id', '=', 'user_offices.office_id')->whereIn('user_offices.user_id', $ids)
            ->get(['user_offices.user_id', 'offices.name'])->groupBy('user_id');
        $teams = $db->table('team_members')->join('teams', 'teams.id', '=', 'team_members.team_id')->whereIn('team_members.user_id', $ids)
            ->get(['team_members.user_id', 'teams.name'])->groupBy('user_id');
        $licences = $db->table('roster_credentials')->whereIn('user_id', $ids)->where('kind', 'licence')->where('status', 'current')
            ->get(['user_id', 'state_code', 'number'])->groupBy('user_id');

        return Inertia::render('roster/directory', ['q' => $q, 'people' => $people->map(fn (User $u): array => [
            'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone, 'role' => $u->kind->value,
            'offices' => array_values(($offices[$u->id] ?? collect())->pluck('name')->all()),
            'teams' => array_values(($teams[$u->id] ?? collect())->pluck('name')->all()),
            'licences' => array_values(($licences[$u->id] ?? collect())->map(fn ($c) => "{$c->state_code} {$c->number}")->all()),
        ])->values()]);
    }
}
