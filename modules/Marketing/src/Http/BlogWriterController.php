<?php

declare(strict_types=1);

namespace Modules\Marketing\Http;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Ads\Social\SocialPosts;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\TenantContext;
use Modules\Marketing\Content\AutoPublish;
use Modules\Marketing\Content\Cadence;
use Modules\Marketing\Content\DraftCard;
use Modules\Marketing\Content\Publisher;
use Modules\Marketing\Content\Schedule;
use Modules\Marketing\Content\TenantDesk;
use Modules\Marketing\Content\Topics;
use Modules\Sites\Content\MediaLibrary;
use Modules\Sites\Http\Controllers\PageEditorController;
use Modules\Sites\SiteAccess;
use Modules\Sites\SiteSetup;
use stdClass;

/**
 * Settings → AI blog writer (MK4). Owners and staff turn it on, give it ideas and their own words, and approve each
 * post. An agent with their own desk adds ideas and words and sees how their posts are doing; the broker approves.
 * Everything here is this brokerage's own: other brokerages' desks and drafts are never read.
 */
final class BlogWriterController
{
    public function __construct(private readonly TenantDesk $desks, private readonly TenantContext $tenants) {}

    public function index(Request $request, SiteSetup $sites): Response
    {
        $user = self::user($request);
        $manager = SiteAccess::manager($user);
        $own = $this->desks->desk($user->id);
        $mine = $manager ? $this->desks->desks() : ($own !== null ? [$own] : []);
        $ids = array_map(fn (stdClass $d): int => (int) $d->id, $mine);
        $drafts = DB::connection(Connections::control())->table('content_drafts')->where('tenant_id', (int) $this->tenants->id())->whereIn('desk_id', $ids === [] ? [0] : $ids);
        $site = $sites->brokerageSite();
        $info = $site !== null ? (array) $site->info : [];
        $cards = app(DraftCard::class);
        $deskById = collect($mine)->keyBy(fn (stdClass $d): int => (int) $d->id)->all();
        $names = User::query()->whereIn('id', array_filter(array_map(fn (stdClass $d): ?int => $d->user_id !== null ? (int) $d->user_id : null, $mine)))->get(['id', 'first_name', 'last_name'])->mapWithKeys(fn (User $u): array => [$u->id => $u->name]);

        return Inertia::render('settings/blog-writer', [
            'included' => TenantDesk::included($user),
            'manager' => $manager,
            'owner' => $user->kind === UserKind::Owner, // CT2: only the owner can switch on automatic publishing
            'autoTerms' => AutoPublish::TERMS,
            'topicGroups' => self::groups(Topics::TENANT_GROUPS),
            // CT4: the Facebook Pages, Instagram and LinkedIn pages this person may share new posts to.
            'places' => $manager ? array_values(array_map(fn (array $p): array => ['key' => $p['key'], 'channel' => $p['channel'], 'name' => $p['name'], 'brokerage' => $p['brokerage']],
                array_filter(app(SocialPosts::class)->places($user), fn (array $p): bool => in_array($p['channel'], ['facebook', 'instagram', 'linkedin'], true)))) : [],
            'hasSite' => $sites->brokerageSite() !== null,
            'defaults' => ['state' => strtoupper((string) ($info['state'] ?? '')), 'cities' => (string) ($info['area'] ?? '')],
            'states' => Topics::STATES,
            'agents' => $manager ? User::query()->orderBy('first_name')->orderBy('last_name')->limit(500)->get(['id', 'first_name', 'last_name'])->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])->values() : [],
            'desks' => array_map(function (stdClass $d) use ($names): array {
                $inputs = (array) json_decode((string) ($d->inputs ?? '{}'), true);

                return ['id' => (int) $d->id, 'agent' => $d->user_id !== null ? (int) $d->user_id : null, 'author' => $d->user_id !== null ? (string) ($names[(int) $d->user_id] ?? 'Agent') : null,
                    'state' => (string) $d->state, 'mode' => (string) $d->mode, 'level' => (int) $d->level, 'allowance' => Cadence::allowance($d), 'paused' => $d->paused_reason,
                    'auto' => ['on' => AutoPublish::on($d), 'blocked' => AutoPublish::blocked($d), 'since' => $d->auto_at !== null ? (string) $d->auto_at : null],
                    'cities' => implode(', ', (array) json_decode((string) ($d->cities ?? '[]'), true)),
                    'ideas' => implode("\n", (array) ($inputs['ideas'] ?? [])), 'words' => (string) ($inputs['words'] ?? ''),
                    'share' => array_values(array_map('strval', (array) ($inputs['share'] ?? []))),
                    'topics' => array_values(array_map('strval', (array) ($inputs['topics'] ?? []))), 'kinds' => (string) ($inputs['kinds'] ?? 'posts'),
                    'schedule' => Schedule::of($d)];
            }, $mine),
            'drafts' => $drafts->clone()->whereIn('status', ['review', 'skipped'])->where('created_at', '>', now()->subDays(14))->orderBy('status')->orderByDesc('id')->limit(50)->get()
                ->map(fn (stdClass $d): array => ['ulid' => (string) $d->ulid, 'city' => (string) $d->city, 'status' => (string) $d->status, 'title' => (string) $d->title,
                    'description' => (string) $d->description, 'body' => (string) $d->body, 'note' => $d->note, 'faq' => (array) json_decode((string) ($d->faq ?? '[]'), true),
                    'facts' => (array) json_decode((string) ($d->facts ?? '[]'), true), 'created_at' => (string) $d->created_at, 'kind' => (string) $d->kind,
                    // Dec 2026: one approval card: the photo and the social media wording, seen before approving.
                    'photo' => $cards->photoUrl($d), 'cover' => $d->cover,
                    'share_text' => DraftCard::shareText($d, $site, (string) ($deskById[(int) $d->desk_id]->state ?? ($info['state'] ?? ''))),
                    'share_to' => $manager ? DraftCard::shareTo($deskById[(int) $d->desk_id] ?? null, $user) : []])->values(),
            'media' => $manager && $site !== null ? PageEditorController::mediaList($site, app(MediaLibrary::class)) : [],
            'plan' => self::plan($mine, $drafts->clone()),
            'published' => $drafts->clone()->where('status', 'published')->orderByDesc('reviewed_at')->limit(20)->get(['title', 'published_url', 'reviewed_at']),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $d = $request->validate(['mode' => ['nullable', 'in:off,test,live'], 'state' => ['nullable', 'string', 'size:2'], 'cities' => ['nullable', 'string', 'max:800'],
            'ideas' => ['nullable', 'string', 'max:5000'], 'words' => ['nullable', 'string', 'max:3000'], 'agent' => ['nullable', 'integer', 'min:1'],
            'share' => ['nullable', 'array', 'max:20'], 'share.*' => ['string', 'max:200'],
            'topics' => ['nullable', 'array', 'max:100'], 'topics.*' => ['string', 'max:60'], 'kinds' => ['nullable', 'in:posts,community,both'],
            'schedule' => ['nullable', 'array'], 'schedule.every' => ['nullable', 'in:'.implode(',', Schedule::EVERY)], 'schedule.days' => ['nullable', 'array', 'max:2'],
            'schedule.days.*' => ['in:'.implode(',', Schedule::DAYS)], 'schedule.date' => ['nullable', 'string', 'max:4'], 'schedule.time' => ['nullable', 'string', 'max:5']]);
        if ($request->has('topics')) {
            $d['topics'] = (array) ($d['topics'] ?? []);
        }
        if ($request->has('share')) {
            $d['share'] = (array) ($d['share'] ?? []);
        }
        $this->desks->save(self::user($request), $d);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved. It starts at 3 posts a week, each for you to approve; more unlocks as Google indexes them.']);

        return back();
    }

