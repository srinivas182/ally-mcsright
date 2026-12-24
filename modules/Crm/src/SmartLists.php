<?php

declare(strict_types=1);

namespace Modules\Crm;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Modules\Core\CustomFields\CustomFields;
use Modules\Crm\Enums\Lifecycle;
use Modules\Crm\Enums\Origin;
use Modules\Crm\Enums\Source;
use Modules\Crm\Health\DatabaseHealth;
use Modules\Crm\Leads\LikelyToSell;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\SmartList;
use Modules\Crm\Models\Stage;
use Modules\Crm\Support\ContactCounts;

/**
 * Saved filters that stay current, plus ready-made daily lists. Filters always run on top of
 * ContactVisibility, so a shared list never shows anyone contacts they may not see.
 */
final class SmartLists
{
    public const READY_MADE = [
        'new-leads' => ['New leads', ['lifecycle' => ['lead'], 'created_within_days' => 7]],
        'no-contact-7' => ['No contact in 7 days', ['lifecycle' => ['lead', 'active'], 'no_contact_days' => 7]],
        'overdue-tasks' => ['Overdue tasks', ['overdue_task' => true]],
        'keep-in-touch' => ['Keep in touch', ['rhythm_due' => true]],
        'birthdays-week' => ['Birthdays this week', ['birthday_within_days' => 7]],
        'anniversaries-week' => ['Home anniversaries this week', ['anniversary_within_days' => 7]],
        'referral-ask' => ['Good moment to ask for a referral', ['referral_moment' => true]],
        // Dec 2026: people who may sell soon, and why (LikelyToSell).
        'may-sell' => ['May sell soon', ['seller_signal' => true]],
        // Database health (DH1): the people behind each fix.
        'no-way-to-reach' => ['No email or phone', ['health' => 'unreachable']],
        'not-contacted-6m' => ['Not contacted in 6 months', ['lifecycle' => ['lead', 'active', 'past_client', 'sphere'], 'no_contact_days' => 180]],
        'no-next-step' => ['Leads with no next step', ['health' => 'no_next_step']],
        'past-no-date' => ['Past clients with no closing date', ['health' => 'missing_close_date']],
        // LN4 (E24).
        'bad-email' => ['Emails that bounce', ['health' => 'bad_email']],
        'bad-phone' => ['Phone numbers that don\'t work', ['health' => 'bad_phone']],
        'may-have-moved' => ['May have moved', ['health' => 'moved']],
    ];

    /** Keep-in-touch cadence in days by A/B/C/D ranking. */
    public const RHYTHM_DAYS = ['A' => 30, 'B' => 60, 'C' => 90, 'D' => 180];

    private const KEYS = ['lifecycle', 'origin', 'source', 'stage', 'tags', 'no_contact_days', 'overdue_task', 'created_within_days', 'cities', 'pipeline', 'keywords', 'rhythm', 'rhythm_due', 'birthday_within_days', 'anniversary_within_days', 'referral_moment', 'custom', 'health', 'seller_signal'];

    public const HEALTH = ['unreachable', 'no_next_step', 'missing_close_date', 'bad_email', 'bad_phone', 'moved'];

