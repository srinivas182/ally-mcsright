<?php

declare(strict_types=1);

namespace Modules\Crm\Actions;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\TenantContext;
use Modules\Crm\CrmAccess;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\FollowUpPlan;
use Modules\Crm\Models\Opportunity;
use Modules\Crm\Models\Pipeline;
use Modules\Crm\Models\Stage;

/**
 * Pipelines and their stages. The brokerage's pipelines (Buyers and Sellers to start, more as the broker adds them) are
 * set up by owners and staff who manage CRM settings; an agent may also keep private pipelines only they see (OP1),
 * unless the brokerage switched that off. Moving a person to a stage moves their card in that pipeline (Opportunities).
 */
final class Pipelines
{
    private const DEFAULTS = [
        'buyer' => ['Buyers', ['New', 'Nurture', 'Actively searching', 'Showing', 'Offer made', 'Under contract', ['Closed', 'won'], ['Lost', 'lost']]],
        'seller' => ['Sellers', ['New', 'Appointment set', 'Listing signed', 'Active listing', 'Under contract', ['Closed', 'won'], ['Lost', 'lost']]],
    ];

    /** OP1: how likely a card in each starter stage is to close (%); brokers change these per stage. */
    public const PROBABILITY = ['New' => 5, 'Nurture' => 10, 'Actively searching' => 20, 'Showing' => 35, 'Offer made' => 60, 'Appointment set' => 20,
        'Listing signed' => 50, 'Active listing' => 60, 'Working' => 30, 'Under contract' => 85, 'Closed' => 100, 'Lost' => 0];

    /** OP1: the stages a new pipeline starts with, by kind (renamed, added to or removed afterwards). */
    public const STARTER = [
        'buyer' => ['New', 'Nurture', 'Actively searching', 'Showing', 'Offer made', 'Under contract', ['Closed', 'won'], ['Lost', 'lost']],
        'seller' => ['New', 'Appointment set', 'Listing signed', 'Active listing', 'Under contract', ['Closed', 'won'], ['Lost', 'lost']],
        'other' => ['New', 'Working', 'Under contract', ['Closed', 'won'], ['Lost', 'lost']],
    ];

    public const KINDS = ['buyer', 'seller', 'other'];

    /**
     * The pipelines this person works in: the brokerage's and their own private ones (all the brokerage's when no one
     * is given), creating the starter Buyers and Sellers pipelines the first time.
     *
     * @return Collection<int, Pipeline>
     */
    public function all(?User $for = null): Collection
    {
        if (! Pipeline::query()->exists()) {
            // QA3: two pages loading at once made the starter pipelines twice; one at a time, checked again inside.
            Cache::lock('crm:starter-pipelines:'.app(TenantContext::class)->id(), 10)->block(5, fn () => Pipeline::query()->exists() ? null : DB::transaction(function (): void {
                $sort = 0;
                foreach (self::DEFAULTS as $kind => [$name, $stages]) {
                    $pipeline = Pipeline::query()->create(['name' => $name, 'kind' => $kind, 'sort' => $sort++]);
                    $this->starterStages($pipeline, $stages);
                }
            }));
        }

        return Pipeline::query()->with('stages')->where(fn ($q) => $q->whereNull('owner_user_id')->when($for !== null, fn ($q) => $q->orWhere('owner_user_id', $for?->id)))
            ->orderByRaw('owner_user_id is not null')->orderBy('sort')->orderBy('id')->get();
    }

    public function canSee(User $user, Pipeline $pipeline): bool
    {
        return $pipeline->owner_user_id === null || $pipeline->owner_user_id === $user->id;
    }

    /** May this person change this pipeline: the brokerage's for CRM managers, a private one for its agent. */
    public function canChange(User $user, Pipeline $pipeline): bool
    {
        return $pipeline->owner_user_id === null ? CrmAccess::manager($user) : $pipeline->owner_user_id === $user->id;
    }

    /** Whether agents may keep private pipelines (the brokerage's choice, on by default). */
    public function agentsMayOwn(): bool
    {
        $row = DB::connection(Connections::cell())->table('crm_lead_settings')->where('tenant_id', app(TenantContext::class)->id())->first();

        return $row === null || (bool) ($row->agent_pipelines ?? true);
    }

    public function setAgentsMayOwn(bool $on, User $by): void
    {
        $this->guardManager($by);
        DB::connection(Connections::cell())->table('crm_lead_settings')->updateOrInsert(['tenant_id' => app(TenantContext::class)->id()],
            ['agent_pipelines' => $on, 'updated_at' => now(), 'created_at' => now()]);
        app(AuditLogger::class)->record('crm.pipelines.agents_own', metadata: ['on' => $on], severity: 'notice');
    }

