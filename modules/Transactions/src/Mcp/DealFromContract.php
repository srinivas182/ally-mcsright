<?php

declare(strict_types=1);

namespace Modules\Transactions\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Modules\AI\Assistant\AssistantFiles;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Transactions\DealAccess;
use Modules\Transactions\DealIq\Intake;

/**
 * AI-10: a new deal from an attached contract, the same as "Start from a contract" on the deals page: Deal-IQ reads it
 * and the agent checks the address, people, price and dates on the setup page before anything is filled in. Nothing
 * is assumed silently.
 */
#[Description('Start a new deal from a contract the person attached in this chat (PDF or a phone photo). RightAlly reads it (about a minute) and the agent confirms the address, people, price and dates on the setup page. Give the attachment id shown in the message.')]
final class DealFromContract extends RightAllyTool
{
    protected string $name = 'deal_from_contract';

    protected bool $writes = true;

    public function schema(JsonSchema $schema): array
    {
        return ['attachment_id' => $schema->string()->description('The attachment id from "[Attached file: … (attachment id …)]"')->required()];
    }

    protected function allows(User $user): bool
    {
        return in_array($user->kind, [UserKind::Agent, UserKind::Owner, UserKind::Staff], true);
    }

    /** @return array<string, mixed> */
    protected function preview(Request $request, User $user): array
    {
        [$name] = self::input($request, $user);

        return ['action' => 'Start a new deal from a contract', 'file' => $name, 'then' => 'RightAlly reads it, then you check the details on the setup page.'];
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        [$name, $id] = self::input($request, $user);
        $agent = User::query()->findOrFail(DealAccess::actingFor($user));
        $deal = app(Intake::class)->fromFile(app(AssistantFiles::class)->asUpload($user, $id), $agent, $user);

        return ['started' => ['file' => $name, 'deal_id' => $deal->ulid, 'setup' => url('/deals/'.$deal->ulid.'/setup'),
            'next' => 'RightAlly is reading the contract (usually under a minute). Open the setup page to check and confirm the details.']];
    }

    /** @return array{0: string, 1: string} */
    private static function input(Request $request, User $user): array
    {
        $id = (string) $request->validate(['attachment_id' => ['required', 'string', 'size:26']])['attachment_id'];
        $f = app(AssistantFiles::class)->find($user, $id)
            ?? throw ValidationException::withMessages(['attachment_id' => 'That attachment is no longer here. Please attach it again.']);
        if (! in_array($f['mime'], ['application/pdf', 'image/jpeg', 'image/png', 'image/heic'], true)) {
            throw ValidationException::withMessages(['attachment_id' => 'Attach the contract as a PDF or a photo.']);
        }

        return [$f['name'], $id];
    }
}
