<?php

declare(strict_types=1);

namespace Modules\Forms\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Core\Support\Connections;

/** The brokerage's contract forms, by name, so the assistant can pick the right ones for prepare_forms. */
#[Description('List the brokerage\'s contract forms (form id and name), e.g. to find the buyer representation agreement or the purchase contract before prepare_forms.')]
#[IsReadOnly]
final class ListForms extends RightAllyTool
{
    protected string $name = 'list_forms';

    public function schema(JsonSchema $schema): array
    {
        return ['contains' => $schema->string()->description('Only forms whose name contains this, e.g. "buyer"')];
    }

    protected function allows(User $user): bool
    {
        return $user->kind !== UserKind::HqStaff;
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        $q = DB::connection(Connections::cell())->table('form_templates')->where('active', true)->orderBy('name');
        $contains = trim((string) $request->get('contains', ''));
        if ($contains !== '') {
            $q->where('name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $contains).'%');
        }

        return ['forms' => $q->limit(50)->get(['ulid', 'name'])->map(fn ($r): array => ['form_id' => (string) $r->ulid, 'name' => (string) $r->name])->all()];
    }
}