    /** A new pipeline with starter stages: the brokerage's (CRM managers), or a private one for the person making it. */
    public function create(string $name, string $kind, bool $private, User $by): Pipeline
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            throw ValidationException::withMessages(['name' => 'Give the pipeline a short name.']);
        }
        if (! in_array($kind, self::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => 'Choose buyers, sellers or other.']);
        }
        if ($private ? ! $this->agentsMayOwn() && ! CrmAccess::manager($by) : ! CrmAccess::manager($by)) {
            throw ValidationException::withMessages(['pipeline' => $private ? 'Your brokerage has switched off private pipelines.' : 'Only owners and staff can add brokerage pipelines.']);
        }
        $this->all();
        $this->guardUniqueName($name, $private ? $by->id : null);

        return DB::transaction(function () use ($name, $kind, $private, $by): Pipeline {
            $pipeline = Pipeline::query()->create(['name' => $name, 'kind' => $kind, 'owner_user_id' => $private ? $by->id : null,
                'sort' => (int) Pipeline::query()->max('sort') + 1]);
            $this->starterStages($pipeline, self::STARTER[$kind]);
            app(AuditLogger::class)->record('crm.pipelines.created', $pipeline, metadata: ['private' => $private], severity: 'info');

            return $pipeline;
        });
    }

    public function renamePipeline(Pipeline $pipeline, string $name, User $by): Pipeline
    {
        $this->guardChange($by, $pipeline);
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            throw ValidationException::withMessages(['name' => 'Give the pipeline a short name.']);
        }
        $this->guardUniqueName($name, $pipeline->owner_user_id, $pipeline->id);
        $pipeline->update(['name' => $name]);

        return $pipeline;
    }

    /** Removes a pipeline that has no open cards (closed and lost cards go with it). The last brokerage pipeline stays. */
    public function deletePipeline(Pipeline $pipeline, User $by): void
    {
        $this->guardChange($by, $pipeline);
        if (Opportunity::query()->where('pipeline_id', $pipeline->id)->where('status', 'open')->exists()) {
            throw ValidationException::withMessages(['pipeline' => 'Move or close the open cards in this pipeline first.']);
        }
        if ($pipeline->owner_user_id === null && Pipeline::query()->whereNull('owner_user_id')->count() <= 1) {
            throw ValidationException::withMessages(['pipeline' => 'Your brokerage needs at least one pipeline.']);
        }
        DB::transaction(function () use ($pipeline): void {
            Contact::query()->where('pipeline_id', $pipeline->id)->update(['pipeline_id' => null, 'stage_id' => null]);
            $pipeline->delete();
        });
        app(AuditLogger::class)->record('crm.pipelines.deleted', metadata: ['name' => $pipeline->name], severity: 'notice');
    }

    /** Moves a person's card in the stage's pipeline (making the card when they have none there). */
    public function move(Contact $contact, Stage $stage, User $by): Contact
    {
        app(Opportunities::class)->moveContact($contact, $stage, $by);

        return $contact->refresh();
    }

    public function addStage(Pipeline $pipeline, string $name, User $by): Stage
    {
        $this->guardChange($by, $pipeline);
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 60) {
            throw ValidationException::withMessages(['name' => 'Give the stage a short name.']);
        }
        if (Stage::query()->where('pipeline_id', $pipeline->id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            throw ValidationException::withMessages(['name' => "This pipeline already has a stage called \"{$name}\"."]);
        }

        // New stages go before the closed/lost stages.
        $firstOutcome = Stage::query()->where('pipeline_id', $pipeline->id)->whereNotNull('outcome')->min('sort');
        $sort = $firstOutcome !== null ? (int) $firstOutcome : (int) Stage::query()->where('pipeline_id', $pipeline->id)->max('sort') + 1;
        Stage::query()->where('pipeline_id', $pipeline->id)->where('sort', '>=', $sort)->increment('sort');

        return Stage::query()->create(['pipeline_id' => $pipeline->id, 'name' => $name, 'sort' => $sort]);
    }

    public function rename(Stage $stage, string $name, User $by): Stage
    {
        return $this->updateStage($stage, ['name' => $name], $by);
    }

    /**
     * A stage's name, likelihood to close (0 to 100, or empty) and whether entering it starts the transaction.
     *
     * @param  array{name?: string, probability?: int|null, under_contract?: bool, entry_task?: string|null, entry_task_days?: int, entry_plan?: string|null}  $in
     */
    public function updateStage(Stage $stage, array $in, User $by): Stage
    {
        $this->guardChange($by, Pipeline::query()->findOrFail($stage->pipeline_id));
        $changes = [];
        if (array_key_exists('name', $in)) {
            $name = trim((string) $in['name']);
            if ($name === '' || mb_strlen($name) > 60) {
                throw ValidationException::withMessages(['name' => 'Give the stage a short name.']);
            }
            if (Stage::query()->where('pipeline_id', $stage->pipeline_id)->whereKeyNot($stage->id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
                throw ValidationException::withMessages(['name' => "This pipeline already has a stage called \"{$name}\"."]);
            }
            $changes['name'] = $name;
        }
        if (array_key_exists('probability', $in)) {
            $p = $in['probability'];
            if ($p !== null && ($p < 0 || $p > 100)) {
                throw ValidationException::withMessages(['probability' => 'Use a number from 0 to 100.']);
            }
            $changes['probability'] = $p;
        }
        if (array_key_exists('under_contract', $in)) {
            if ($in['under_contract'] && $stage->outcome !== null) {
                throw ValidationException::withMessages(['under_contract' => 'Closed and Lost stages cannot be the "Under contract" stage.']);
            }
            $changes['under_contract'] = (bool) $in['under_contract'];
        }
        // OP3: a task for the card's agent when a card enters this stage, and/or a follow-up plan for the person.
        if (array_key_exists('entry_task', $in)) {
            $task = trim((string) $in['entry_task']);
            $changes['entry_task'] = $task === '' ? null : mb_substr($task, 0, 160);
        }
        if (array_key_exists('entry_task_days', $in)) {
            $changes['entry_task_days'] = max(0, min(60, (int) $in['entry_task_days']));
        }
        if (array_key_exists('entry_plan', $in)) {
            $plan = $in['entry_plan'] !== null && $in['entry_plan'] !== '' ? FollowUpPlan::query()->where('ulid', (string) $in['entry_plan'])->where('shared', true)->first() : null;
            if ($in['entry_plan'] !== null && $in['entry_plan'] !== '' && $plan === null) {
                throw ValidationException::withMessages(['entry_plan' => 'Choose a follow-up plan shared with the team.']);
            }
            $changes['entry_plan_id'] = $plan?->id;
        }
        DB::transaction(function () use ($stage, $changes): void {
            // One "Under contract" stage per pipeline.
            if (($changes['under_contract'] ?? false) === true) {
                Stage::query()->where('pipeline_id', $stage->pipeline_id)->whereKeyNot($stage->id)->update(['under_contract' => false]);
            }
            $stage->update($changes);
        });

        return $stage;
    }

    /**
     * @param  list<string>  $stageUlids  in the new order
     */
    public function reorder(Pipeline $pipeline, array $stageUlids, User $by): void
    {
        $this->guardChange($by, $pipeline);
        $stages = Stage::query()->where('pipeline_id', $pipeline->id)->get()->keyBy('ulid');
        if (count($stageUlids) !== $stages->count() || array_diff($stageUlids, $stages->keys()->all()) !== []) {
            throw ValidationException::withMessages(['stages' => 'Include every stage of this pipeline once.']);
        }

        DB::transaction(function () use ($stageUlids, $stages): void {
            foreach ($stageUlids as $i => $ulid) {
                $stages->get($ulid)?->update(['sort' => $i]);
            }
        });
    }

    /**
     * Deletes a stage, moving its cards (and the people shown in it) to another stage of the same pipeline first.
     */
    public function delete(Stage $stage, Stage $moveTo, User $by): void
    {
        $this->guardChange($by, Pipeline::query()->findOrFail($stage->pipeline_id));
        if ($moveTo->pipeline_id !== $stage->pipeline_id || $moveTo->is($stage)) {
            throw ValidationException::withMessages(['move_to' => 'Choose another stage in the same pipeline for its cards.']);
        }
        if ($stage->outcome !== null) {
            throw ValidationException::withMessages(['stage' => 'Closed and Lost stages cannot be deleted.']);
        }

        DB::transaction(function () use ($stage, $moveTo): void {
            $now = CarbonImmutable::now();
            Opportunity::query()->where('stage_id', $stage->id)->update(['stage_id' => $moveTo->id, 'stage_changed_at' => $now,
                'status' => in_array($moveTo->outcome, ['won', 'lost'], true) ? $moveTo->outcome : 'open']);
            Contact::query()->where('stage_id', $stage->id)->update(['stage_id' => $moveTo->id, 'stage_changed_at' => $now]);
            $stage->delete();
        });
    }

    /** @param  list<string|array{0: string, 1: string}>  $stages */
    private function starterStages(Pipeline $pipeline, array $stages): void
    {
        foreach ($stages as $i => $stage) {
            [$stageName, $outcome] = is_array($stage) ? $stage : [$stage, null];
            Stage::query()->create(['pipeline_id' => $pipeline->id, 'name' => $stageName, 'outcome' => $outcome, 'sort' => $i,
                'probability' => self::PROBABILITY[$stageName] ?? null, 'under_contract' => $stageName === 'Under contract']);
        }
    }

    /** Two pipelines with the same name (the brokerage's, or one person's own) would be easy to mix up. */
    private function guardUniqueName(string $name, ?int $ownerId, ?int $except = null): void
    {
        $taken = Pipeline::query()->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->where(fn ($q) => $ownerId === null ? $q->whereNull('owner_user_id') : $q->where('owner_user_id', $ownerId))
            ->when($except !== null, fn ($q) => $q->whereKeyNot($except))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => "There is already a pipeline called \"{$name}\"."]);
        }
    }

    private function guardChange(User $by, Pipeline $pipeline): void
    {
        if (! $this->canChange($by, $pipeline)) {
            throw ValidationException::withMessages(['pipeline' => $pipeline->owner_user_id === null ? 'Only owners and staff can change the brokerage\'s pipelines.'
                : 'Only the agent who made this pipeline can change it.']);
        }
    }

    private function guardManager(User $by): void
    {
        if (! CrmAccess::manager($by)) {
            throw ValidationException::withMessages(['pipeline' => 'Only owners and staff can change pipelines.']);
        }
    }
}
