<?php

declare(strict_types=1);

namespace Modules\Transactions\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Transactions\Compliance\Findings;
use Modules\Transactions\DealAccess;
use Modules\Transactions\Deals;
use Modules\Transactions\Models\Deal;
use Modules\Transactions\Models\Document;
use Modules\Transactions\Models\DocumentReading;

/**
 * Whether a deal's file looks complete: the compliance check's open findings (blockers first, each with its fix), the
 * paperwork still missing, and whether recent documents are still being read. Plain findings, never a legal opinion:
 * the broker reviews and approves the file.
 */
#[Description('Check a deal\'s file: what the compliance check found (missing signatures or initials, missing or outdated forms, license or E&O problems), the paperwork still missing, and whether new documents are still being read. Say what looks complete and what to fix; never call it "legally compliant": the broker approves the file.')]
#[IsReadOnly]
final class CheckDealFile extends RightAllyTool
{
    protected string $name = 'check_deal_file';

    public function schema(JsonSchema $schema): array
    {
        return ['deal_id' => $schema->string()->description('The deal id')->required()];
    }

    protected function allows(User $user): bool
    {
        return $user->kind !== UserKind::HqStaff;
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        $id = (string) $request->validate(['deal_id' => ['required', 'string', 'size:26']])['deal_id'];
        $deal = Deal::query()->where('ulid', $id)->first();
        if ($deal === null || ! DealAccess::canSee($user, $deal)) {
            throw ValidationException::withMessages(['deal_id' => 'No deal with that id that you can see.']);
        }
        $f = Findings::forDeal($deal);
        $docs = Document::query()->where('deal_id', $deal->id)->latest('id')->limit(5)->get(['id', 'filename']);
        $reading = DocumentReading::query()->whereIn('document_id', $docs->pluck('id'))->where('status', 'queued')->count();

        return ['deal' => $deal->street, 'broker_ready_score' => $f['score'],
            'still_reading' => $reading > 0 ? $reading.' document(s) are still being read; check again in a minute.' : null,
            'to_fix' => array_map(fn (array $x): array => ['how_serious' => $x['severity'], 'what' => $x['message'], 'fix' => $x['fix']], $f['open']),
            'missing_paperwork' => app(Deals::class)->missing($deal), 'recent_documents' => $docs->pluck('filename')->all(),
            'note' => 'These are RightAlly\'s checks, not a legal opinion. The broker reviews and approves the file.', 'link' => url('/deals/'.$deal->ulid)];
    }
}
