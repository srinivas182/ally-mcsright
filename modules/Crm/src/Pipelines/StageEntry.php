<?php

declare(strict_types=1);

namespace Modules\Crm\Pipelines;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Actions\Tasks;
use Modules\Crm\Actions\Timeline;
use Modules\Crm\Events\OpportunityStageChanged;
use Modules\Crm\FollowUpPlans;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\FollowUpPlan;
use Modules\Crm\Models\Opportunity;
use Modules\Crm\Models\Stage;

/**
 * OP3: when a card enters a stage, what the broker set up for that stage happens: a task for the card's agent (due
 * that day or so many days later) and/or the person starts a follow-up plan. Never stops the move itself; a plan that
 * cannot start (texting not allowed yet, already on it) is noted on the person's timeline instead.
 */
final class StageEntry
{
    public function __construct(private readonly Tasks $tasks, private readonly FollowUpPlans $plans, private readonly Timeline $timeline) {}

    public function handle(OpportunityStageChanged $e): void
    {
        if ($e->fromStageId === $e->toStageId) {
            return;
        }
        $stage = Stage::query()->find($e->toStageId);
        $card = Opportunity::query()->find($e->opportunityId);
        if ($stage === null || $card === null || ($stage->entry_task === null && $stage->entry_plan_id === null)) {
            return;
        }
        $contact = Contact::query()->find($card->contact_id);
        $by = User::query()->find($card->owner_user_id ?? $e->byUserId ?? $contact?->owner_user_id);
        if ($contact === null || ! $by instanceof User) {
            return;
        }
        try {
            if ($stage->entry_task !== null) {
                $tz = $by->timezone !== null && $by->timezone !== '' ? $by->timezone : 'America/New_York';
                $this->tasks->create($contact, $stage->entry_task_days > 0
                    ? ['title' => $stage->entry_task, 'due_at' => CarbonImmutable::now($tz)->addDays($stage->entry_task_days)->setTime(9, 0)->toDateTimeString()]
                    : ['title' => $stage->entry_task, 'due' => 'today'], $by);
            }
            $plan = $stage->entry_plan_id !== null ? FollowUpPlan::query()->find($stage->entry_plan_id) : null;
            if ($plan !== null) {
                try {
                    $this->plans->enroll($contact, $plan, $by);
                } catch (ValidationException $x) {
                    $this->timeline->system($contact, "Moved to {$stage->name}, but the plan \"{$plan->name}\" did not start: ".implode(' ', $x->validator->errors()->all()));
                }
            }
        } catch (\Throwable $x) {
            report($x);
        }
    }
}
