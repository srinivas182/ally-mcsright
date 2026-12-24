<?php

declare(strict_types=1);

namespace Modules\Crm\Booking;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Modules\Core\Connect\Calendars;
use Modules\Core\Deals\BuyerAgreementGuard;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Crm\Actions\Timeline;
use Modules\Crm\ContactVisibility;
use Modules\Crm\CrmAccess;
use Modules\Crm\Inbox\Inbox;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\Task;

/**
 * AP2: appointments. An appointment is a task with a time the client knows about: a phone call, a showing, a listing
 * appointment, a buyer meeting or another meeting. They come from the website assistant, booking links, the AI
 * assistant, Movewise and agents booking them here. A client who asked for a time in their own words ("Tuesday at 3")
 * gets a requested appointment at that time for the agent to confirm, so nothing waits as a line of text on a lead.
 *
 * Agents see and change their own (an assistant, the agent's they help); brokers see and change everyone's.
 */
final class Appointments
{
    /** @var array<string, array{label: string, type: string, minutes: int}> */
    public const KINDS = [
        'call' => ['label' => 'Phone call', 'type' => 'call', 'minutes' => 30],
        'showing' => ['label' => 'Showing', 'type' => 'showing', 'minutes' => 60],
        'listing' => ['label' => 'Listing appointment', 'type' => 'other', 'minutes' => 60],
        'buyer' => ['label' => 'Buyer meeting', 'type' => 'other', 'minutes' => 60],
        'meeting' => ['label' => 'Meeting', 'type' => 'other', 'minutes' => 60],
    ];

    public const VIEWS = ['upcoming', 'requests', 'past', 'cancelled'];

    public function __construct(private readonly ContactVisibility $visibility, private readonly Timeline $timeline, private readonly Availability $availability) {}

    /**
     * @param  array{view?: string, agent?: int|null, kind?: string|null}  $f
     * @return Builder<Task>
     */
    public function query(User $viewer, array $f = []): Builder
    {
        $q = Task::query()->whereNotNull('appointment');
        if (CrmAccess::manager($viewer)) {
            if (($f['agent'] ?? null) !== null) {
                $q->where('assigned_to', (int) $f['agent']);
            }
        } else {
            $q->whereIn('assigned_to', self::mine($viewer));
        }
        if (isset($f['kind']) && isset(self::KINDS[$f['kind']])) {
            $q->where('appointment', $f['kind']);
        }
        $now = CarbonImmutable::now();

        return match ($f['view'] ?? 'upcoming') {
            'requests' => $q->where('requested', true)->whereNull('cancelled_at')->whereNull('completed_at')->orderBy('due_at'),
            'past' => $q->whereNull('cancelled_at')->where(fn ($w) => $w->whereNotNull('completed_at')->orWhere('due_at', '<', $now->subHours(2)))->orderByDesc('due_at'),
            'cancelled' => $q->whereNotNull('cancelled_at')->orderByDesc('due_at'),
            default => $q->whereNull('cancelled_at')->whereNull('completed_at')->where('due_at', '>=', $now->subHours(2))->orderBy('due_at'),
        };
    }

    /** How many requested times are waiting for this person to confirm (the number on the menu). */
    public function waiting(User $viewer): int
    {
        return $this->query($viewer, ['view' => 'requests'])->count();
    }

    public function canChange(User $user, Task $task): bool
    {
        return $task->appointment !== null && (CrmAccess::manager($user) || in_array($task->assigned_to, self::mine($user), true));
    }

    /** Books an appointment with someone for an agent (brokers book for anyone on the team; agents for themselves). */
    public function book(User $by, Contact $contact, string $kind, CarbonImmutable $start, ?int $agentId = null, ?string $location = null, ?string $notes = null,
        bool $tellClient = false, ?int $minutes = null): Task
    {
        if (! isset(self::KINDS[$kind])) {
            throw ValidationException::withMessages(['kind' => 'Choose what kind of appointment.']);
        }
        if (! $this->visibility->canSee($by, $contact)) {
            throw ValidationException::withMessages(['contact' => 'Choose someone from your contacts.']);
        }
        if ($start->lt(CarbonImmutable::now()->subMinutes(5))) {
            throw ValidationException::withMessages(['start' => 'Choose a time that has not passed.']);
        }
        // Story 4: the same rule as tasks (AP1): no showing with a buyer until a written buyer agreement is recorded.
        if (self::KINDS[$kind]['type'] === 'showing' && ($missing = app(BuyerAgreementGuard::class)->missing($contact->id)) !== null) {
            throw ValidationException::withMessages(['agreement' => $missing]);
        }
        $agent = $this->agent($by, $agentId);
        $minutes = max(10, min(480, $minutes ?? self::KINDS[$kind]['minutes']));
        $task = Task::query()->create(['contact_id' => $contact->id, 'assigned_to' => $agent->id, 'type' => self::KINDS[$kind]['type'],
            'title' => mb_substr(self::KINDS[$kind]['label'].' with '.$contact->name, 0, 200), 'notes' => $notes !== null && trim($notes) !== '' ? mb_substr(trim($notes), 0, 2000) : null,
            'priority' => 'high', 'due_at' => $start->utc(), 'remind_at' => $start->utc()->subMinutes(30), 'appointment' => $kind,
            'location' => $location !== null && trim($location) !== '' ? mb_substr(trim($location), 0, 200) : null, 'created_by' => $by->id]);
        $this->timeline->system($contact, 'Appointment booked: '.self::KINDS[$kind]['label'].' with '.$agent->name.', '.$this->label($start).'.', $by->id);
        $this->calendar($task, $agent, $contact, $minutes);
        if ($tellClient) {
            $this->tell($task, $contact, $agent, 'booked');
        }

        return $task;
    }

