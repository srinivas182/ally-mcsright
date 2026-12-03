<?php

declare(strict_types=1);

namespace Modules\AI\Feedback;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\AI\FeatureCatalog;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\TenantContext;

/**
 * Thumbs up or down on an AI answer, from anyone who saw it (AI-2). One vote per person per answer; a second vote
 * changes the first. Only declared AI features can be rated.
 */
final class AnswerFeedback
{
    public function __construct(private readonly TenantContext $tenants, private readonly FeatureCatalog $catalog) {}

    public function record(string $feature, ?string $ref, ?int $userId, bool $helpful, ?string $reason = null): void
    {
        if (! array_key_exists($feature, $this->catalog->all())) {
            throw ValidationException::withMessages(['feature' => 'Unknown AI feature.']);
        }
        $ref = $ref !== null ? mb_substr($ref, 0, 80) : null;
        DB::connection(Connections::cell())->table('ai_answer_feedback')->updateOrInsert(
            ['tenant_id' => $this->tenants->id(), 'feature_key' => $feature, 'ref' => $ref, 'user_id' => $userId],
            ['helpful' => $helpful, 'reason' => $reason !== null && trim($reason) !== '' ? mb_substr(trim(strip_tags($reason)), 0, 300) : null, 'created_at' => now()],
        );
    }
}