    /** CT2: the owner switches automatic publishing on (after confirming their password and accepting the terms) or off. */
    public function auto(Request $request, int $desk, AutoPublish $auto): RedirectResponse
    {
        $d = $request->validate(['on' => ['required', 'boolean'], 'accept' => ['nullable', 'boolean']]);
        $row = collect($this->desks->desks())->firstWhere('id', $desk);
        abort_if($row === null, 404); // only this brokerage's own desks
        $auto->set($row, (bool) $d['on'], self::user($request), (bool) ($d['accept'] ?? false));
        Inertia::flash('toast', ['type' => 'success', 'message' => $d['on'] ? 'Automatic publishing is on. You will get an email each day something goes live.' : 'Automatic publishing is off. You approve each post again.']);

        return back();
    }

    public function approve(Request $request, string $draft, Publisher $publisher): RedirectResponse
    {
        $d = $request->validate(['title' => ['nullable', 'string', 'max:120'], 'description' => ['nullable', 'string', 'max:300'], 'body' => ['nullable', 'string', 'max:60000'],
            'cover' => ['nullable', 'string', 'size:26'], 'share_text' => ['nullable', 'string', 'max:2000']]);
        $url = $publisher->approveForTenant((int) $this->tenants->id(), $draft, self::user($request), array_filter($d, fn ($v): bool => is_string($v) && $v !== ''));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Published: '.$url]);

        return back();
    }