    /** A new time (also how a requested time is confirmed: the same time, or another). */
    public function reschedule(Task $task, CarbonImmutable $start, User $by, bool $tellClient = false): Task
    {
        $this->guard($by, $task);
        if ($start->lt(CarbonImmutable::now()->subMinutes(5))) {
            throw ValidationException::withMessages(['start' => 'Choose a time that has not passed.']);
        }
        $confirming = $task->requested;
        $task->update(['due_at' => $start->utc(), 'remind_at' => $start->utc()->subMinutes(30), 'reminded_at' => null, 'requested' => false]);
        $contact = $task->contact_id !== null ? Contact::query()->find($task->contact_id) : null;
        $agent = User::query()->find($task->assigned_to);
        if ($contact !== null && $agent instanceof User) {
            $this->timeline->system($contact, ($confirming ? 'Appointment confirmed: ' : 'Appointment moved: ').self::labelOf($task).', '.$this->label($start).'.', $by->id);
            $this->calendar($task, $agent, $contact, self::KINDS[(string) $task->appointment]['minutes'] ?? 30);
            if ($tellClient) {
                $this->tell($task, $contact, $agent, $confirming ? 'booked' : 'moved');
            }
        }

        return $task;
    }

    public function cancel(Task $task, User $by, bool $tellClient = false): Task
    {
        $this->guard($by, $task);
        $task->update(['cancelled_at' => CarbonImmutable::now(), 'completed_at' => CarbonImmutable::now(), 'completed_by' => $by->id, 'requested' => false]);
        $contact = $task->contact_id !== null ? Contact::query()->find($task->contact_id) : null;
        $agent = User::query()->find($task->assigned_to);
        if ($contact !== null) {
            $this->timeline->system($contact, 'Appointment called off: '.self::labelOf($task).', '.$this->label($task->due_at).'.', $by->id);
            if ($tellClient && $agent instanceof User) {
                $this->tell($task, $contact, $agent, 'cancelled');
            }
        }

        return $task;
    }

    /**
     * A client asked for a call (or a showing, or a listing appointment) in their own words. The agent gets a requested
     * appointment at that time, or today if no time could be read from the words; it shows under "Needs a time".
     */
    public function request(?Contact $contact, int $agentId, string $kind, string $theirWords, string $from): Task
    {
        $kind = isset(self::KINDS[$kind]) ? $kind : 'call';
        $tz = $this->availability->timezone();
        $at = self::readTime($theirWords, $tz);
        $words = trim($theirWords) !== '' ? '"'.mb_substr(trim($theirWords), 0, 120).'"' : 'no time given';
        $task = Task::query()->create(['contact_id' => $contact?->id, 'assigned_to' => $agentId, 'type' => self::KINDS[$kind]['type'],
            'title' => mb_substr(self::KINDS[$kind]['label'].' requested'.($contact !== null ? ' by '.$contact->name : '').': confirm the time', 0, 200),
            'notes' => "Asked for through {$from}. Their words: {$words}.".($at === null ? ' No time could be read, so agree one with them.' : ''),
            'priority' => 'high', 'due_at' => ($at ?? CarbonImmutable::now($tz)->addHour()->startOfHour())->utc(), 'appointment' => $kind, 'requested' => true]);
        if ($contact !== null) {
            $this->timeline->system($contact, self::KINDS[$kind]['label'].' requested ('.$words.'). Waiting for the agent to confirm a time.');
        }

        return $task;
    }

    /** A lead given to another agent takes its requested times with it. */
    public function reassignRequests(int $contactId, int $agentId): void
    {
        Task::query()->where('contact_id', $contactId)->whereNotNull('appointment')->where('requested', true)->whereNull('completed_at')
            ->where('assigned_to', '!=', $agentId)->update(['assigned_to' => $agentId]);
    }

