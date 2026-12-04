<?php

declare(strict_types=1);

namespace Modules\Crm\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Crm\Actions\Pipelines;
use Modules\Crm\CrmAccess;
use Modules\Crm\Models\FollowUpPlan;
use Modules\Crm\Models\Opportunity;
use Modules\Crm\Models\Pipeline;
use Modules\Crm\Models\Stage;

/**
 * OP1: CRM › Pipelines. The brokerage's pipelines and stages (owners and staff who manage CRM settings) and an agent's
 * own private pipelines: add a pipeline, rename, reorder and delete stages (moving their cards), how likely each stage
 * is to close, and which stage means "Under contract" (entering it starts the transaction).
 */
final class PipelineSetupController
{
    public function __construct(private readonly Pipelines $pipelines) {}

    public function index(Request $request): Response
    {
        $user = self::user($request);
        $all = $this->pipelines->all($user);
        $plans = FollowUpPlan::query()->where('shared', true)->where('active', true)->orderBy('name')->get();
        $open = Opportunity::query()->whereIn('pipeline_id', $all->pluck('id'))->where('status', 'open')
            ->select('stage_id', DB::raw('count(*) as n'))->groupBy('stage_id')->pluck('n', 'stage_id');

        return Inertia::render('crm/pipelines', [
            'pipelines' => $all->map(fn (Pipeline $p): array => ['ulid' => $p->ulid, 'name' => $p->name, 'kind' => $p->kind, 'private' => $p->owner_user_id !== null,
                'canChange' => $this->pipelines->canChange($user, $p),
                'stages' => $p->stages->map(fn (Stage $s): array => ['ulid' => $s->ulid, 'name' => $s->name, 'outcome' => $s->outcome, 'probability' => $s->probability,
                    'under_contract' => (bool) $s->under_contract, 'open' => (int) ($open[$s->id] ?? 0), 'entry_task' => $s->entry_task, 'entry_task_days' => $s->entry_task_days,
                    'entry_plan' => $s->entry_plan_id !== null ? ($plans->firstWhere('id', $s->entry_plan_id)?->ulid) : null])->values()])->values(),
            'plans' => $plans->map(fn (FollowUpPlan $p): array => ['ulid' => $p->ulid, 'name' => $p->name])->values(),
            'canManage' => CrmAccess::manager($user),
            'agentsMayOwn' => $this->pipelines->agentsMayOwn(),
            'canMakePrivate' => $this->pipelines->agentsMayOwn() || CrmAccess::manager($user),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'kind' => ['required', 'in:'.implode(',', Pipelines::KINDS)], 'private' => ['boolean']]);
        $p = $this->pipelines->create($data['name'], $data['kind'], (bool) ($data['private'] ?? false), self::user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => "Pipeline \"{$p->name}\" added with starter stages."]);

        return back();
    }

    public function update(Request $request, Pipeline $pipeline): RedirectResponse
    {
        $user = self::user($request);
        abort_unless($this->pipelines->canSee($user, $pipeline), 404);
        $data = $request->validate(['name' => ['required', 'string', 'max:80']]);
        $this->pipelines->renamePipeline($pipeline, $data['name'], $user);

        return back();
    }

    public function destroy(Request $request, Pipeline $pipeline): RedirectResponse
    {
        $user = self::user($request);
        abort_unless($this->pipelines->canSee($user, $pipeline), 404);
        $this->pipelines->deletePipeline($pipeline, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Pipeline \"{$pipeline->name}\" removed."]);

        return back();
    }

    public function updateStage(Request $request, Stage $stage): RedirectResponse
    {
        $user = self::user($request);
        abort_unless($this->pipelines->canSee($user, Pipeline::query()->findOrFail($stage->pipeline_id)), 404);
        $data = $request->validate(['name' => ['sometimes', 'string', 'max:60'], 'probability' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
            'under_contract' => ['sometimes', 'boolean'], 'entry_task' => ['sometimes', 'nullable', 'string', 'max:160'], 'entry_task_days' => ['sometimes', 'integer', 'min:0', 'max:60'],
            'entry_plan' => ['sometimes', 'nullable', 'string', 'size:26']]);
        $this->pipelines->updateStage($stage, $data, $user);

        return back();
    }

    public function agents(Request $request): RedirectResponse
    {
        $data = $request->validate(['on' => ['required', 'boolean']]);
        $this->pipelines->setAgentsMayOwn((bool) $data['on'], self::user($request));

        return back();
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->kind !== UserKind::HqStaff && $user->kind !== UserKind::Assistant, 403);

        return $user;
    }
}
