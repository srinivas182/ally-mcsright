<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Modules\AI\Assistant\AssistantFiles;
use Modules\AI\Contracts\ProviderAdapter;
use Modules\AI\Contracts\TranscriptionAdapter;
use Modules\AI\Data\ProviderRequest;
use Modules\AI\Data\ProviderResponse;
use Modules\AI\Models\AiFeatureRoute;
use Modules\AI\Models\AiModel;
use Modules\AI\Models\AiProvider;
use Modules\AI\Providers\ProviderRegistry;
use Modules\Core\Mcp\McpToolbox;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Models\Activity;
use Modules\Crm\Models\Task;
use Modules\Crm\Voice\CallNotes;
use Modules\Crm\VoiceUpdates;
use Tests\Fixtures\FakeAiProvider;

/* AI-9: the assistant books an appointment in the person's open times and turns a voice note or call recording into
   notes on the contact; both preview first and run only after "Do it". */

beforeEach(function (): void {
    // Wednesday 10:00 in Chicago.
    $this->travelTo(CarbonImmutable::parse('2026-06-03 15:00', 'UTC'));
    Storage::fake('local');
    Notification::fake();
    $this->tenant = $this->onTenantHost('acme');
    $this->agent = User::factory()->create(['first_name' => 'Pat', 'last_name' => 'Lee']);
    $this->other = User::factory()->create(['first_name' => 'Sam']);
    $this->bella = app(ManageContacts::class)->create(['first_name' => 'Bella', 'last_name' => 'Martinez', 'email' => 'bella@x.test'], $this->agent);
});

function crmSkill(string $name): RightAllyTool
{
    foreach (app(McpToolbox::class)->all() as $class) {
        $tool = app($class);
        if ($tool->name() === $name) {
            return $tool;
        }
    }
    throw new RuntimeException("No skill {$name}");
}

it('books an appointment only in the agent\'s open times, after "Do it"', function (): void {
    $this->actingAs($this->agent)->post('/settings/availability', ['enabled' => true, 'slot_minutes' => 30, 'notice_hours' => 2,
        'hours' => ['mon' => [], 'tue' => [], 'wed' => [['09:00', '14:00']], 'thu' => [], 'fri' => [], 'sat' => [], 'sun' => []]])->assertSessionHasNoErrors();
    $args = ['contact_id' => $this->bella->ulid, 'kind' => 'showing', 'time' => '2026-06-03 12:00', 'notes' => '12 Oak St'];

    expect(crmSkill('book_appointment')->forAssistant($this->agent, $args, false)['preview'])->toMatchArray(['with' => 'Bella Martinez', 'when' => 'Wed Jun 3, 12:00 PM CDT'])
        ->and(Task::query()->count())->toBe(0);

    $booked = crmSkill('book_appointment')->forAssistant($this->agent, $args, true)['data']['booked'];
    expect($booked['when'])->toBe('Wed Jun 3, 12:00 PM CDT');
    $task = Task::query()->sole();
    expect($task->title)->toBe('A showing with Bella Martinez')->and($task->contact_id)->toBe($this->bella->id)->and($task->assigned_to)->toBe($this->agent->id)
        ->and(Activity::query()->where('contact_id', $this->bella->id)->pluck('body')->implode(' '))->toContain('Booked a showing for Wed Jun 3, 12:00 PM CDT');

    // Taken now, and 8am is before notice: both refused with the next open times.
    expect(crmSkill('book_appointment')->forAssistant($this->agent, $args, true)['error'])->toContain('Next open times: Wed Jun 3, 1:00 PM');
    expect(crmSkill('book_appointment')->forAssistant($this->other, $args, true)['error'])->toContain('No contact with that id that you can see');
});

it('turns an attached voice note into notes on the contact, with a follow-up task, after "Do it"', function (): void {
    $model = AiModel::factory()->create(['capabilities' => ['chat', 'transcribe']]);
    foreach ([VoiceUpdates::TRANSCRIBE, CallNotes::FEATURE] as $feature) {
        AiFeatureRoute::query()->create(['feature_key' => $feature, 'primary_model_id' => $model->id, 'fallback_model_ids' => [], 'credit_action_key' => 'ai.x']);
    }
    $chat = (new FakeAiProvider)->respond((string) json_encode(['summary' => 'Bella loved 12 Oak St and wants a second showing.', 'next_step' => 'Book a second showing', 'follow_up' => 'tomorrow']));
    $both = new class($chat) implements ProviderAdapter, TranscriptionAdapter
    {
        public int $heard = 0;

        public function __construct(private readonly FakeAiProvider $chat) {}

        public function send(AiProvider $provider, ProviderRequest $request): ProviderResponse
        {
            return $this->chat->send($provider, $request);
        }

        public function transcribe(AiProvider $provider, string $modelId, string $audio, string $mimeType, ?string $language, int $timeoutSeconds): ProviderResponse
        {
            $this->heard++;

            return new ProviderResponse('Just showed Bella 12 Oak, she loved it, wants to come back with her husband.', 0, 0);
        }
    };
    app(ProviderRegistry::class)->fake($model->provider->key, $both);
    $file = app(AssistantFiles::class)->store($this->agent, UploadedFile::fake()->createWithContent('note.webm', str_repeat('a', 2048))->mimeType('audio/webm'));
    $args = ['contact_id' => $this->bella->ulid, 'attachment_id' => $file['id'], 'kind' => 'voice_note'];

    expect(crmSkill('summarise_recording')->forAssistant($this->agent, $args, false)['preview'])
        ->toMatchArray(['summary' => 'Bella loved 12 Oak St and wants a second showing.', 'follow_up_task' => 'tomorrow'])
        ->and(Task::query()->count())->toBe(0);

    $saved = crmSkill('summarise_recording')->forAssistant($this->agent, $args, true)['data']['saved'];
    expect($saved['follow_up_task'])->toBeTrue()->and($both->heard)->toBe(1) // heard and summarised once for preview and save
        ->and(Activity::query()->where('contact_id', $this->bella->id)->pluck('body')->implode(' '))->toContain('Bella loved 12 Oak St')
        ->and(Task::query()->sole()->title)->toBe('Book a second showing');

    // Someone else's attachment, or a document, is refused.
    expect(crmSkill('summarise_recording')->forAssistant($this->other, $args, true))->toHaveKey('error');
    $pdf = app(AssistantFiles::class)->store($this->agent, UploadedFile::fake()->createWithContent('x.pdf', "%PDF-1.4\n%%EOF")->mimeType('application/pdf'));
    expect(crmSkill('summarise_recording')->forAssistant($this->agent, ['attachment_id' => $pdf['id']] + $args, true)['error'])->toContain('Attach the recording again');
});
