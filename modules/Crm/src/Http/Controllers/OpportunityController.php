<?php

declare(strict_types=1);

namespace Modules\Crm\Http\Controllers;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Crm\Actions\Opportunities;
use Modules\Crm\Actions\Pipelines;
use Modules\Crm\Actions\Tags;
use Modules\Crm\ContactVisibility;
use Modules\Crm\CrmAccess;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\Opportunity;
use Modules\Crm\Models\OpportunityView;
use Modules\Crm\Models\Pipeline;
use Modules\Crm\Models\Stage;

/**
 * OP2: CRM › Opportunities. Every card, as a board (one pipeline, stage by stage, with the count and value of each) or a
 * list (all pipelines, with name, email, phone, stage, value, agent, source, last activity and days in stage). Filters:
 * pipeline, stage, agent, source, status, date added and a search by name, email or phone; saved views; and moving,
 * assigning or tagging many cards at once. Agents see the cards of the people they may see; brokers see every card and
 * can filter by agent. Private pipelines show only to their agent.
 */
final class OpportunityController
{
    private const PER_PAGE = 50;

    private const SORTS = ['recent' => 'stage_changed_at', 'value' => 'value_cents', 'close' => 'expected_close', 'added' => 'created_at'];

    public function __construct(private readonly ContactVisibility $visibility, private readonly Pipelines $pipelines, private readonly Opportunities $opportunities) {}

