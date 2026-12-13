<?php

declare(strict_types=1);

namespace Modules\Crm\Leads;

use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Modules\Crm\Enums\Lifecycle;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\Lead;

/**
 * Dec 2026 (owner's request): people in the agent's database who may sell soon, and why, so the agent calls them
 * before another agent does. Only from what the brokerage already knows, never from paid data, and never from anything
 * about who the person is (family, age, religion…; Fair Housing): only how long they've owned, what they asked for and
 * what they've been looking at.
 *
 * - Bought through the brokerage 5 or more years ago (most owners move after about 8 to 10 years).
 * - Said they might sell (a lead asking to sell, in the last 12 months).
 * - Checked their home's value, or keeps looking at homes for sale (the website adds these; see extend()).
 *
 * Signals, not certainties: the list helps choose whom to call, it never sends anything by itself.
 */
final class LikelyToSell
{
    /** Years since they bought before tenure counts. */
    public const YEARS = 5;

    /** @var array<string, Closure(list<int>|null, CarbonImmutable|null): array<int, list<string>>> */
    private static array $sources = [];

    /**
     * Another module's signals: given contact ids (or null for "any of this brokerage's contacts") and optionally a
     * "since", the ones with a reason and the reasons. The website adds home value checks and home browsing. Keyed, so
     * registering again replaces rather than doubles.
     *
     * @param  Closure(list<int>|null, CarbonImmutable|null): array<int, list<string>>  $source
     */
    public static function extend(string $key, Closure $source): void
    {
        self::$sources[$key] = $source;
    }

    /**
     * The "May sell soon" filter on a contacts query.
     *
     * @param  Builder<Contact>  $query
     * @return Builder<Contact>
     */
    public function filter(Builder $query): Builder
    {
        $now = CarbonImmutable::now();
        $extra = array_keys($this->fromSources(null));

        return $query->whereNotIn('lifecycle', [Lifecycle::Archived->value, Lifecycle::UnderContract->value])->where(function (Builder $q) use ($now, $extra): void {
            $q->where(fn (Builder $p) => $p->where('lifecycle', Lifecycle::PastClient->value)->whereNotNull('closed_on')->where('closed_on', '<=', $now->subYears(self::YEARS)->toDateString()))
                ->orWhereIn('id', Lead::query()->select('contact_id')->whereNotNull('contact_id')->where('intent', 'sell')->where('created_at', '>=', $now->subYear()))
                ->when($extra !== [], fn (Builder $e) => $e->orWhereIn('id', $extra));
        });
    }

    /**
     * Why one person may sell soon, strongest first; empty when there's no sign.
     *
     * @return list<string>
     */
    public function reasons(Contact $contact): array
    {
        if (in_array($contact->lifecycle, [Lifecycle::Archived, Lifecycle::UnderContract], true)) {
            return [];
        }
        $now = CarbonImmutable::now();
        $out = $this->fromSources([$contact->id])[$contact->id] ?? [];
        if (Lead::query()->where('contact_id', $contact->id)->where('intent', 'sell')->where('created_at', '>=', $now->subYear())->exists()) {
            $out[] = 'Said they might sell';
        }
        if ($contact->lifecycle === Lifecycle::PastClient && $contact->closed_on !== null && $contact->closed_on->lte($now->subYears(self::YEARS))) {
            $years = (int) $contact->closed_on->diffInYears($now);
            $out[] = 'Bought '.$years.' years ago (most owners move after 8 to 10)';
        }

        return array_values(array_unique($out));
    }

    /**
     * The agent's own people with a fresh sign this week (a home value check, lots of browsing, or a new "might sell"),
     * for the morning brief.
     *
     * @return list<int>
     */
    public function freshThisWeek(User $agent): array
    {
        $since = CarbonImmutable::now()->subDays(7);
        $ids = Lead::query()->whereNotNull('contact_id')->where('intent', 'sell')->where('created_at', '>=', $since)->pluck('contact_id')->map(fn ($id): int => (int) $id)->all();
        $ids = array_values(array_unique([...$ids, ...array_keys($this->fromSources(null, $since))]));

        return $ids === [] ? [] : array_values(array_map('intval', Contact::query()->where('owner_user_id', $agent->id)->whereIn('id', $ids)
            ->whereNotIn('lifecycle', [Lifecycle::Archived->value, Lifecycle::UnderContract->value])->pluck('id')->all()));
    }

    /**
     * @param  list<int>|null  $contactIds
     * @return array<int, list<string>>
     */
    private function fromSources(?array $contactIds, ?CarbonImmutable $since = null): array
    {
        $out = [];
        foreach (self::$sources as $source) {
            foreach ($source($contactIds, $since) as $id => $why) {
                $out[(int) $id] = [...($out[(int) $id] ?? []), ...$why];
            }
        }

        return $out;
    }
}
