<?php

declare(strict_types=1);

namespace Modules\Crm\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Crm\FollowUpPlans;
use Modules\Crm\Models\FollowUpPlan;

/**
 * Puts one contact on a follow-up plan, the same as on the contact's page: only plans the person may use, the same
 * consent rules for each text and email the plan sends, and a reply stops the plan.
 */
#[Description('Start a follow-up plan for one contact, e.g. "put Bella on the new buyer plan". Give the contact id from search_contacts and the plan name; if the name is unclear, the answer lists the plans this person can use.')]
final class StartPlan extends RightAllyTool
{
    protected string $name = 'start_follow_up_plan';

    protected bool $writes = true;

    public function schema(JsonSchema $schema): array
    {
        return [
            'contact_id' => $schema->string()->description('The contact id from search_contacts')->required(),
            'plan' => $schema->string()->description('The plan name, e.g. "New buyer lead"')->required(),
        ];
    }

    protected function allows(User $user): bool
    {
        return $user->kind !== UserKind::HqStaff;
    }

    /** @return array<string, mixed> */
    protected function preview(Request $request, User $user): array
    {
        $c = McpContacts::visible($user, (string) $request->get('contact_id'));
        $plan = self::plan($user, (string) $request->get('plan'));

        return ['action' => 'Start a follow-up plan', 'contact' => trim($c->first_name.' '.$c->last_name), 'plan' => $plan->name,
            'steps' => $plan->steps->count().' step(s); a reply from them stops the plan.'];
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        $in = $request->validate(['contact_id' => ['required', 'string'], 'plan' => ['required', 'string', 'max:120']]);
        $c = McpContacts::visible($user, $in['contact_id']);
        $plan = self::plan($user, $in['plan']);
        app(FollowUpPlans::class)->enroll($c, $plan, $user);

        return ['started' => ['contact' => trim($c->first_name.' '.$c->last_name), 'plan' => $plan->name]];
    }

    private static function plan(User $user, string $name): FollowUpPlan
    {
        $plans = app(FollowUpPlans::class)->plansFor($user)->where('active', true);
        $want = mb_strtolower(trim($name));
        $exact = $plans->first(fn (FollowUpPlan $p): bool => mb_strtolower($p->name) === $want);
        $like = $plans->filter(fn (FollowUpPlan $p): bool => $want !== '' && str_contains(mb_strtolower($p->name), $want));
        $plan = $exact ?? ($like->count() === 1 ? $like->first() : null);
        if (! $plan instanceof FollowUpPlan) {
            throw ValidationException::withMessages(['plan' => 'Which plan? The plans you can use are: '.$plans->pluck('name')->implode('; ').'.']);
        }

        return $plan;
    }
}
