<?php

declare(strict_types=1);

namespace Modules\Team\Ideas;

use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Credits\CreditLedger;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Notices\Notices;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Throwable;

/**
 * Owner's request (Dec 2026): ideas from brokers, staff and agents.
 *
 * - Anyone in a brokerage suggests an idea (typed or spoken). A brokerage only ever sees its own people's ideas.
 * - HQ groups the same idea from different people ("Same as"), sets its status (Received, Planned, Building, Released,
 *   Declined) and, for planned work, a public title that everyone can vote on under "What we're building".
 * - Whoever asked is told at every step. When it is released, the first to ask gets HQ's "first" AI credits (500 by
 *   default) and everyone else who asked gets the "others" amount (100); a brokerage is named in What's new only if it
 *   ticked "you can name us".
 */
final class Ideas
{
    public const STATUSES = ['received' => 'Received', 'planned' => 'Planned', 'building' => 'Building', 'released' => 'Released', 'declined' => 'Not planned'];

    public function __construct(private readonly TenantContext $tenants) {}

    private static function db(): ConnectionInterface
    {
        return DB::connection(Connections::control());
    }

    public function submit(User $user, string $body, ?string $page, bool $mayName): string
    {
        $body = trim($body);
        if (mb_strlen($body) < 10) {
            throw ValidationException::withMessages(['body' => 'Tell us a little more: what would you like RightAlly to do?']);
        }
        $ulid = (string) Str::ulid();
        $tenant = $this->tenants->current();
        self::db()->table('ideas')->insert(['ulid' => $ulid, 'tenant_id' => $tenant->id, 'user_id' => $user->id, 'tenant_name' => mb_substr((string) $tenant->name, 0, 150),
            'user_name' => mb_substr((string) $user->name, 0, 150), 'role' => $user->kind->value, 'title' => self::title($body), 'body' => mb_substr($body, 0, 4000),
            'page' => $page !== null ? mb_substr($page, 0, 200) : null, 'may_name' => $mayName, 'status' => 'received', 'created_at' => now(), 'updated_at' => now()]);
        app(AuditLogger::class)->record('ideas.submitted', metadata: ['idea' => $ulid]);

        return $ulid;
    }

    /** The first sentence, up to 80 characters: the title HQ sees first. */
    public static function title(string $body): string
    {
        $parts = preg_split('/(?<=[.!?])\s+|\n/', trim($body)) ?: [''];
        $first = (string) $parts[0];

        return mb_strlen($first) > 80 ? rtrim(mb_substr($first, 0, 77)).'…' : $first;
    }

    /**
     * This person's ideas, newest first, with where each stands.
     *
     * @return array<int, array<string, mixed>>
     */
    public function mine(User $user): array
    {
        return self::db()->table('ideas as i')->leftJoin('ideas as p', 'p.id', '=', 'i.same_as_id')
            ->where('i.tenant_id', $this->tenants->id())->where('i.user_id', $user->id)->orderByDesc('i.id')->limit(100)
            ->get(['i.ulid', 'i.title', 'i.body', 'i.created_at', 'i.credits_given', 'i.status', 'i.hq_note', 'p.status as group_status', 'p.hq_note as group_note'])
            ->map(fn (object $r): array => ['ulid' => (string) $r->ulid, 'title' => (string) $r->title, 'body' => (string) $r->body, 'created_at' => (string) $r->created_at,
                'status' => (string) ($r->group_status ?? $r->status), 'note' => $r->group_note ?? $r->hq_note, 'credits' => (int) $r->credits_given])->values()->all();
    }

