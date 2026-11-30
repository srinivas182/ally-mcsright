<?php

declare(strict_types=1);

namespace Modules\Marketing\Content;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Support\Connections;
use Modules\Marketing\Notifications\AutoPublished;
use stdClass;
use Throwable;

/**
 * CT2: a content desk that publishes on its own, without a person approving each post. Owner's decision, November
 * 2026, with these safeguards (all enforced here, on the server):
 *
 * - off unless switched on; only a brokerage's owner may switch it on (never staff, never an agent for their own
 *   desk), and only HQ for HQ's desks; a fresh password is asked for first (the route);
 * - the person accepts that they supervise the advertising; who, when and the words are kept on the desk and audited;
 * - it unlocks at level 2 (Trusted: weeks of approved posts that Google indexes) and pauses by itself whenever the
 *   desk drops below it (indexing falls or Search Console warns) or is paused or not live;
 * - only drafts that passed every check reach the review queue, so only those can be published; nothing else changes;
 * - every day that something goes live, the person who switched it on is emailed the links and how to take one down.
 */
final class AutoPublish
{
    public const TERMS = 'I supervise my brokerage\'s advertising. Posts from the AI blog writer will go live on our website without my review.';

    public const TERMS_HQ = 'I am responsible for RightAlly\'s website. Pages and posts from the content desk will go live without a person reviewing them.';

    public const MIN_LEVEL = 2;

    /** Why the desk cannot publish on its own right now, or null when it can. */
    public static function blocked(stdClass $desk): ?string
    {
        return match (true) {
            (int) $desk->level < self::MIN_LEVEL => 'Unlocks at the Trusted level: about 4 weeks of approved posts that Google indexes.',
            $desk->paused_reason !== null => 'Paused: '.$desk->paused_reason,
            $desk->mode !== 'live' => 'Set the writer to Live first.',
            default => null,
        };
    }

    public static function on(stdClass $desk): bool
    {
        return isset($desk->auto_at); // set (not null) while switched on
    }

    /** Switches it on or off for one desk. HQ's desks have tenant 0; a brokerage's desks need its owner. */
    public function set(stdClass $desk, bool $on, User $by, bool $accepted): void
    {
        $hq = (int) $desk->tenant_id === 0;
        if (! $hq && $by->kind !== UserKind::Owner) {
            throw ValidationException::withMessages(['auto' => 'Only the brokerage owner can switch on automatic publishing.']);
        }
        $db = DB::connection(Connections::control())->table('content_desks')->where('id', (int) $desk->id);
        if ($on) {
            if (($why = self::blocked($desk)) !== null) {
                throw ValidationException::withMessages(['auto' => $why]);
            }
            if (! $accepted) {
                throw ValidationException::withMessages(['accept' => 'Tick the box to confirm you supervise what is published.']);
            }
            $db->update(['auto_by' => $by->id, 'auto_at' => now(), 'auto_terms' => $hq ? self::TERMS_HQ : self::TERMS, 'updated_at' => now()]);
        } else {
            $db->update(['auto_by' => null, 'auto_at' => null, 'auto_terms' => null, 'updated_at' => now()]);
        }
        app(AuditLogger::class)->record($on ? 'marketing.content.auto_on' : 'marketing.content.auto_off',
            metadata: ['desk' => (int) $desk->id, 'terms' => $on ? ($hq ? self::TERMS_HQ : self::TERMS) : null], severity: 'notice', tenantId: $hq ? null : (int) $desk->tenant_id);
    }

    /**
     * Publishes the desk's waiting drafts (each already passed every check) as the person who switched it on, then
     * emails them the links. Runs in the desk's tenant context; returns the published addresses.
     *
     * @return list<array{title: string, url: string}>
     */
    public function run(stdClass $desk, Publisher $publisher): array
    {
        $desk = DB::connection(Connections::control())->table('content_desks')->where('id', (int) $desk->id)->first();
        if ($desk === null || ! self::on($desk) || self::blocked($desk) !== null) {
            return [];
        }
        $by = User::query()->find((int) $desk->auto_by);
        $hq = (int) $desk->tenant_id === 0;
        if ($by === null || ! $by->isActive() || (! $hq && $by->kind !== UserKind::Owner)) {
            return []; // the person who accepted has left or changed role: back to approving by hand
        }
        $done = [];
        $drafts = DB::connection(Connections::control())->table('content_drafts')->where('desk_id', (int) $desk->id)->where('status', 'review')->orderBy('id')
            ->limit(Cadence::allowance($desk)['day'])->get();
        foreach ($drafts as $d) {
            try {
                $url = $hq ? $publisher->approve((string) $d->ulid, $by) : $publisher->approveForTenant((int) $desk->tenant_id, (string) $d->ulid, $by);
                $done[] = ['title' => (string) $d->title, 'url' => $url];
                app(AuditLogger::class)->record('marketing.content.auto_published', metadata: ['desk' => (int) $desk->id, 'draft' => (string) $d->ulid, 'url' => $url],
                    severity: 'info', tenantId: $hq ? null : (int) $desk->tenant_id);
            } catch (Throwable $e) {
                report($e); // it stays in the review queue for a person
            }
        }
        if ($done !== []) {
            try {
                $by->notify(new AutoPublished($done, $hq));
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $done;
    }
}
