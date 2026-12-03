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
use Modules\Transactions\Documents;
use Modules\Transactions\Models\Deal;

/**
 * Files a document the person attached in the assistant onto a deal, the same as uploading it on the deal: DocIQ reads
 * it, files its pages into the checklist and the compliance check runs again. Only in "Your AI Assistant", where
 * people attach files; outside AI apps have no attachments.
 */
#[Description('File a document the person attached in this chat (a contract PDF or a phone photo) on a deal. RightAlly reads it, files each page in the deal\'s checklist and checks the file again; use check_deal_file a minute later to report what is complete or missing. Give the deal id and the attachment id shown in the message.')]
final class AttachToDeal extends RightAllyTool
{
    protected string $name = 'attach_to_deal';

    protected bool $writes = true;

    public function schema(JsonSchema $schema): array
    {
        return [
            'deal_id' => $schema->string()->description('The deal id from my_deals or start_deal')->required(),
            'attachment_id' => $schema->string()->description('The attachment id from "[Attached file: … (attachment id …)]"')->required(),
        ];
    }

    protected function allows(User $user): bool
    {
        return $user->kind !== UserKind::HqStaff;
    }

    /** @return array<string, mixed> */
    protected function preview(Request $request, User $user): array
    {
        [$deal, $name] = self::input($request, $user);

        return ['action' => 'File a document on a deal', 'file' => $name, 'deal' => $deal->street, 'then' => 'RightAlly reads it and checks the file again.'];
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        [$deal, $name, $id] = self::input($request, $user);
        $doc = app(Documents::class)->upload($deal, null, app(AssistantFiles::class)->asUpload($user, $id), 'upload', $user);

        return ['filed' => ['file' => $doc->filename, 'deal' => $deal->street, 'link' => url('/deals/'.$deal->ulid),
            'next' => 'RightAlly is reading it now (usually under a minute). Then check_deal_file says what is complete or missing.']];
    }

    /** @return array{0: Deal, 1: string, 2: string} */
    private static function input(Request $request, User $user): array
    {
        $in = $request->validate(['deal_id' => ['required', 'string', 'size:26'], 'attachment_id' => ['required', 'string', 'size:26']]);
        $deal = Deal::query()->where('ulid', $in['deal_id'])->first();
        if ($deal === null || ! DealAccess::canSee($user, $deal)) {
            throw ValidationException::withMessages(['deal_id' => 'No deal with that id that you can see.']);
        }
        $f = app(AssistantFiles::class)->find($user, $in['attachment_id'])
            ?? throw ValidationException::withMessages(['attachment_id' => 'That attachment is no longer here. Please attach it again.']);

        return [$deal, $f['name'], $in['attachment_id']];
    }
}