    /**
     * "What we're building": HQ's public titles for planned and building work (never anyone's own words), with votes.
     *
     * @return array<int, array{ulid: string, title: string, status: string, votes: int, voted: bool}>
     */
    public function roadmap(User $user): array
    {
        $tenant = $this->tenants->id();
        $rows = self::db()->table('ideas')->whereNull('same_as_id')->whereIn('status', ['planned', 'building'])->whereNotNull('public_title')->orderByRaw("status = 'building' desc")->orderBy('id')->get(['id', 'ulid', 'public_title', 'status']);
        $votes = self::db()->table('idea_votes')->whereIn('idea_id', $rows->pluck('id'))->selectRaw('idea_id, count(*) as n')->groupBy('idea_id')->pluck('n', 'idea_id');
        $mine = self::db()->table('idea_votes')->where('tenant_id', $tenant)->where('user_id', $user->id)->pluck('idea_id')->map(fn ($v): int => (int) $v)->all();

        return $rows->map(fn (object $r): array => ['ulid' => (string) $r->ulid, 'title' => (string) $r->public_title, 'status' => (string) $r->status,
            'votes' => (int) ($votes[$r->id] ?? 0), 'voted' => in_array((int) $r->id, $mine, true)])->values()->all();
    }

    /** A vote for a roadmap item ("I want this too"), or taking it back. */
    public function vote(User $user, string $ulid): void
    {
        $idea = self::db()->table('ideas')->where('ulid', $ulid)->whereNull('same_as_id')->whereIn('status', ['planned', 'building'])->whereNotNull('public_title')->first();
        abort_if($idea === null, 404);
        $key = ['idea_id' => $idea->id, 'tenant_id' => $this->tenants->id(), 'user_id' => $user->id];
        self::db()->table('idea_votes')->where($key)->exists()
            ? self::db()->table('idea_votes')->where($key)->delete()
            : self::db()->table('idea_votes')->insert($key + ['created_at' => now()]);
    }

    /**
     * HQ: every idea that isn't grouped under another, most asked first.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function hqList(string $status = ''): array
    {
        $db = self::db();
        $roots = $db->table('ideas')->whereNull('same_as_id')->when($status !== '', fn ($q) => $q->where('status', $status))->orderByDesc('id')->limit(500)->get();
        $kids = $db->table('ideas')->whereIn('same_as_id', $roots->pluck('id'))->get()->groupBy('same_as_id');
        $votes = $db->table('idea_votes')->whereIn('idea_id', $roots->pluck('id'))->selectRaw('idea_id, count(*) as n')->groupBy('idea_id')->pluck('n', 'idea_id');

        return $roots->map(function (object $r) use ($kids, $votes): array {
            $all = collect([$r])->merge($kids[$r->id] ?? []);

            return ['ulid' => (string) $r->ulid, 'title' => (string) $r->title, 'body' => (string) $r->body, 'status' => (string) $r->status, 'public_title' => $r->public_title,
                'hq_note' => $r->hq_note, 'asks' => $all->count(), 'brokerages' => $all->pluck('tenant_id')->unique()->count(), 'votes' => (int) ($votes[$r->id] ?? 0),
                'from' => $all->map(fn (object $i): array => ['ulid' => (string) $i->ulid, 'who' => $i->user_name.' ('.$i->role.'), '.$i->tenant_name, 'body' => (string) $i->body,
                    'page' => $i->page, 'may_name' => (bool) $i->may_name, 'at' => (string) $i->created_at])->values()->all(),
                'created_at' => (string) $r->created_at];
        })->sortByDesc(fn (array $i): int => $i['asks'] * 1000 + $i['votes'])->values()->all();
    }

    /** HQ: groups an idea (and anything grouped under it) under another. */
    public static function group(string $ulid, string $intoUlid): void
    {
        $db = self::db();
        $idea = $db->table('ideas')->where('ulid', $ulid)->first();
        $into = $db->table('ideas')->where('ulid', $intoUlid)->whereNull('same_as_id')->first();
        if ($idea === null || $into === null || $idea->id === $into->id) {
            throw ValidationException::withMessages(['into' => 'Choose another idea to group it with.']);
        }
        $db->table('ideas')->where('same_as_id', $idea->id)->update(['same_as_id' => $into->id, 'updated_at' => now()]);
        $db->table('ideas')->where('id', $idea->id)->update(['same_as_id' => $into->id, 'updated_at' => now()]);
        foreach ($db->table('idea_votes')->where('idea_id', $idea->id)->get() as $v) {
            $db->table('idea_votes')->insertOrIgnore(['idea_id' => $into->id, 'tenant_id' => $v->tenant_id, 'user_id' => $v->user_id, 'created_at' => $v->created_at]);
        }
        $db->table('idea_votes')->where('idea_id', $idea->id)->delete();
    }