    public function index(Request $request): Response
    {
        $user = self::user($request);
        $all = $this->pipelines->all($user);
        $f = self::filters($request);
        $view = $f['view'] === 'list' ? 'list' : 'board';
        $chosen = $all->firstWhere('ulid', $f['pipeline']);
        $current = $view === 'board' ? ($chosen ?? $all->first()) : $chosen;
        $manager = CrmAccess::manager($user);

        $ids = $all->map(fn (Pipeline $p): int => $p->id)->values()->all();
        $base = $this->filtered($user, $f, $current !== null ? [$current->id] : $ids, $view === 'board');
        $ownerIds = Opportunity::query()->whereIn('pipeline_id', $all->pluck('id'))->whereNotNull('owner_user_id')->distinct()->pluck('owner_user_id');
        $agents = User::query()->whereIn('id', $ownerIds)
            ->orderBy('first_name')->get()->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])->values();
        $names = $agents->pluck('name', 'id');
        $card = fn (Opportunity $o): array => self::card($o, $names->all());

        $board = null;
        $rows = null;
        if ($view === 'board' && $current !== null) {
            $totals = (clone $base)->select('stage_id', DB::raw('count(*) as n'), DB::raw('coalesce(sum(value_cents), 0) as v'))->groupBy('stage_id')->get()->keyBy('stage_id');
            $board = $current->stages->map(function (Stage $s) use ($base, $totals, $card): array {
                $cards = (clone $base)->with('contact')->where('stage_id', $s->id)->orderByDesc('stage_changed_at')->limit(self::PER_PAGE)->get();

                $value = (int) ($totals[$s->id]->v ?? 0);

                return ['ulid' => $s->ulid, 'name' => $s->name, 'outcome' => $s->outcome, 'probability' => $s->probability, 'under_contract' => (bool) $s->under_contract,
                    'count' => (int) ($totals[$s->id]->n ?? 0), 'value_cents' => $value,
                    'forecast_cents' => $s->outcome === null ? (int) round($value * ($s->probability ?? 0) / 100) : null, 'cards' => $cards->map($card)->values()];
            })->values();
        } else {
            $sort = self::SORTS[$f['sort']] ?? 'stage_changed_at';
            $page = (clone $base)->with(['contact', 'stage', 'pipeline'])->orderByDesc($sort)->orderByDesc('id')->paginate(self::PER_PAGE)->withQueryString();
            $rows = ['data' => collect($page->items())->map($card)->values(), 'total' => $page->total(), 'page' => $page->currentPage(), 'pages' => $page->lastPage()];
        }

        return Inertia::render('crm/opportunities', [
            'view' => $view,
            'filters' => $f,
            'pipelines' => $all->map(fn (Pipeline $p): array => ['ulid' => $p->ulid, 'name' => $p->name, 'private' => $p->owner_user_id !== null,
                'stages' => $p->stages->map(fn (Stage $s): array => ['ulid' => $s->ulid, 'name' => $s->name])->values()])->values(),
            'pipeline' => $current !== null ? ['ulid' => $current->ulid, 'name' => $current->name] : null,
            'board' => $board,
            'rows' => $rows,
            'totals' => ['count' => (clone $base)->count(), 'value_cents' => (int) (clone $base)->sum('value_cents'), 'forecast_cents' => $this->forecast($base, $all)],
            'agents' => $manager ? $agents : $agents->where('id', $user->id)->values(),
            'sources' => Opportunity::query()->whereIn('pipeline_id', $all->pluck('id'))->whereNotNull('source')->distinct()->orderBy('source')->pluck('source'),
            'views' => OpportunityView::query()->where(fn ($q) => $q->where('owner_user_id', $user->id)->orWhere('shared', true))->orderBy('name')->get()
                ->map(fn (OpportunityView $v): array => ['ulid' => $v->ulid, 'name' => $v->name, 'filters' => $v->filters, 'mine' => $v->owner_user_id === $user->id])->values(),
            'canAssign' => $manager,
            'assignable' => $manager ? User::query()->where('status', 'active')->whereIn('kind', [UserKind::Owner, UserKind::Staff, UserKind::Agent])->orderBy('first_name')->get()
                ->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])->values() : [],
        ]);
    }

    /** Moves one card (dragging it on the board, or its menu). */
    public function move(Request $request, Opportunity $opportunity): RedirectResponse
    {
        $user = self::user($request);
        $this->guardSee($user, $opportunity);
        $data = $request->validate(['stage' => ['required', 'string', 'size:26']]);
        $this->opportunities->move($opportunity, Stage::query()->where('ulid', $data['stage'])->where('pipeline_id', $opportunity->pipeline_id)->firstOrFail(), $user);

        return back();
    }

    /** A card's title, value, expected close, home and (for brokers) agent. */
    public function update(Request $request, Opportunity $opportunity): RedirectResponse
    {
        $user = self::user($request);
        $this->guardSee($user, $opportunity);
        $data = $request->validate(['title' => ['sometimes', 'nullable', 'string', 'max:120'], 'value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000000'],
            'expected_close' => ['sometimes', 'nullable', 'date'], 'property' => ['sometimes', 'nullable', 'string', 'max:200'], 'owner' => ['sometimes', 'nullable', 'integer']]);
        $in = array_intersect_key($data, array_flip(['title', 'expected_close', 'property']));
        if (array_key_exists('value', $data)) {
            $in['value_cents'] = $data['value'] === null ? null : (int) round((float) $data['value'] * 100);
        }
        if (array_key_exists('owner', $data)) {
            abort_unless(CrmAccess::manager($user), 403);
            $in['owner_user_id'] = $data['owner'] !== null ? $this->agentId((int) $data['owner']) : null;
        }
        $this->opportunities->update($opportunity, $in);

        return back();
    }

    /** Many cards at once: move to a stage (cards in that pipeline), assign an agent (brokers), or tag the people. */
    public function bulk(Request $request, Tags $tags): RedirectResponse
    {
        $user = self::user($request);
        $data = $request->validate(['cards' => ['required', 'array', 'max:200'], 'cards.*' => ['string', 'size:26'], 'action' => ['required', 'in:move,assign,tag'],
            'stage' => ['required_if:action,move', 'nullable', 'string', 'size:26'], 'owner' => ['required_if:action,assign', 'nullable', 'integer'],
            'tag' => ['required_if:action,tag', 'nullable', 'string', 'max:40']]);
        $all = $this->pipelines->all($user);
        $cards = Opportunity::query()->whereIn('ulid', $data['cards'])->whereIn('pipeline_id', $all->pluck('id'))
            ->whereIn('contact_id', $this->visibility->query($user)->select('id'))->get();
        $done = 0;
        if ($data['action'] === 'move') {
            $stage = Stage::query()->where('ulid', (string) $data['stage'])->whereIn('pipeline_id', $all->pluck('id'))->firstOrFail();
            foreach ($cards->where('pipeline_id', $stage->pipeline_id) as $card) {
                $this->opportunities->move($card, $stage, $user);
                $done++;
            }
        } elseif ($data['action'] === 'assign') {
            abort_unless(CrmAccess::manager($user), 403);
            $owner = $this->agentId((int) $data['owner']);
            $done = Opportunity::query()->whereIn('id', $cards->pluck('id'))->update(['owner_user_id' => $owner, 'updated_at' => now()]);
        } else {
            foreach (Contact::query()->whereIn('id', $cards->pluck('contact_id')->unique())->get() as $contact) {
                $tags->attach($contact, (string) $data['tag']);
                $done++;
            }
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => $done === 0 ? 'Nothing changed: choose cards in the right pipeline.' : "Done for {$done}."]);

        return back();
    }

    public function saveView(Request $request): RedirectResponse
    {
        $user = self::user($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'filters' => ['required', 'array'], 'shared' => ['sometimes', 'boolean']]);
        $shared = (bool) ($data['shared'] ?? false) && CrmAccess::manager($user);
        $v = OpportunityView::query()->create(['owner_user_id' => $user->id, 'name' => trim($data['name']), 'shared' => $shared,
            'filters' => array_intersect_key(array_filter($data['filters'], fn ($x): bool => is_scalar($x) && $x !== ''), array_flip(['view', 'pipeline', 'stage', 'agent', 'source', 'status', 'from', 'to', 'q', 'sort']))]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "View \"{$v->name}\" saved."]);

        return back();
    }

    public function deleteView(Request $request, OpportunityView $view): RedirectResponse
    {
        $user = self::user($request);
        abort_unless($view->owner_user_id === $user->id || CrmAccess::manager($user), 404);
        $view->delete();

        return back();
    }

    /**
     * @param  array{view: string, pipeline: string, stage: string, agent: string, source: string, status: string, from: string, to: string, q: string, sort: string}  $f
     * @param  array<int, int>  $pipelineIds
     * @return Builder<Opportunity>
     */
    private function filtered(User $user, array $f, array $pipelineIds, bool $board): Builder
    {
        $q = Opportunity::query()->whereIn('pipeline_id', $pipelineIds)
            ->whereIn('contact_id', $this->visibility->query($user)->select('id'));
        if ($f['stage'] !== '') {
            $q->where('stage_id', Stage::query()->where('ulid', $f['stage'])->whereIn('pipeline_id', $pipelineIds)->value('id') ?? 0);
        }
        if ($f['agent'] === 'me') {
            $q->where('owner_user_id', $user->id);
        } elseif ($f['agent'] === 'none') {
            $q->whereNull('owner_user_id');
        } elseif (ctype_digit($f['agent'])) {
            $q->where('owner_user_id', CrmAccess::manager($user) ? (int) $f['agent'] : $user->id);
        }
        if ($f['source'] !== '') {
            $q->where('source', $f['source']);
        }
        // The board's Closed and Lost columns already show the outcome, so the status filter is for the list.
        if (! $board && in_array($f['status'], ['open', 'won', 'lost'], true)) {
            $q->where('status', $f['status']);
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            if ($f[$k] !== '' && ($d = self::date($f[$k])) !== null) {
                $q->whereDate('created_at', $op, $d);
            }
        }
        if ($f['q'] !== '') {
            $term = mb_strtolower($f['q']);
            $digits = (string) preg_replace('/\D/', '', $f['q']);
            $q->where(fn ($w) => $w->where('title', 'like', '%'.$term.'%')->orWhereIn('contact_id', Contact::query()->select('id')
                ->where(fn ($c) => $c->where('search_name', 'like', '%'.$term.'%')->orWhere('primary_email', 'like', '%'.$term.'%')
                    ->when(strlen($digits) >= 4, fn ($c) => $c->orWhere('primary_phone', 'like', '%'.$digits.'%')))));
        }

        return $q;
    }

    /**
     * OP3: the value of the open cards, each weighted by how likely its stage is to close. An estimate, labelled so.
     *
     * @param  Builder<Opportunity>  $base
     * @param  Collection<int, Pipeline>  $all
     */
    private function forecast(Builder $base, Collection $all): int
    {
        $chance = $all->flatMap(fn (Pipeline $p) => $p->stages)->mapWithKeys(fn (Stage $s): array => [$s->id => $s->outcome === null ? (int) ($s->probability ?? 0) : 0]);
        $sum = 0.0;
        foreach ((clone $base)->where('status', 'open')->select('stage_id', DB::raw('coalesce(sum(value_cents), 0) as v'))->groupBy('stage_id')->get() as $row) {
            $sum += (int) $row->getAttribute('v') * ($chance[$row->stage_id] ?? 0) / 100;
        }

        return (int) round($sum);
    }

    /**
     * @param  array<int, string>  $names
     * @return array<string, mixed>
     */
    private static function card(Opportunity $o, array $names): array
    {
        $c = $o->contact;

        return ['ulid' => $o->ulid, 'title' => $o->title, 'contact' => $c?->ulid, 'name' => $c->name ?? 'Removed contact', 'email' => $c?->primary_email,
            'phone' => $c?->primary_phone, 'pipeline' => $o->relationLoaded('pipeline') ? $o->pipeline?->name : null, 'stage' => $o->relationLoaded('stage') ? $o->stage?->name : null,
            'value_cents' => $o->value_cents, 'expected_close' => $o->expected_close?->toDateString(), 'agent' => $o->owner_user_id !== null ? ($names[$o->owner_user_id] ?? null) : null,
            'source' => $o->source, 'status' => $o->status, 'last_activity' => $c?->last_activity_at?->toDateString(),
            'days_in_stage' => $o->stage_changed_at !== null ? (int) $o->stage_changed_at->diffInDays(now()) : null, 'deal' => $o->deal_id !== null];
    }

    /** @return array{view: string, pipeline: string, stage: string, agent: string, source: string, status: string, from: string, to: string, q: string, sort: string} */
    private static function filters(Request $request): array
    {
        $s = fn (string $k, string $d = ''): string => mb_substr(trim((string) $request->query($k, $d)), 0, 80);

        return ['view' => $s('view', 'board'), 'pipeline' => $s('pipeline'), 'stage' => $s('stage'), 'agent' => $s('agent'), 'source' => $s('source'),
            'status' => $s('status', 'open'), 'from' => $s('from'), 'to' => $s('to'), 'q' => $s('q'), 'sort' => $s('sort', 'recent')];
    }

    private static function date(string $d): ?string
    {
        try {
            return CarbonImmutable::parse($d)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function agentId(int $id): int
    {
        $u = User::query()->whereKey($id)->where('status', 'active')->whereIn('kind', [UserKind::Owner, UserKind::Staff, UserKind::Agent])->first()
            ?? throw ValidationException::withMessages(['owner' => 'Choose someone on your team.']);

        return $u->id;
    }

    private function guardSee(User $user, Opportunity $o): void
    {
        $pipeline = Pipeline::query()->find($o->pipeline_id);
        $contact = Contact::query()->find($o->contact_id);
        abort_unless($pipeline !== null && $contact !== null && $this->pipelines->canSee($user, $pipeline) && $this->visibility->canSee($user, $contact), 404);
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->kind !== UserKind::HqStaff, 403);

        return $user;
    }
}
