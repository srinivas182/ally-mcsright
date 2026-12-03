<?php

declare(strict_types=1);

namespace Modules\AI\Routing;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use Modules\AI\Models\AiFeatureRoute;
use Modules\AI\Models\AiModel;
use Modules\Core\Audit\AuditLogger;

/**
 * HQ's "Use the recommended mix": short, high-volume jobs (website chat, summaries, drafts, captions) on the fast,
 * low-cost model; documents, deals, forms, compliance, numbers and the back-office assistant stay on the main model.
 * The main model becomes the fast model's fallback. Locked routes are never changed; running it again changes nothing.
 */
final class RecommendedMix
{
    /** Features where a fast model answers as well as the main one. */
    public const FAST = [
        'sites.ailly', 'sites.journey_summary', 'sites.closing_brief', 'movewise.ailly',
        'crm.contact_brief', 'crm.reply_draft', 'crm.intents', 'crm.field_fill', 'crm.voice_log', 'crm.quick_add', 'crm.nurture',
        'crm.ai_responder', 'crm.call_summary', 'crm.lead_email',
        'engage.coach', 'engage.checkin_draft', 'engage.checkin_reply', 'network.match', 'network.intro', 'recruiting.outreach',
        'ads.studio_caption', 'ads.studio_reply', 'ads.studio_narration', 'ads.listing_copy',
        'learn.roleplay', 'setup.map_columns', 'setup.describe', 'core.workflow_draft',
    ];

    public const FAST_MODEL = 'claude-haiku-5-5';

    /** @return array{changed: list<string>, kept: list<string>} */
    public function apply(User $by): array
    {
        $fast = AiModel::query()->where('model_id', self::FAST_MODEL)->where('status', 'active')->first()
            ?? throw ValidationException::withMessages(['mix' => 'Add Claude Haiku 5.5 in Models first (it is in the model list), then try again.']);
        $changed = [];
        $kept = [];
        foreach (AiFeatureRoute::query()->whereIn('feature_key', self::FAST)->get() as $route) {
            if ((bool) $route->getAttribute('locked') || (int) $route->primary_model_id === $fast->id) {
                $kept[] = $route->feature_key;

                continue;
            }
            $main = (int) $route->primary_model_id;
            $fallbacks = array_values(array_unique(array_filter([$main, ...array_map('intval', (array) $route->fallback_model_ids)], fn (int $id): bool => $id !== $fast->id)));
            $route->forceFill(['primary_model_id' => $fast->id, 'fallback_model_ids' => $fallbacks])->save();
            $changed[] = $route->feature_key;
        }
        app(AuditLogger::class)->record('ai.routes.recommended_mix', metadata: ['changed' => $changed, 'model' => self::FAST_MODEL], severity: 'notice');

        return ['changed' => $changed, 'kept' => $kept];
    }
}
