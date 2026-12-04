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
use Modules\Crm\Actions\Pipelines;
use Modules\Crm\Models\Pipeline;
use Modules\Crm\Models\Stage;

/**
 * Moves a contact to another stage of a pipeline, exactly as dragging the card on the pipeline board does (the same
 * visibility rule, the timeline line and the stage-change automations). Deals change status on the deal itself, where
 * the commission is entered, never here.
 */
#[Description('Move a contact (lead or client) to another pipeline stage, e.g. "move Bella to Showing homes". Give the contact id from search_contacts and the stage name; the pipeline name is only needed when two pipelines have a stage of that name. This is for contacts; a deal\'s status (under contract, closed) is changed on the deal itself.')]
final class MoveStage extends RightAllyTool
{
    protected string $name = 'move_contact_stage';

    protected bool $writes = true;

    public function schema(JsonSchema $schema): array
    {
        return [
            'contact_id' => $schema->string()->description('The contact id from search_contacts')->required(),
            'stage' => $schema->string()->description('The stage name, e.g. "Showing homes"')->required(),
            'pipeline' => $schema->string()->description('The pipeline name, only when two pipelines share the stage name'),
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
        [$pipeline, $stage] = self::stage($user, (string) $request->get('stage'), $request->get('pipeline'));

        return ['action' => 'Move to another stage', 'contact' => trim($c->first_name.' '.$c->last_name), 'to' => $pipeline->name.': '.$stage->name];
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        $in = $request->validate(['contact_id' => ['required', 'string'], 'stage' => ['required', 'string', 'max:80'], 'pipeline' => ['nullable', 'string', 'max:80']]);
        $c = McpContacts::visible($user, $in['contact_id']);
        [$pipeline, $stage] = self::stage($user, $in['stage'], $in['pipeline'] ?? null);
        app(Pipelines::class)->move($c, $stage, $user);

        return ['moved' => ['contact' => trim($c->first_name.' '.$c->last_name), 'to' => $pipeline->name.': '.$stage->name]];
    }

    /** @return array{0: Pipeline, 1: Stage} */
    private static function stage(User $user, string $name, mixed $pipelineName): array
    {
        $pipelines = app(Pipelines::class)->all($user);
        $want = mb_strtolower(trim($name));
        $in = is_string($pipelineName) && trim($pipelineName) !== '' ? mb_strtolower(trim($pipelineName)) : null;
        $found = [];
        foreach ($pipelines as $p) {
            if ($in !== null && mb_strtolower($p->name) !== $in) {
                continue;
            }
            foreach ($p->stages as $s) {
                if (mb_strtolower($s->name) === $want) {
                    $found[] = [$p, $s];
                }
            }
        }
        if (count($found) === 1) {
            return $found[0];
        }
        $names = $pipelines->flatMap(fn (Pipeline $p) => $p->stages->map(fn (Stage $s): string => $p->name.': '.$s->name))->implode('; ');
        throw ValidationException::withMessages(['stage' => ($found === [] ? 'No stage called "'.$name.'".' : 'More than one pipeline has a stage called "'.$name.'"; say which pipeline.')
            .' The stages are: '.$names.'.']);
    }
}
