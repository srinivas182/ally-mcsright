<?php

declare(strict_types=1);

namespace Modules\Transactions\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Transactions\DealAccess;
use Modules\Transactions\Models\Deal;
use Modules\Transactions\Models\Document;
use Modules\Transactions\Repairs\RepairRequests;

/**
 * AI-10: reads an inspection report on a deal into a draft repair request, the same as on the deal's Repairs page:
 * the findings with their page, safety first. The agent picks what to ask for and the amounts there (the AI never
 * prices repairs), and only then is an amendment drafted.
 */
#[Description('Read an inspection report on a deal into a draft repair request: the inspector\'s findings with their page, safety issues first. The agent then picks repairs or credits on the Repairs page (the AI never prices repairs). Give the deal id and the document id from deal_documents.')]
final class InspectionRepairs extends RightAllyTool
{
    protected string $name = 'inspection_repairs';

    protected bool $writes = true;

    public function schema(JsonSchema $schema): array
    {
        return [
            'deal_id' => $schema->string()->description('The deal id from my_deals')->required(),
            'document_id' => $schema->string()->description('The inspection report\'s document id from deal_documents')->required(),
        ];
    }

    protected function allows(User $user): bool
    {
        return $user->kind !== UserKind::HqStaff;
    }

    /** @return array<string, mixed> */
    protected function preview(Request $request, User $user): array
    {
        [$deal, $doc] = self::input($request, $user);

        return ['action' => 'Read the inspection report into a draft repair request', 'deal' => $deal->street, 'report' => $doc->filename,
            'then' => 'You choose repairs or credits, and the amounts, on the Repairs page.'];
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        [$deal, $doc] = self::input($request, $user);
        $repairs = app(RepairRequests::class);
        $r = $repairs->find($deal, $repairs->start($deal, $doc, $user));
        $items = (array) json_decode((string) ($r->items ?? '[]'), true);
        if ($r->status === 'failed') {
            throw ValidationException::withMessages(['document_id' => 'I couldn\'t read findings from that report. Open the Repairs page to add them yourself.']);
        }

        return ['deal' => $deal->street, 'findings' => array_map(fn ($i): array => is_array($i) ? array_intersect_key($i, array_flip(['category', 'title', 'location', 'page', 'quote'])) : [],
            array_slice($items, 0, 40)), 'count' => count($items), 'page' => url('/deals/'.$deal->ulid.'/repairs')];
    }

    /** @return array{0: Deal, 1: Document} */
    private static function input(Request $request, User $user): array
    {
        $in = $request->validate(['deal_id' => ['required', 'string', 'size:26'], 'document_id' => ['required', 'string', 'size:26']]);
        $deal = Deal::query()->where('ulid', $in['deal_id'])->first();
        if ($deal === null || ! DealAccess::canSee($user, $deal)) {
            throw ValidationException::withMessages(['deal_id' => 'No deal with that id that you can see.']);
        }
        $doc = Document::query()->where('deal_id', $deal->id)->where('ulid', $in['document_id'])->first()
            ?? throw ValidationException::withMessages(['document_id' => 'No document with that id on this deal.']);

        return [$deal, $doc];
    }
}
