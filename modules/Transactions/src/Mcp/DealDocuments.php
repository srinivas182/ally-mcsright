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
use Modules\Transactions\Http\DealController;
use Modules\Transactions\Models\Deal;
use Modules\Transactions\Models\Document;
use Modules\Transactions\Models\DocumentReading;
use Modules\Transactions\Reading\DocIq;
use Modules\Transactions\Reading\Explainer;

/**
 * AI-5: a deal's documents for the assistant: list them, ask one a question (answered only from its pages, with the
 * page quoted), or explain it in plain English or Spanish. Same access as the deal's page.
 */
#[Description('A deal\'s documents: with only a deal id, lists them (document id, name, what it is, whether it has been read). With a document id and a question, answers only from that document with the page quoted ("when is the option period?"). With a document id and explain=true, explains it in plain English or Spanish. Never legal advice.')]
#[IsReadOnly]
final class DealDocuments extends RightAllyTool
{
    protected string $name = 'deal_documents';

    public function schema(JsonSchema $schema): array
    {
        return [
            'deal_id' => $schema->string()->description('The deal id')->required(),
            'document_id' => $schema->string()->description('A document id from the list'),
            'question' => $schema->string()->description('A question about that document'),
            'explain' => $schema->boolean()->description('Explain that document in plain words'),
            'language' => $schema->string()->enum(['en', 'es'])->description('For explain: English or Spanish'),
        ];
    }

    protected function allows(User $user): bool
    {
        return $user->kind !== UserKind::HqStaff;
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        $in = $request->validate(['deal_id' => ['required', 'string', 'size:26'], 'document_id' => ['nullable', 'string', 'size:26'], 'question' => ['nullable', 'string', 'min:3', 'max:500'],
            'explain' => ['nullable', 'boolean'], 'language' => ['nullable', 'in:en,es']]);
        $deal = Deal::query()->where('ulid', $in['deal_id'])->first();
        if ($deal === null || ! DealController::canWork($user, $deal)) {
            throw ValidationException::withMessages(['deal_id' => 'No deal with that id that you can work on.']);
        }
        if (! isset($in['document_id'])) {
            $docs = Document::query()->where('deal_id', $deal->id)->latest('id')->limit(30)->get(['id', 'ulid', 'filename', 'created_at']);
            $read = DocumentReading::query()->whereIn('document_id', $docs->pluck('id'))->get(['document_id', 'status', 'title'])->keyBy('document_id');

            return ['deal' => $deal->street, 'documents' => $docs->map(fn (Document $d): array => ['document_id' => $d->ulid, 'name' => $d->filename,
                'what' => $read->get($d->id)?->title, 'read' => $read->get($d->id)?->status === 'read', 'added' => $d->created_at?->toDateString()])->values()->all()];
        }
        $doc = Document::query()->where('ulid', $in['document_id'])->where('deal_id', $deal->id)->first()
            ?? throw ValidationException::withMessages(['document_id' => 'That document is not on this deal. List the deal\'s documents first.']);
        if (($in['explain'] ?? false) === true) {
            return ['document' => $doc->filename] + app(Explainer::class)->explain($doc, $in['language'] ?? 'en', $user);
        }
        if (! isset($in['question'])) {
            throw ValidationException::withMessages(['question' => 'Ask a question about the document, or set explain to true.']);
        }

        return ['document' => $doc->filename] + app(DocIq::class)->ask($doc, $in['question'], $user);
    }
}