    public function __construct(private readonly ContactVisibility $visibility) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function validate(array $filters): array
    {
        $errors = [];
        foreach (array_diff(array_keys($filters), self::KEYS) as $unknown) {
            $errors["filters.{$unknown}"] = 'Unknown filter.';
        }
        foreach ((array) ($filters['lifecycle'] ?? []) as $value) {
            if (Lifecycle::tryFrom((string) $value) === null) {
                $errors['filters.lifecycle'] = 'Unknown stage.';
            }
        }
        foreach ((array) ($filters['source'] ?? []) as $value) {
            if (Source::tryFrom((string) $value) === null) {
                $errors['filters.source'] = 'Unknown source.';
            }
        }
        if (isset($filters['origin']) && Origin::tryFrom((string) $filters['origin']) === null) {
            $errors['filters.origin'] = 'Unknown origin.';
        }
        foreach (['no_contact_days', 'created_within_days'] as $days) {
            if (isset($filters[$days]) && (! is_int($filters[$days]) || $filters[$days] < 1 || $filters[$days] > 3650)) {
                $errors["filters.{$days}"] = 'Use a number of days from 1 to 3650.';
            }
        }
        if (isset($filters['health']) && ! in_array($filters['health'], self::HEALTH, true)) {
            $errors['filters.health'] = 'Unknown check.';
        }
        if (isset($filters['custom'])) {
            $known = array_column(app(CustomFields::class)->definitions('contact'), 'key');
            if (! is_array($filters['custom']) || array_diff(array_keys($filters['custom']), $known) !== []) {
                $errors['filters.custom'] = 'Unknown custom field.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $filters;
    }

    /**
     * @param  Builder<Contact>  $query
     * @param  array<string, mixed>  $filters
     * @return Builder<Contact>
     */
    public function apply(Builder $query, array $filters): Builder
    {
        $now = CarbonImmutable::now();

        return $query
            ->when(! empty($filters['lifecycle']), fn ($q) => $q->whereIn('lifecycle', (array) $filters['lifecycle']))
            ->when(! empty($filters['origin']), fn ($q) => $q->where('origin', $filters['origin']))
            ->when(! empty($filters['source']), fn ($q) => $q->whereIn('source', (array) $filters['source']))
            ->when(! empty($filters['stage']), fn ($q) => $q->where('stage_id', Stage::query()->where('ulid', $filters['stage'])->value('id') ?? 0))
            ->when(! empty($filters['tags']), fn ($q) => $q->whereHas('tags', fn ($t) => $t->whereIn('name', (array) $filters['tags'])))
            ->when(! empty($filters['no_contact_days']), fn ($q) => $q->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('last_activity_at')
                ->where('created_at', '<', $now->subDays((int) $filters['no_contact_days'])))->orWhere('last_activity_at', '<', $now->subDays((int) $filters['no_contact_days']))))
            // QA 16 Dec (Lakshmi F10): a lead that arrived today has not gone "6 months without contact".
            ->when(! empty($filters['created_within_days']), fn ($q) => $q->where('created_at', '>=', $now->subDays((int) $filters['created_within_days'])))
            ->when(! empty($filters['cities']) || ! empty($filters['pipeline']) || ! empty($filters['keywords']), fn ($q) => app(AskDatabase::class)->apply($q,
                array_intersect_key($filters, array_flip(['cities', 'pipeline', 'keywords']))))
            ->when(! empty($filters['rhythm']), fn ($q) => $q->whereIn('rhythm', (array) $filters['rhythm']))
            ->when(($filters['rhythm_due'] ?? false) === true, fn ($q) => $q->where(function ($q) use ($now): void {
                foreach (self::RHYTHM_DAYS as $tier => $days) {
                    $q->orWhere(fn ($t) => $t->where('rhythm', $tier)->where(fn ($d) => $d->whereNull('last_activity_at')
                        ->orWhere('last_activity_at', '<', $now->subDays($days))));
                }
            }))
            ->when(! empty($filters['birthday_within_days']), fn ($q) => self::monthDayWithin($q, 'birthday_md', $now, (int) $filters['birthday_within_days']))
            // A home anniversary is at least a year after closing: not the closing day itself.
            ->when(! empty($filters['anniversary_within_days']), function ($q) use ($filters, $now): void {
                self::monthDayWithin($q, 'closed_md', $now, (int) $filters['anniversary_within_days']);
                $q->whereDate('closed_on', '<=', $now->subDays(300)->toDateString());
            })
            ->when(($filters['referral_moment'] ?? false) === true, fn ($q) => $q->whereIn('lifecycle', ['past_client', 'sphere'])
                ->where(fn ($m) => $m->whereExists(fn ($r) => $r->selectRaw('1')->from('crm_referrals')->whereColumn('crm_referrals.referrer_contact_id', 'crm_contacts.id'))
                    ->orWhereExists(fn ($a) => $a->selectRaw('1')->from('crm_activities')->whereColumn('crm_activities.contact_id', 'crm_contacts.id')
                        ->where('crm_activities.type', 'call')->where('crm_activities.outcome', 'connected')->where('crm_activities.occurred_at', '>=', $now->subDays(7)))
                    ->orWhere(function ($d) use ($now): void {
                        self::monthDayWithin($d, 'closed_md', $now, 14);
                        $d->whereDate('closed_on', '<=', $now->subDays(300)->toDateString());
                    })))
            ->when(! empty($filters['custom']) && is_array($filters['custom']), fn ($q) => $this->custom($q, (array) $filters['custom']))
            ->when(($filters['seller_signal'] ?? false) === true, fn ($q) => app(LikelyToSell::class)->filter($q))
            ->when(($filters['health'] ?? null) !== null, fn ($q) => DatabaseHealth::filter($q, (string) $filters['health']))
            ->when(($filters['overdue_task'] ?? false) === true, fn ($q) => $q->whereExists(fn ($t) => $t->selectRaw('1')->from('crm_tasks')
                ->whereColumn('crm_tasks.contact_id', 'crm_contacts.id')->whereNull('crm_tasks.completed_at')->where('crm_tasks.due_at', '<', $now)));
    }

