<?php

declare(strict_types=1);

namespace Modules\Appointments\Http;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Appointments\Consultations;
use Modules\Appointments\Recordings;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Crm\Actions\Tasks;
use Modules\Crm\Booking\Appointments;
use Modules\Crm\Booking\Availability;
use Modules\Crm\ContactVisibility;
use Modules\Crm\CrmAccess;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\Task;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Grow → Appointments (AP1, specs/listings/05). */
final class AppointmentsController
{
    /**
     * AP2: every booked appointment by day (calls, showings, listing appointments, buyer meetings), the times clients
     * asked for that wait for a confirmed time, booking a new one, and the guided listing or buyer meeting (AP1).
     */
    public function index(Request $request, Consultations $consultations, ContactVisibility $visibility, Appointments $appointments, Availability $availability): Response
    {
        $user = self::user($request);
        $contact = is_string($request->query('contact')) ? Contact::query()->where('ulid', $request->query('contact'))->first() : null;
        $manager = CrmAccess::manager($user);
        $view = in_array($request->query('view'), Appointments::VIEWS, true) ? (string) $request->query('view') : 'upcoming';
        $agent = $manager && ctype_digit((string) $request->query('agent')) ? (int) $request->query('agent') : null;
        $kind = isset(Appointments::KINDS[(string) $request->query('kind')]) ? (string) $request->query('kind') : null;
        $tz = $availability->timezone();
        $rows = $appointments->query($user, ['view' => $view, 'agent' => $agent, 'kind' => $kind])->with('contact')->limit(200)->get();
        $team = User::query()->where('status', 'active')->whereIn('kind', [UserKind::Owner, UserKind::Staff, UserKind::Agent])->orderBy('first_name')->get();
        $names = $team->pluck('name', 'id');
        $today = CarbonImmutable::now($tz)->startOfDay();

        return Inertia::render('appointments/index', [
            'view' => $view,
            'filters' => ['agent' => $agent, 'kind' => $kind],
            'appointments' => $rows->map(function (Task $t) use ($tz, $names, $today, $user, $appointments): array {
                $at = $t->due_at->setTimezone($tz);
                $days = (int) $today->diffInDays($at->startOfDay(), false);

                return ['ulid' => $t->ulid, 'kind' => $t->appointment, 'label' => Appointments::labelOf($t), 'at' => $at->toIso8601String(),
                    'day' => match (true) {
                        $days === 0 => 'Today', $days === 1 => 'Tomorrow', $days === -1 => 'Yesterday', default => $at->format('l, F j')
                    },
                    'time' => $at->format('g:i A'), 'contact' => $t->contact?->ulid, 'name' => $t->contact->name ?? 'No contact', 'phone' => $t->contact?->primary_phone,
                    'email' => $t->contact?->primary_email, 'agent' => $names[$t->assigned_to] ?? null, 'location' => $t->location, 'notes' => $t->notes, 'title' => $t->title,
                    'requested' => $t->requested, 'done' => $t->completed_at !== null && $t->cancelled_at === null, 'cancelled' => $t->cancelled_at !== null,
                    'canChange' => $appointments->canChange($user, $t)];
            })->values(),
            'counts' => ['requests' => $appointments->waiting($user)],
            'kinds' => collect(Appointments::KINDS)->map(fn (array $k, string $key): array => ['key' => $key, 'label' => $k['label']])->values(),
            'agents' => $manager ? $team->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])->values() : [],
            'me' => $user->id,
            'timezone' => $tz,
            'bookingOn' => $availability->for($user->id)['enabled'],
            'mine' => $consultations->mine($user),
            'contact' => $contact !== null && $visibility->canSee($user, $contact) ? ['ulid' => $contact->ulid, 'name' => trim($contact->first_name.' '.$contact->last_name)] : null,
            'recent' => $visibility->query($user)->orderByDesc('last_activity_at')->limit(30)->get()->map(fn (Contact $c): array => ['ulid' => $c->ulid, 'name' => trim($c->first_name.' '.$c->last_name)])->values()]);
    }

    /** AP2: books an appointment (brokers can book it for anyone on the team). */
    public function book(Request $request, Appointments $appointments, Availability $availability): RedirectResponse
    {
        $user = self::user($request);
        $data = $request->validate(['contact' => ['required', 'string', 'size:26'], 'kind' => ['required', 'in:'.implode(',', array_keys(Appointments::KINDS))],
            'date' => ['required', 'date_format:Y-m-d'], 'time' => ['required', 'date_format:H:i'], 'minutes' => ['nullable', 'integer', 'min:10', 'max:480'],
            'agent' => ['nullable', 'integer'], 'location' => ['nullable', 'string', 'max:200'], 'notes' => ['nullable', 'string', 'max:2000'], 'tell' => ['boolean']]);
        $contact = Contact::query()->where('ulid', $data['contact'])->firstOrFail();
        $start = CarbonImmutable::parse($data['date'].' '.$data['time'], $availability->timezone());
        $task = $appointments->book($user, $contact, $data['kind'], $start, isset($data['agent']) ? (int) $data['agent'] : null, $data['location'] ?? null,
            $data['notes'] ?? null, (bool) ($data['tell'] ?? false), isset($data['minutes']) ? (int) $data['minutes'] : null);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Booked: '.Appointments::labelOf($task).' with '.$contact->name.', '.$appointments->label($task->due_at).'.']);

        return back();
    }

    /** AP2: confirms a requested time, or moves an appointment. */
    public function time(Request $request, Appointments $appointments, Availability $availability, string $task): RedirectResponse
    {
        $user = self::user($request);
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'time' => ['required', 'date_format:H:i'], 'tell' => ['boolean']]);
        $t = $this->appointment($task);
        $confirming = $t->requested;
        $appointments->reschedule($t, CarbonImmutable::parse($data['date'].' '.$data['time'], $availability->timezone()), $user, (bool) ($data['tell'] ?? false));
        Inertia::flash('toast', ['type' => 'success', 'message' => ($confirming ? 'Confirmed for ' : 'Moved to ').$appointments->label($t->due_at).'.']);

        return back();
    }

    public function cancel(Request $request, Appointments $appointments, string $task): RedirectResponse
    {
        $data = $request->validate(['tell' => ['boolean']]);
        $appointments->cancel($this->appointment($task), self::user($request), (bool) ($data['tell'] ?? false));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Appointment called off.']);

        return back();
    }

    public function done(Request $request, Appointments $appointments, Tasks $tasks, string $task): RedirectResponse
    {
        $user = self::user($request);
        $t = $this->appointment($task);
        abort_unless($appointments->canChange($user, $t) && $t->cancelled_at === null, 404);
        $tasks->complete($t, $user);

        return back();
    }

    private function appointment(string $ulid): Task
    {
        return Task::query()->where('ulid', $ulid)->whereNotNull('appointment')->firstOrFail();
    }

    public function start(Request $request, Consultations $consultations): RedirectResponse
    {
        $data = $request->validate(['kind' => ['required', 'in:listing,buyer'], 'contact' => ['required', 'string', 'size:26']]);
        $ulid = $consultations->start($data['kind'], Contact::query()->where('ulid', $data['contact'])->firstOrFail(), self::user($request));

        return redirect('/appointments/'.$ulid);
    }

    public function show(Request $request, Consultations $consultations, string $consultation): Response
    {
        $user = self::user($request);
        $recordings = app(Recordings::class);

        return Inertia::render('appointments/show', ['c' => $consultations->show($consultation, $user),
            // VO2: recorded appointments with notes and coaching.
            'recording' => ['blocker' => $recordings->blocker(), 'wording' => Recordings::WORDING, 'list' => $recordings->forConsultation($consultations->open($consultation, $user), $user)]]);
    }

    public function save(Request $request, Consultations $consultations, string $consultation): RedirectResponse
    {
        $data = $request->validate(['step' => ['required', 'string', 'max:20'], 'values' => ['required', 'array']]);
        $consultations->save($consultation, $data['step'], (array) $data['values'], self::user($request));
        // QA 28 Dec (FB-32): say it saved when Save is pressed (not on every box left).
        if (! $request->boolean('quiet')) {
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved.']);
        }

        return back();
    }

    public function signed(Request $request, Consultations $consultations, string $consultation): RedirectResponse
    {
        $data = $request->validate(['signed_on' => ['required', 'date', 'before_or_equal:today'], 'file' => ['nullable', 'file', 'max:10240']]);
        $consultations->signed($consultation, $data['signed_on'], $request->file('file'), self::user($request));

        return back();
    }

    public function finish(Request $request, Consultations $consultations, string $consultation): RedirectResponse
    {
        $deal = $consultations->finish($consultation, $request->boolean('send_guide'), self::user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => $deal !== null ? 'Listing created. Next: List-IQ to get it ready.' : 'Done.']);

        return $deal !== null ? redirect('/deals/'.$deal) : back();
    }

    public function file(Request $request, Consultations $consultations, string $consultation): StreamedResponse
    {
        $path = $consultations->file($consultation, self::user($request)) ?? abort(404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store']);
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
