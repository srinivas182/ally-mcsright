<?php

declare(strict_types=1);

namespace Modules\Billing\Http;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Billing\Refunds;
use Modules\Billing\Signup\SignupReminders;
use Modules\Billing\Signup\Signups;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Support\Connections;
use stdClass;

/**
 * SU1: HQ › Customers › Sign-ups: everyone who started signing up, what they chose, and where they stopped. People
 * who did not finish paying can be sent a reminder with a link that brings their form back filled in.
 */
final class HqSignupsController
{
    public const STATUSES = ['check' => 'License to confirm', 'unfinished' => 'Not finished', 'live' => 'Paid', 'refused' => 'License not active', 'failed' => 'Paid, set-up failed', 'replaced' => 'Started again'];

    public function index(Request $request): Response
    {
        $status = in_array($request->query('status'), [...array_keys(self::STATUSES), 'all'], true) ? (string) $request->query('status') : 'unfinished';
        $search = mb_substr(trim((string) $request->query('q', '')), 0, 80);
        $db = DB::connection(Connections::control());
        // SU5: earlier attempts by someone who has since paid: kept under "All", labelled, but not under "Started again".
        $paidEmails = fn () => $db->table('signups as paid')->where('paid.status', 'live')->select(DB::raw('lower(paid.owner_email)'));
        $rows = $db->table('signups')->leftJoin('billing_packages', 'billing_packages.id', '=', 'signups.package_id')
            ->when($status === 'unfinished', fn ($q) => $q->whereIn('signups.status', ['draft', 'pending']))
            ->when(! in_array($status, ['all', 'unfinished'], true), fn ($q) => $q->where('signups.status', $status))
            ->when($status === 'replaced', fn ($q) => $q->whereNotIn(DB::raw('lower(signups.owner_email)'), $paidEmails()))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('signups.brokerage', 'like', "%{$search}%")->orWhere('signups.owner_email', 'like', "%{$search}%")
                ->orWhere('signups.owner_name', 'like', "%{$search}%")->orWhere('signups.slug', 'like', "%{$search}%")))
            ->orderByDesc('signups.updated_at')->limit(200)
            ->get(['signups.*', 'billing_packages.name as package_name', 'billing_packages.monthly_cents', 'billing_packages.yearly_cents']);

        $paid = $db->table('signups')->where('status', 'live')->pluck('owner_email')->map(fn ($e): string => mb_strtolower((string) $e))->all();

        return Inertia::render('hq/signups', [
            'status' => $status, 'q' => $search, 'statuses' => self::STATUSES + ['replaced_paid' => 'Replaced by a paid sign-up'],
            'counts' => (function () use ($db, $paidEmails): array {
                $n = $db->table('signups')->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($v): int => (int) $v)->all();
                $n['replaced'] = $db->table('signups')->where('status', 'replaced')->whereNotIn(DB::raw('lower(owner_email)'), $paidEmails())->count();

                return ['unfinished' => ($n['draft'] ?? 0) + ($n['pending'] ?? 0)] + $n;
            })(),
            'signups' => $rows->map(fn (stdClass $s): array => [
                'ulid' => (string) $s->ulid, 'type' => $s->type === 'solo' ? 'Agent' : 'Brokerage', 'brokerage' => (string) $s->brokerage, 'slug' => (string) $s->slug,
                'owner' => (string) $s->owner_name, 'email' => (string) $s->owner_email, 'state' => $s->state, 'agents' => $s->agents !== null ? (int) $s->agents : null,
                'package' => $s->package_name, 'interval' => (string) ($s->interval ?? 'month'), 'design' => $s->template !== null ? (string) config('sites.templates.'.$s->template.'.name', $s->template) : null,
                'stopped' => match ((string) $s->status) {
                    'draft' => 'Stopped at step '.(int) $s->step.': '.(Signups::STEPS[(int) $s->step] ?? ''), 'pending' => 'At the payment page', default => null
                },
                'price_cents' => (int) ($s->interval === 'year' ? ($s->yearly_cents ?? 0) : ($s->monthly_cents ?? 0)),
                'boards' => count((array) json_decode((string) ($s->idx_boards ?? '[]'), true)),
                'can_confirm_licence' => $s->status === 'check',
                'status' => in_array($s->status, ['draft', 'pending'], true) ? 'unfinished' : ($s->status === 'replaced' && in_array(mb_strtolower((string) $s->owner_email), $paid, true) ? 'replaced_paid' : (string) $s->status),
                'error' => $s->status === 'failed' ? $s->error : null,
                'started_at' => (string) $s->created_at, 'last_at' => (string) $s->updated_at, 'reminders' => (int) ($s->reminders_sent ?? 0), 'reminded_at' => $s->reminded_at ?? null,
                'no_reminders' => (bool) ($s->no_reminders ?? false),
                'resume_url' => in_array($s->status, ['draft', 'pending'], true) ? SignupReminders::resumeUrl($s) : null,
                'can_resend' => $s->status === 'live',
                'can_reject' => $s->status === 'live', // reject and refund
                // LV1: each licence and what the state's records said ("check by hand" when the state's records are not loaded).
                'licences' => collect((array) json_decode((string) ($s->licences ?? '[]'), true))->filter(fn ($l): bool => is_array($l))->map(fn (array $l): array => [
                    'label' => ($l['state'] ?? '').' '.($l['number'] ?? '').(($l['kind'] ?? '') === 'company' ? ' (company)' : ''),
                    'status' => match ($l['status'] ?? '') {
                        'active' => ($l['name_differs'] ?? false) ? 'Active, firm name differs from the brokerage name: check' : (($l['review'] ?? false) ? 'Active, name differs: check' : (($l['method'] ?? '') === 'hq' ? 'Confirmed by HQ' : 'Confirmed active')), 'test' => 'Test license', default => 'Check by hand'
                    },
                    'review' => (bool) ($l['review'] ?? false),
                ])->values()->all(),
            ])->values(),
        ]);
    }

    /** B1: HQ looked the license up on the state's website: active (the owner gets a link to finish) or not active. */
    public function licence(Request $request, string $signup, Signups $signups): RedirectResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $row = DB::connection(Connections::control())->table('signups')->where('ulid', $signup)->where('status', 'check')->first() ?? abort(404);
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $signups->hqLicence($row, (bool) $data['active'], $user);
        app(AuditLogger::class)->record('billing.signup.licence', metadata: ['signup' => $signup, 'active' => (bool) $data['active']], severity: 'notice', label: (string) $row->brokerage);
        Inertia::flash('toast', ['type' => 'success', 'message' => $data['active'] ? 'License confirmed. We emailed '.$row->owner_email.' a link to finish.' : 'Sign-up closed: the owner was told the license is not active.']);

        return back();
    }

    /** Reject and refund: a paid brokerage whose license turned out not to be theirs. */
    public function reject(Request $request, string $signup, Refunds $refunds): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']]);
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $cents = $refunds->rejectBrokerage($signup, trim((string) $data['reason']), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Rejected: subscription cancelled, $'.number_format($cents / 100, 2).' refunded, account closed and the owner emailed.']);

        return back();
    }

    public function remind(string $signup, SignupReminders $reminders): RedirectResponse
    {
        $row = DB::connection(Connections::control())->table('signups')->where('ulid', $signup)->first() ?? abort(404);
        $sent = $reminders->send($row, byHq: true);
        if ($sent) {
            app(AuditLogger::class)->record('billing.signup.reminded', metadata: ['signup' => $signup], severity: 'info');
        }
        Inertia::flash('toast', $sent ? ['type' => 'success', 'message' => 'Reminder sent to '.$row->owner_email.'.']
            : ['type' => 'info', 'message' => 'No reminder sent: this sign-up is already paid, or that person has since signed up.']);

        return back();
    }

    /** EM1: correct the owner's email (typed wrong, or never arrived) and, once paid, send the sign-in email there. */
    public function email(Request $request, string $signup, Signups $signups): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:190']], ['email.*' => 'Type a valid email address.']);
        $row = DB::connection(Connections::control())->table('signups')->where('ulid', $signup)->first() ?? abort(404);
        $old = (string) $row->owner_email;
        $result = $signups->changeEmail($row, (string) $data['email']);
        if (in_array($result, ['changed', 'sent'], true)) {
            app(AuditLogger::class)->record('billing.signup.email_changed', metadata: ['signup' => $signup, 'from' => $old, 'to' => mb_strtolower((string) $data['email'])], severity: 'warning');
        }
        Inertia::flash('toast', match ($result) {
            'sent' => ['type' => 'success', 'message' => 'Email changed. The sign-in email went to '.mb_strtolower((string) $data['email']).'; the link sent to '.$old.' no longer works.'],
            'changed' => ['type' => 'success', 'message' => 'Email changed. Reminders now go to '.mb_strtolower((string) $data['email']).'.'],
            'signed-in' => ['type' => 'info', 'message' => 'Not changed: the owner has already signed in with '.$old.'. They can change their email in their profile.'],
            default => ['type' => 'error', 'message' => 'Not changed: someone at this brokerage already uses that email.'],
        });

        return back();
    }

    /** QW1: a paid brokerage's owner did not get (or lost) their sign-in email: send a fresh one. */
    public function resend(string $signup, Signups $signups): RedirectResponse
    {
        $row = DB::connection(Connections::control())->table('signups')->where('ulid', $signup)->first() ?? abort(404);
        $result = $signups->resendWelcome($row);
        if ($result === 'sent') {
            app(AuditLogger::class)->record('billing.signup.welcome_resent', metadata: ['signup' => $signup], severity: 'info');
        }
        Inertia::flash('toast', match ($result) {
            'sent' => ['type' => 'success', 'message' => 'Sign-in email sent again to '.$row->owner_email.'. If it does not arrive, check HQ › Outside services › Platform email.'],
            'signed-in' => ['type' => 'info', 'message' => $row->owner_email.' has already set a password. They can use "Forgot your password?" on their sign-in page.'],
            default => ['type' => 'info', 'message' => 'This brokerage is not set up yet, so there is no sign-in email to send.'],
        });

        return back();
    }
}