    /** Dec 2026: the broker changes a draft's photo: another stock photo, or one of the website's own. */
    public function cover(Request $request, string $draft, DraftCard $cards): RedirectResponse
    {
        abort_unless(SiteAccess::manager(self::user($request)), 403);
        $d = $request->validate(['media' => ['nullable', 'string', 'size:26'], 'another' => ['nullable', 'boolean']]);
        if (isset($d['media'])) {
            $cards->choosePhoto($draft, $d['media']);
        } elseif (! $cards->pickPhoto($draft, self::user($request), true)) {
            throw ValidationException::withMessages(['cover' => 'No other photo was found just now. Choose one of your own photos instead.']);
        }

        return back();
    }

    public function reject(Request $request, string $draft, Publisher $publisher): RedirectResponse
    {
        $user = self::user($request);
        abort_unless(SiteAccess::manager($user), 403);
        $d = $request->validate(['why' => ['nullable', 'string', 'max:300']]);
        $publisher->reject($draft, $user, (string) ($d['why'] ?? ''), (int) $this->tenants->id());

        return back();
    }

    /**
     * CT3: topics for the tick-boxes, grouped in their order.
     *
     * @param  array<string, array{0: string, 1: string}>  $groups
     * @return list<array{group: string, topics: list<array{key: string, label: string}>}>
     */
    public static function groups(array $groups): array
    {
        $out = [];
        foreach ($groups as $key => [$group, $label]) {
            $out[$group][] = ['key' => $key, 'label' => $label];
        }

        return array_map(fn (string $g, array $t): array => ['group' => $g, 'topics' => $t], array_keys($out), array_values($out));
    }

    /**
     * Dec 2026, the content plan at a glance: the days each writer writes in the coming week, what waits for approval
     * and what went out this week.
     *
     * @param  list<stdClass>  $desks
     * @return array{coming: list<array{day: string, who: string}>, waiting: int, out: int}
     */
    private static function plan(array $desks, Builder $drafts): array
    {
        $coming = [];
        $names = User::query()->whereIn('id', array_filter(array_map(fn (stdClass $d): ?int => $d->user_id !== null ? (int) $d->user_id : null, $desks)))
            ->get(['id', 'first_name', 'last_name'])->mapWithKeys(fn (User $u): array => [$u->id => $u->name]);
        foreach ($desks as $desk) {
            if (in_array($desk->mode, ['off', null], true) || $desk->paused_reason !== null) {
                continue;
            }
            $who = $desk->user_id !== null ? (string) ($names[(int) $desk->user_id] ?? 'Agent') : 'Brokerage';
            $schedule = Schedule::of($desk);
            if ($schedule['every'] === 'default') {
                $coming[] = ['day' => 'Up to '.Cadence::allowance($desk)['week'].' this week', 'who' => $who];

                continue;
            }
            $zone = Schedule::zone($desk);
            for ($i = 0; $i < 7; $i++) {
                $day = CarbonImmutable::now($zone)->startOfDay()->addDays($i);
                if (Schedule::isDay($schedule, $day, $desk)) {
                    $coming[] = ['day' => $day->format('D j M'), 'who' => $who];
                }
            }
        }

        return ['coming' => array_slice($coming, 0, 21), 'waiting' => $drafts->clone()->where('status', 'review')->count(),
            'out' => $drafts->clone()->where('status', 'published')->where('reviewed_at', '>', now()->subDays(7))->count()];
    }

    private static function user(Request $request): User
    {
        $u = $request->user();
        abort_unless($u instanceof User, 403);

        return $u;
    }
}
