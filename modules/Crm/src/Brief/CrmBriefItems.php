<?php

declare(strict_types=1);

namespace Modules\Crm\Brief;

use App\Models\User;
use Carbon\CarbonImmutable;
use Modules\Core\Brief\DailyBriefs;
use Modules\Core\Tenancy\TenantContext;
use Modules\Crm\Booking\Appointments;
use Modules\Crm\Consent;
use Modules\Crm\Leads\LikelyToSell;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\Conversation;
use Modules\Crm\Models\Lead;
use Modules\Crm\Models\Task;
use Modules\Crm\Prospector\Prospector;
use Modules\Crm\TodaysTen;

/**
 * The CRM's part of the daily brief (specs/core/09): new leads waiting for an answer, replies waiting, who to
 * call today (Today's 10), overdue tasks; for brokers, agents who aren't answering their leads.
 */
final class CrmBriefItems
{
    /** A lead's likely commission, for ranking: 2.5% of the price they gave (a planning figure, never shown as fact). */
    public const RATE = 0.025;

    public static function register(DailyBriefs $briefs): void
    {
        $briefs->add('crm', self::items(...));
        // Dec 2026: people who may sell soon, with a fresh sign this week.
        $briefs->add('may_sell', function (User $user): array {
            $n = count(app(LikelyToSell::class)->freshThisWeek($user));

            return $n === 0 ? [] : [['key' => 'may-sell', 'title' => $n.($n === 1 ? ' person' : ' people').' may sell soon',
                'why' => 'This week they checked their home\'s value, kept looking at homes, or said they might sell. Call before another agent does.',
                'action' => 'See who', 'url' => '/contacts?list=may-sell', 'urgency' => 2, 'stakes_cents' => null]];
        });
        // LQ2: new prospects for the agent today.
        $briefs->add('prospector', function (User $user): array {
            $n = app(Prospector::class)->waiting($user);

            return $n === 0 ? [] : [['key' => 'prospects', 'title' => $n.' new prospect'.($n === 1 ? '' : 's').' to work', 'why' => 'Owners of expired or withdrawn listings near you, each with the reason.',
                'action' => 'Open the Prospector', 'url' => '/prospector', 'urgency' => 2, 'stakes_cents' => null]];
        });
    }

