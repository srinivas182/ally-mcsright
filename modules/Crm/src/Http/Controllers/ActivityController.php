<?php

declare(strict_types=1);

namespace Modules\Crm\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Modules\AI\Exceptions\InsufficientCredits;
use Modules\Crm\Actions\Timeline;
use Modules\Crm\ContactVisibility;
use Modules\Crm\Models\Activity;
use Modules\Crm\Models\Contact;
use Modules\Crm\Voice\CallNotes;

final class ActivityController
{
    public function __construct(private readonly ContactVisibility $visibility) {}

    public function store(Request $request, Contact $contact, Timeline $timeline): RedirectResponse
    {
        $user = self::user($request);
        abort_unless($this->visibility->canSee($user, $contact), 404);

        $data = $request->validate([
            'type' => ['required', Rule::in(['note', 'call', 'meeting', 'email', 'text'])],
            'body' => ['nullable', 'string', 'max:10000'],
            'subject' => ['nullable', 'string', 'max:200'],
            'outcome' => ['nullable', Rule::in(Activity::CALL_OUTCOMES)],
            'direction' => ['nullable', Rule::in(['in', 'out'])],
            'duration_minutes' => ['nullable', 'integer', 'min:0', 'max:600'],
            'occurred_at' => ['nullable', 'date'],
        ]);

        $timeline->log($contact, $data, $user);

        return back();
    }

    public function pin(Request $request, Activity $activity, Timeline $timeline): RedirectResponse
    {
        abort_unless($this->visibility->canSee(self::user($request), $activity->contact), 404);
        $timeline->togglePin($activity);

        return back();
    }

    /**
     * Dec 2026 (owner's request): call-notes style summary of a long typed or dictated note (meeting notes, a long
     * update): a few lines and the next step, added to the timeline. Only when the agent asks (it uses AI credits).
     */
    public function summarise(Request $request, Activity $activity, CallNotes $notes, Timeline $timeline): RedirectResponse
    {
        $user = self::user($request);
        $contact = $activity->contact;
        abort_unless($this->visibility->canManage($user, $contact), 404);
        $body = trim((string) $activity->body);
        if (! in_array($activity->type, ['note', 'meeting', 'call'], true) || mb_strlen($body) < self::SUMMARY_MIN) {
            throw ValidationException::withMessages(['summary' => 'Only longer notes need a summary.']);
        }
        try {
            $out = $notes->write($contact, $body, 'typed_note', $user->id);
        } catch (InsufficientCredits) {
            throw ValidationException::withMessages(['summary' => 'There aren\'t enough AI credits for a summary right now.']);
        }
        $timeline->system($contact, 'Summary of the '.($activity->type === 'note' ? 'note' : $activity->type).' from '.$activity->occurred_at->format('M j').': '
            .$out['summary'].($out['next_step'] !== '' ? "\nNext step: ".$out['next_step'] : ''));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Summary added to the timeline.']);

        return back();
    }

    /** Notes at least this long get a "Summarise" button. */
    public const SUMMARY_MIN = 300;

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
