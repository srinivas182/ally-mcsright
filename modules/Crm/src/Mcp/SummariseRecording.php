<?php

declare(strict_types=1);

namespace Modules\Crm\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Modules\AI\AiGateway;
use Modules\AI\Assistant\AssistantFiles;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Crm\Models\Contact;
use Modules\Crm\Voice\CallNotes;
use Modules\Crm\VoiceUpdates;

/**
 * AI-9: a voice note or a call recording the person attached, summarised onto one contact: the same notes as a
 * recorded call (summary, next step, a follow-up task when one was agreed, Do Not Call when they asked). The preview
 * shows the summary before anything is saved; the recording itself is never kept on the contact. A call recording
 * must only be attached when everyone on the call agreed to be recorded.
 */
#[Description('Summarise an attached voice note or call recording onto one contact: a summary and next step on their timeline, and a follow-up task when one was agreed. Give the contact id from search_contacts, the attachment id, and whether it is a voice_note or a call. Only attach a call recording if everyone on the call agreed to be recorded.')]
final class SummariseRecording extends RightAllyTool
{
    protected string $name = 'summarise_recording';

    protected bool $writes = true;

    public function schema(JsonSchema $schema): array
    {
        return [
            'contact_id' => $schema->string()->description('The contact id from search_contacts')->required(),
            'attachment_id' => $schema->string()->description('The id of the attached recording')->required(),
            'kind' => $schema->string()->enum(['voice_note', 'call'])->description('voice_note (your own note) or call (a recorded call with them)'),
        ];
    }

    protected function allows(User $user): bool
    {
        return in_array($user->kind, [UserKind::Agent, UserKind::Owner, UserKind::Staff], true);
    }

    /** @return array<string, mixed> */
    protected function preview(Request $request, User $user): array
    {
        [$contact, $kind, $notes] = $this->notes($request, $user);

        return ['action' => 'Save these notes to '.trim($contact->first_name.' '.$contact->last_name), 'summary' => $notes['summary'], 'next_step' => $notes['next_step'],
            'follow_up_task' => $notes['follow_up'] === 'none' ? 'none' : str_replace('_', ' ', $notes['follow_up']),
            'do_not_call' => $notes['stop_calls'] ? 'They asked not to be called again: Do Not Call will be turned on.' : 'no change',
            'reminder' => $kind === 'call' ? 'Only save a call recording if everyone on the call agreed to be recorded.' : null];
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        [$contact, $kind, $notes] = $this->notes($request, $user);
        app(CallNotes::class)->deliver($contact, $notes, $user, $kind === 'call' ? 'Recorded call' : 'Voice note', logAsCall: $kind === 'call');
        Cache::forget(self::key($user, (string) $request->get('attachment_id')).':'.$contact->id.':'.$kind);

        return ['saved' => ['contact' => trim($contact->first_name.' '.$contact->last_name), 'summary' => $notes['summary'], 'follow_up_task' => $notes['follow_up'] !== 'none' && ! $notes['stop_calls']]];
    }

    /** @return array{0: Contact, 1: string, 2: array{summary: string, next_step: string, follow_up: string, wants_agent: bool, stop_calls: bool}} */
    private function notes(Request $request, User $user): array
    {
        $in = $request->validate(['contact_id' => ['required', 'string'], 'attachment_id' => ['required', 'string', 'max:40'], 'kind' => ['nullable', 'in:voice_note,call']]);
        $contact = McpContacts::visible($user, $in['contact_id']);
        $kind = (string) ($in['kind'] ?? 'voice_note');
        $file = app(AssistantFiles::class)->find($user, $in['attachment_id']);
        if ($file === null || ! in_array($file['mime'], AssistantFiles::AUDIO, true)) {
            throw ValidationException::withMessages(['attachment_id' => 'Attach the recording again (a voice note or call recording, up to 25 MB).']);
        }
        // Transcribed and summarised once, so the preview and "Do it" save the same notes.
        $notes = Cache::remember(self::key($user, $in['attachment_id']).':'.$contact->id.':'.$kind, now()->addHours(AssistantFiles::KEEP_HOURS), function () use ($file, $user, $contact, $kind, $in): array {
            $text = app(AiGateway::class)->transcribe(VoiceUpdates::TRANSCRIBE, (string) Storage::disk('local')->get($file['path']), $file['mime'], 'assistant-recording:'.$in['attachment_id'], $user->id);
            if (trim($text) === '') {
                throw ValidationException::withMessages(['attachment_id' => 'I couldn\'t hear anything in that recording.']);
            }

            return app(CallNotes::class)->write($contact, $text, $kind === 'call' ? 'recorded' : 'voice_note', $user->id);
        });

        return [$contact, $kind, $notes];
    }

    private static function key(User $user, string $attachment): string
    {
        return 'assistant-recording:'.$user->tenant_id.':'.$user->id.':'.$attachment;
    }
}