    /** @return list<array<string, mixed>> */
    public static function items(User $user): array
    {
        $items = [];
        $now = CarbonImmutable::now();
        foreach (Lead::query()->where('assigned_user_id', $user->id)->whereNull('responded_at')->whereIn('status', ['assigned', 'offered'])->with('contact')->latest('id')->limit(10)->get() as $lead) {
            $c = $lead->contact;
            // Story 14: one person who asked twice (two leads) is one thing to do, not two.
            if ($c === null || isset($items['lead-contact:'.$c->id])) {
                continue;
            }
            $mins = (int) ($lead->assigned_at ?? $lead->created_at)->diffInMinutes($now);
            $items['lead-contact:'.$c->id] = ['key' => 'lead:'.$lead->id, 'title' => 'Answer '.$c->name.', a new lead', 'why' => 'Waiting '.self::ago($mins).'. The first agent to answer usually wins the client.',
                'action' => 'Open', 'url' => '/contacts/'.$c->ulid, 'urgency' => 3, 'stakes_cents' => self::stakes($lead), 'reach' => self::reach($c)];
        }
        $items = array_values($items);
        // QA 16 Dec (Lakshmi B027): a new lead's first message is already "Answer X, a new lead": not listed twice.
        $newLeadContacts = array_map(fn (array $i): string => (string) $i['url'], $items);
        foreach (Conversation::query()->where('assigned_user_id', $user->id)->whereNotNull('needs_reply_since')->with('contact')->orderBy('needs_reply_since')->limit(10)->get() as $conv) {
            // QA 18 Dec (Dinakar BUG-023): a person who now belongs to another agent isn't on this agent's Today.
            if ($conv->contact->owner_user_id !== null && $conv->contact->owner_user_id !== $user->id) {
                continue;
            }
            if (in_array('/contacts/'.$conv->contact->ulid, $newLeadContacts, true)) {
                continue;
            }
            $items[] = ['key' => 'reply:'.$conv->id, 'title' => 'Reply to '.$conv->contact->name, 'why' => 'They wrote '.self::ago((int) $conv->needs_reply_since?->diffInMinutes($now)).' ago and are waiting for you.',
                'action' => 'Reply', 'url' => '/inbox?c='.$conv->ulid, 'urgency' => 3, 'stakes_cents' => self::stakes(Lead::query()->where('contact_id', $conv->contact_id)->latest('id')->first()),
                'reach' => self::reach($conv->contact, false)];
        }
        // QA 16 Dec (Lakshmi B027): today's booked calls, showings and appointments, at their time.
        $tzToday = $user->timezone !== null && $user->timezone !== '' ? $user->timezone : (string) (app(TenantContext::class)->current()->timezone ?: 'America/Chicago');
        foreach (Task::query()->where('assigned_to', $user->id)->whereNotNull('appointment')->whereNull('cancelled_at')->whereNull('completed_at')
            ->where('due_at', '>=', $now->subHour())->where('due_at', '<=', CarbonImmutable::now($tzToday)->endOfDay()->utc())->orderBy('due_at')->limit(10)->get() as $appt) {
            $who = $appt->contact_id !== null ? Contact::query()->find($appt->contact_id) : null;
            $items[] = ['key' => 'appt:'.$appt->id, 'title' => CarbonImmutable::parse($appt->due_at)->setTimezone($tzToday)->format('g:i A').': '.Appointments::labelOf($appt)
                .($who !== null ? ' with '.$who->name : ''), 'why' => 'Booked for today.', 'action' => 'Open', 'url' => $who !== null ? '/contacts/'.$who->ulid : '/appointments',
                'urgency' => 3, 'stakes_cents' => null] + ($who !== null ? ['reach' => self::reach($who, false)] : []);
        }
        $overdue = Task::query()->where('assigned_to', $user->id)->whereNull('completed_at')->where('due_at', '<', $now)->count();
        // Dec 2026: what is due later today counts too, so the day's whole list is here.
        $tz = $tzToday;
        $dueToday = Task::query()->where('assigned_to', $user->id)->whereNull('completed_at')->where('due_at', '>=', $now)
            ->where('due_at', '<=', CarbonImmutable::now($tz)->endOfDay()->utc())->count();
        if ($overdue > 0 || $dueToday > 0) {
            $parts = array_filter([$overdue > 0 ? $overdue.' overdue' : null, $dueToday > 0 ? $dueToday.' due today' : null]);
            $items[] = ['key' => 'tasks', 'title' => ucfirst(implode(' and ', $parts)).' '.($overdue + $dueToday === 1 ? 'task' : 'tasks'),
                'why' => $overdue > 0 ? 'Promises to clients slip when tasks wait.' : 'Get them done today and the list is clear.',
                'action' => 'See tasks', 'url' => '/tasks', 'urgency' => 3, 'stakes_cents' => null];
        }
        foreach (array_slice(app(TodaysTen::class)->for($user, 5), 0, 5) as $row) {
            $c = $row['contact'] ?? null;
            if (! $c instanceof Contact) {
                continue;
            }
            $items[] = ['key' => 'call:'.$c->id, 'title' => 'Call '.$c->name, 'why' => implode('; ', array_map('strval', (array) ($row['reasons'] ?? []))) ?: 'On your Today\'s 10.',
                'action' => 'Open', 'url' => '/contacts/'.$c->ulid, 'urgency' => 2, 'stakes_cents' => self::stakes(Lead::query()->where('contact_id', $c->id)->latest('id')->first()),
                'reach' => self::reach($c)];
        }
        if (DailyBriefs::manager($user)) {
            $late = Lead::query()->whereNotNull('assigned_user_id')->whereNull('responded_at')->whereIn('status', ['assigned', 'offered'])->where('assigned_at', '<', $now->subHour())
                ->where('created_at', '>', $now->subDays(7))->get()->groupBy('assigned_user_id');
            foreach ($late as $agentId => $leads) {
                $agent = User::query()->find((int) $agentId);
                if ($agent === null || $agent->id === $user->id) {
                    continue;
                }
                $items[] = ['key' => 'slow:'.$agent->id, 'title' => $agent->name.' hasn\'t answered '.$leads->count().' '.($leads->count() === 1 ? 'lead' : 'leads'),
                    'why' => 'Waiting more than an hour. Nudge them, or pass the leads on.', 'action' => 'See leads', 'url' => '/leads', 'urgency' => 2,
                    'stakes_cents' => $leads->sum(fn (Lead $l): int => self::stakes($l) ?? 0) ?: null];
            }
        }

        return $items;
    }

    /**
     * Dec 2026: one tap from the brief. Calls go straight to the phone (unless they're on the do-not-call list); a
     * message opens RightAlly's inbox, so consent is checked and the text or email is kept on their record.
     *
     * @return array{call: string|null, message: string|null}
     */
    private static function reach(Contact $c, bool $message = true): array
    {
        $consent = app(Consent::class);

        return ['call' => $c->primary_phone !== null && $consent->canCall($c) ? 'tel:'.$c->primary_phone : null,
            'message' => $message && (($c->primary_phone !== null && $consent->canText($c)) || $c->primary_email !== null) ? '/inbox/start/'.$c->ulid : null];
    }

    public static function stakes(?Lead $lead): ?int
    {
        if ($lead === null) {
            return null;
        }
        $price = $lead->price_max ?? $lead->price_min;

        return $price !== null && $price > 0 ? (int) round($price * self::RATE * 100) : null;
    }

    private static function ago(int $minutes): string
    {
        return $minutes < 60 ? max(1, $minutes).' min' : ($minutes < 2880 ? intdiv($minutes, 60).' h' : intdiv($minutes, 1440).' days');
    }
}
