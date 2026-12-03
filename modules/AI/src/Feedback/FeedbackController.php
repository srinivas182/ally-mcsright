<?php

declare(strict_types=1);

namespace Modules\AI\Feedback;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Thumbs up or down on any AI answer in the back office (AI-2). */
final class FeedbackController
{
    public function store(Request $request, AnswerFeedback $feedback): JsonResponse
    {
        $data = $request->validate(['feature' => ['required', 'string', 'max:80'], 'ref' => ['nullable', 'string', 'max:80'], 'helpful' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:300']]);
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $feedback->record($data['feature'], $data['ref'] ?? null, $user->id, (bool) $data['helpful'], $data['reason'] ?? null);

        return response()->json(['ok' => true]);
    }
}