    /**
     * HQ: a new status (and the public title and a note for whoever asked). Everyone who asked is told; on Released they
     * are thanked with AI credits, once.
     */
    public static function update(string $ulid, string $status, ?string $publicTitle, ?string $note, ?User $by): void
    {
        $db = self::db();
        $idea = $db->table('ideas')->where('ulid', $ulid)->whereNull('same_as_id')->first();
        abort_if($idea === null || ! isset(self::STATUSES[$status]), 404);
        $changed = $idea->status !== $status;
        $db->table('ideas')->where('id', $idea->id)->update(['status' => $status, 'public_title' => $publicTitle !== null && trim($publicTitle) !== '' ? mb_substr(trim($publicTitle), 0, 160) : null,
            'hq_note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null, 'released_at' => $status === 'released' ? ($idea->released_at ?? now()) : $idea->released_at, 'updated_at' => now()]);
        app(AuditLogger::class)->record('ideas.status', metadata: ['idea' => $ulid, 'status' => $status]);
        if ($changed) {
            self::tellEveryone((int) $idea->id, $status, $publicTitle ?? (string) $idea->title, $note, $by);
        }
    }

    /** @return array{first_credits: int, others_credits: int} */
    public static function settings(): array
    {
        $row = self::db()->table('idea_settings')->first();

        return ['first_credits' => (int) ($row->first_credits ?? 500), 'others_credits' => (int) ($row->others_credits ?? 100)];
    }

    public static function saveSettings(int $first, int $others): void
    {
        $values = ['first_credits' => max(0, min(100000, $first)), 'others_credits' => max(0, min(100000, $others)), 'updated_at' => now()];
        $t = self::db()->table('idea_settings');
        $t->clone()->exists() ? $t->clone()->update($values) : $t->clone()->insert($values + ['created_at' => now()]);
        app(AuditLogger::class)->record('ideas.settings', metadata: $values, severity: 'notice');
    }

    private static function tellEveryone(int $rootId, string $status, string $title, ?string $note, ?User $by): void
    {
        $db = self::db();
        $people = $db->table('ideas')->where(fn ($q) => $q->where('id', $rootId)->orWhere('same_as_id', $rootId))->orderBy('created_at')->orderBy('id')->get();
        $credits = self::settings();
        foreach ($people->values() as $n => $i) {
            $tenant = Tenant::query()->whereKey((int) $i->tenant_id)->first();
            if ($tenant === null) {
                continue;
            }
            $give = $status === 'released' && (int) $i->credits_given === 0 ? ($n === 0 ? $credits['first_credits'] : $credits['others_credits']) : 0;
            try {
                app(TenantContext::class)->runAs($tenant, function () use ($i, $status, $title, $note, $give, $by, $db): void {
                    $user = User::query()->whereKey((int) $i->user_id)->first();
                    if ($user === null) {
                        return;
                    }
                    if ($give > 0) {
                        app(CreditLedger::class)->add($user->isKind(UserKind::Agent) ? (int) $user->id : null, $give, 'adjust',
                            'Thank you for your idea: '.mb_substr($title, 0, 120), $by, 'idea:'.$i->ulid);
                        $db->table('ideas')->where('id', $i->id)->update(['credits_given' => $give]);
                    }
                    $headline = match ($status) {
                        'planned' => 'Your idea is planned', 'building' => 'We are building your idea', 'released' => 'Your idea is now in RightAlly',
                        'declined' => 'About your idea', default => 'Your idea was received',
                    };
                    app(Notices::class)->add($user, 'idea', $headline, mb_substr($title, 0, 150).($give > 0 ? " · {$give} AI credits added, thank you." : ''), '/ideas');
                    $user->notify(new IdeaMail($headline, $title, $status, $note, $give));
                });
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
