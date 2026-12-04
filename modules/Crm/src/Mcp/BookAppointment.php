<?php

declare(strict_types=1);

namespace Modules\Crm\Mcp;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Crm\Actions\Timeline;
use Modules\Crm\Booking\Availability;
use Modules\Crm\Models\Contact;
use Throwable;

/**
 * AI-9: books a call, showing or listing appointment with one contact in the person's own open times (their RightAlly
 * hours, tasks and connected calendar), the same as a website booking: a task with a reminder, an event on their
 * calendar and a line on the contact's timeline. A time that is not open is refused with the next open times.
 */
#[Description('Book a call, showing or listing appointment with one contact in your open times, e.g. "book a showing with Bella Tuesday at 2pm". Give the contact id from search_contacts and the time (use open_times to see free times). It becomes a task with a reminder and goes on your connected calendar.')]
final class BookAppointment extends RightAllyTool
{
    private const LABELS = ['call' => 'a call', 'showing' => 'a showing', 'listing' => 'a listing appointment'];

    protected string $name = 'book_appointment';

    protected bool $writes = true;

    public function schema(JsonSchema $schema): array
    {
        return [
            'contact_id' => $schema->string()->description('The contact id from search_contacts')->required(),
            'kind' => $schema->string()->enum(['call', 'showing', 'listing'])->description('call, showing or listing appointment (default call)'),
            'time' => $schema->string()->description('When, in your time zone, e.g. "2026-12-09 14:00" or "Tue Dec 9, 2:00 PM"')->required(),
            'notes' => $schema->string()->description('What it is about, e.g. the home to show'),
        ];
    }

    protected function allows(User $user): bool
    {
        return in_array($user->kind, [UserKind::Agent, UserKind::Owner, UserKind::Staff], true);
    }

    /** @return array<string, mixed> */
    protected function preview(Request $request, User $user): array
    {
        [$contact, $kind, $start] = $this->input($request, $user);
        $tz = app(Availability::class)->timezone();

        return ['action' => 'Book '.self::LABELS[$kind], 'with' => trim($contact->first_name.' '.$contact->last_name), 'when' => $start->setTimezone($tz)->format('D M j, g:i A T'),
            'notes' => (string) ($request->get('notes') ?? ''), 'adds' => 'A task with a reminder 30 minutes before, and an event on your connected calendar.'];
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        [$contact, $kind, $start] = $this->input($request, $user);
        $notes = mb_substr(trim((string) ($request->get('notes') ?? '')), 0, 1000);
        $who = trim($contact->first_name.' '.$contact->last_name);
        $task = app(Availability::class)->book($user, $contact, $start, $kind, $notes, ucfirst(self::LABELS[$kind]).' with '.$who);
        $when = $start->setTimezone(app(Availability::class)->timezone())->format('D M j, g:i A T');
        app(Timeline::class)->system($contact, 'Booked '.self::LABELS[$kind].' for '.$when.' (by '.$user->name.' with the assistant).', $user->id);

        return ['booked' => ['with' => $who, 'what' => self::LABELS[$kind], 'when' => $when, 'task_id' => $task->ulid]];
    }

    /** @return array{0: Contact, 1: string, 2: CarbonImmutable} */
    private function input(Request $request, User $user): array
    {
        $in = $request->validate(['contact_id' => ['required', 'string'], 'kind' => ['nullable', 'in:call,showing,listing'], 'time' => ['required', 'string', 'max:60'], 'notes' => ['nullable', 'string', 'max:1000']]);
        $contact = McpContacts::visible($user, $in['contact_id']);
        $kind = (string) ($in['kind'] ?? 'call');
        $booking = app(Availability::class);
        $tz = $booking->timezone();
        try {
            $start = CarbonImmutable::parse(preg_replace('/\s+[A-Z]{2,4}$/', '', trim($in['time'])) ?? $in['time'], $tz)->setTimezone('UTC');
        } catch (Throwable) {
            throw ValidationException::withMessages(['time' => 'Give the time like "2026-12-09 14:00".']);
        }
        $open = $booking->slots($user, $kind, 14, 200);
        if (! collect($open)->contains(fn (CarbonImmutable $s): bool => $s->equalTo($start))) {
            $next = array_map(fn (CarbonImmutable $s): string => $s->setTimezone($tz)->format('D M j, g:i A'), array_slice($open, 0, 5));
            throw ValidationException::withMessages(['time' => $next === []
                ? 'You have no open times in the next two weeks. Set your hours under Settings › Booking.'
                : 'That time is not open for you. Next open times: '.implode('; ', $next).'.']);
        }

        return [$contact, $kind, $start];
    }
}