    /**
     * Custom field filters (specs/core/10, N1): each field must hold the value (one of the values for a "several
     * choices" field; yes or no for a yes-or-no field).
     *
     * @param  Builder<Contact>  $query
     * @param  array<mixed>  $wanted  field key => value
     */
    private function custom(Builder $query, array $wanted): void
    {
        $fields = collect(app(CustomFields::class)->definitions('contact'))->keyBy('key');
        foreach ($wanted as $key => $value) {
            $field = $fields->get((string) $key);
            if ($field === null || $value === null || $value === '') {
                continue;
            }
            $value = is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value;
            $query->whereExists(fn ($e) => $e->selectRaw('1')->from('custom_field_values as cfv')->join('custom_fields as cf', 'cf.id', '=', 'cfv.field_id')
                ->whereColumn('cfv.entity_id', 'crm_contacts.id')->where('cf.entity', 'contact')->where('cf.key', $field['key'])
                ->when($field['type'] === 'multi', fn ($w) => $w->where('cfv.value', 'like', '%'.json_encode($value).'%'), fn ($w) => $w->where('cfv.value', $value)));
        }
    }

    /**
     * Dates whose month and day fall within the next N days (wrapping into January).
     *
     * @param  Builder<Contact>  $query
     */
    private static function monthDayWithin(Builder $query, string $column, CarbonImmutable $now, int $days): void
    {
        $start = $now->month * 100 + $now->day;
        $endDate = $now->addDays(max(0, $days - 1));
        $end = $endDate->month * 100 + $endDate->day;

        $start <= $end
            ? $query->whereBetween($column, [$start, $end])
            : $query->where(fn ($q) => $q->where($column, '>=', $start)->orWhere($column, '<=', $end));
    }

    /**
     * Ready-made lists first, then the user's own and the brokerage's shared lists, with counts.
     *
     * @return list<array{key: string, name: string, count: int, ready_made: bool, shared: bool, mine: bool}>
     */
    public function listsFor(User $user): array
    {
        $out = [];
        // Sprint 60: in a big brokerage the counts are kept for a few minutes per person (ContactCounts).
        $counts = app(ContactCounts::class);
        foreach (self::READY_MADE as $key => [$name, $filters]) {
            $out[] = ['key' => $key, 'name' => $name, 'count' => (int) $counts->remember("list:{$key}:user:{$user->id}", fn (): int => $this->apply($this->visibility->query($user), $filters)->count()),
                'ready_made' => true, 'shared' => false, 'mine' => false];
        }

        $saved = SmartList::query()->where(fn ($q) => $q->where('owner_user_id', $user->id)->orWhere('shared', true))->orderBy('sort')->orderBy('name')->get();
        foreach ($saved as $list) {
            $out[] = ['key' => $list->ulid, 'name' => $list->name,
                'count' => (int) $counts->remember('list:'.$list->ulid.':'.md5((string) json_encode($list->filters)).":user:{$user->id}", fn (): int => $this->apply($this->visibility->query($user), $list->filters)->count()),
                'ready_made' => false, 'shared' => $list->shared, 'mine' => $list->owner_user_id === $user->id];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null filters for a ready-made key or a list the user may use
     */
    public function filtersFor(string $key, User $user): ?array
    {
        if (isset(self::READY_MADE[$key])) {
            return self::READY_MADE[$key][1];
        }

        $list = SmartList::query()->where('ulid', $key)->where(fn ($q) => $q->where('owner_user_id', $user->id)->orWhere('shared', true))->first();

        return $list?->filters;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function save(User $user, string $name, array $filters, bool $shared): SmartList
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            throw ValidationException::withMessages(['name' => 'Give the list a short name.']);
        }
        if ($shared && ! CrmAccess::manager($user)) {
            throw ValidationException::withMessages(['shared' => 'Only owners and staff can share lists with the brokerage.']);
        }

        return SmartList::query()->create(['owner_user_id' => $user->id, 'name' => $name, 'filters' => $this->validate($filters), 'shared' => $shared]);
    }

    public function delete(SmartList $list, User $user): void
    {
        $mayDelete = $list->owner_user_id === $user->id || ($list->shared && CrmAccess::manager($user));
        if (! $mayDelete) {
            throw ValidationException::withMessages(['list' => 'You can only delete your own lists.']);
        }
        $list->delete();
    }
}