    /**
     * Reads a time from a client's words, in the brokerage's time zone: "Tuesday at 3", "tomorrow morning",
     * "Dec 8 2:30 pm", "today after 5". Null when no time can be read. A time that has passed moves to the next day.
     */
    public static function readTime(string $words, string $tz): ?CarbonImmutable
    {
        $s = mb_strtolower(trim($words));
        if ($s === '' || preg_match('/\d|morning|afternoon|evening|noon|tonight|today|tomorrow|monday|tuesday|wednesday|thursday|friday|saturday|sunday/', $s) !== 1) {
            return null;
        }
        $s = (string) preg_replace(['/\b(around|about|after|before|by|at|on|anytime|any time|please|call me|between)\b/', '/\bnoon\b/', '/\bmorning\b/', '/\bafternoon\b/',
            '/\b(evening|tonight)\b/', '/[,]/', '/\s+/'], [' ', '12pm', '10am', '2pm', '6pm', ' ', ' '], $s);
        $s = (string) preg_replace('/\b(\d{1,2})(:\d{2})?\s*(a\.?m\.?|p\.?m\.?)/', '$1$2$3', $s);
        $s = str_replace(['a.m.', 'p.m.'], ['am', 'pm'], $s);
        // A bare hour ("Tuesday 3") is in the afternoon when it is 1 to 7.
        $s = (string) preg_replace_callback('/(?<![\d:\/])\b([1-7])\b(?![\d:\/]|am|pm)/', fn (array $m): string => $m[1].'pm', $s);
        $s = trim((string) preg_replace('/\s+/', ' ', $s));
        $now = CarbonImmutable::now($tz);
        try {
            $at = CarbonImmutable::parse($s, $tz);
        } catch (\Throwable) {
            return null;
        }
        if (preg_match('/\d{1,2}(:\d{2})?(am|pm)|\d{1,2}:\d{2}/', $s) !== 1) {
            $at = $at->setTime(10, 0); // a day with no hour: the morning
        }
        if ($at->lt($now)) {
            $at = preg_match('/monday|tuesday|wednesday|thursday|friday|saturday|sunday/', $s) === 1 ? $at->addWeek() : $at->addDay();
        }

        return $at->lt($now) || $at->gt($now->addDays(60)) ? null : $at;
    }

    public function label(CarbonImmutable $at): string
    {
        return $at->setTimezone($this->availability->timezone())->format('D M j \a\t g:i A T');
    }

    public static function labelOf(Task $task): string
    {
        return self::KINDS[(string) $task->appointment]['label'] ?? 'Appointment';
    }

    /** @return list<int> */
    public static function mine(User $user): array
    {
        return $user->kind === UserKind::Assistant && $user->assisted_user_id !== null ? [$user->id, (int) $user->assisted_user_id] : [$user->id];
    }

    private function agent(User $by, ?int $agentId): User
    {
        if ($agentId !== null && $agentId !== $by->id && CrmAccess::manager($by)) {
            return User::query()->whereKey($agentId)->where('status', 'active')->whereIn('kind', [UserKind::Owner, UserKind::Staff, UserKind::Agent])->first()
                ?? throw ValidationException::withMessages(['agent' => 'Choose someone on your team.']);
        }
        if ($by->kind === UserKind::Assistant && $by->assisted_user_id !== null) {
            return User::query()->findOrFail($by->assisted_user_id);
        }

        return $by;
    }

    private function guard(User $by, Task $task): void
    {
        if (! $this->canChange($by, $task)) {
            abort(404);
        }
        if ($task->cancelled_at !== null) {
            throw ValidationException::withMessages(['appointment' => 'This appointment was called off.']);
        }
    }

    private function calendar(Task $task, User $agent, Contact $contact, int $minutes): void
    {
        try {
            app(Calendars::class)->addEvent($agent->id, self::labelOf($task).': '.$contact->name, $task->due_at, $task->due_at->addMinutes($minutes),
                trim(($task->location !== null ? 'Where: '.$task->location."\n" : '').($contact->primary_phone !== null ? 'Phone: '.$contact->primary_phone."\n" : '')
                    .($contact->primary_email !== null ? 'Email: '.$contact->primary_email."\n" : '').'Details are on the appointment in RightAlly.'));
        } catch (\Throwable $x) {
            report($x);
        }
    }

    /** Tells the client by text and email, within their consent and quiet hours (the inbox's own checks). */
    private function tell(Task $task, Contact $contact, User $agent, string $what): void
    {
        $when = $this->label($task->due_at);
        $kind = mb_strtolower(self::labelOf($task));
        $first = $contact->first_name !== '' ? $contact->first_name : 'there';
        $body = match ($what) {
            'moved' => "Hi {$first}, your {$kind} with {$agent->first_name} has moved to {$when}.",
            'cancelled' => "Hi {$first}, your {$kind} with {$agent->first_name} on {$when} is called off. Reply to set a new time.",
            default => "Hi {$first}, this confirms your {$kind} with {$agent->first_name} on {$when}.",
        }.($what !== 'cancelled' && $task->location !== null ? " Where: {$task->location}." : '').($what !== 'cancelled' ? ' Reply if you need to change it.' : '');
        $inbox = app(Inbox::class);
        foreach (['sms' => null, 'email' => ucfirst($kind).($what === 'cancelled' ? ' called off' : ($what === 'moved' ? ' moved' : ' confirmed'))] as $channel => $subject) {
            try {
                $blocked = [];
                $inbox->sendAutomated($contact, $channel, $body, $subject, $agent->name, $blocked);
            } catch (\Throwable $x) {
                report($x);
            }
        }
    }
}
