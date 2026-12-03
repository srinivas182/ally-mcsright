<?php

declare(strict_types=1);

namespace Modules\Forms\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Core\Support\Connections;
use Modules\Forms\Packets;
use Modules\Transactions\DealAccess;
use Modules\Transactions\Models\Deal;

/**
 * Prepares a deal's contract forms, the same as "New packet" on the deal's Forms page: each form filled from the deal
 * and its client, with a preview link for each. Nothing is sent for signing: the agent checks the forms and sends
 * them from the forms page.
 */
#[Description('Prepare contract forms for a deal, filled from the deal and its client, with a preview link for each form. Give the deal id (from start_deal or my_deals) and the form ids from list_forms. Never sends anything for signing; the agent reviews and sends from the forms page.')]
final class PrepareForms extends RightAllyTool
{
    protected string $name = 'prepare_forms';

    protected bool $writes = true;

    public function schema(JsonSchema $schema): array
    {
        return [
            'deal_id' => $schema->string()->description('The deal id')->required(),
            'form_ids' => $schema->array()->items($schema->string())->description('Form ids from list_forms, in order')->required(),
            'title' => $schema->string()->description('A name for the set, e.g. "Buyer contract"'),
        ];
    }

    protected function allows(User $user): bool
    {
        return $user->kind !== UserKind::HqStaff;
    }

    /** @return array<string, mixed> */
    protected function preview(Request $request, User $user): array
    {
        [$deal, $forms] = self::input($request, $user);

        return ['action' => 'Prepare forms', 'deal' => $deal->street, 'forms' => implode(', ', $forms), 'note' => 'Filled from the deal; nothing is sent for signing.'];
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        [$deal, $forms, $ids] = self::input($request, $user);
        $packet = app(Packets::class)->create($deal, (string) $request->get('title', ''), $ids, $user);
        $db = DB::connection(Connections::cell());
        $p = $db->table('form_packets')->where('ulid', $packet)->first(['id']);
        $rows = $db->table('form_packet_forms')->join('form_templates', 'form_templates.id', '=', 'form_packet_forms.template_id')
            ->where('form_packet_forms.packet_id', (int) ($p->id ?? 0))->orderBy('form_packet_forms.sort')
            ->get(['form_packet_forms.id', 'form_templates.name']);

        return ['prepared' => ['deal' => $deal->street, 'open' => url('/forms/packets/'.$packet),
            'forms' => $rows->map(fn ($r): array => ['name' => (string) $r->name, 'preview' => url('/forms/packets/'.$packet.'/forms/'.$r->id.'/preview')])->all(),
            'next' => 'Check each form, add any missing details, then send for signing from the forms page.']];
    }

    /** @return array{0: Deal, 1: list<string>, 2: list<string>} */
    private static function input(Request $request, User $user): array
    {
        $in = $request->validate(['deal_id' => ['required', 'string', 'size:26'], 'form_ids' => ['required', 'array', 'min:1', 'max:20'], 'form_ids.*' => ['string', 'size:26'],
            'title' => ['nullable', 'string', 'max:160']]);
        $deal = Deal::query()->where('ulid', $in['deal_id'])->first();
        if ($deal === null || ! DealAccess::canSee($user, $deal)) {
            throw ValidationException::withMessages(['deal_id' => 'No deal with that id that you can see.']);
        }
        $ids = array_values(array_unique($in['form_ids']));
        $names = DB::connection(Connections::cell())->table('form_templates')->where('active', true)->whereIn('ulid', $ids)->pluck('name', 'ulid');
        if ($names->count() !== count($ids)) {
            throw ValidationException::withMessages(['form_ids' => 'One of those forms does not exist. Use list_forms to find the form ids.']);
        }

        return [$deal, array_map(fn (string $id): string => (string) $names[$id], $ids), $ids];
    }
}
