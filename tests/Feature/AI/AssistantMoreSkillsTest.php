<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Modules\AI\Models\AiFeatureRoute;
use Modules\AI\Models\AiModel;
use Modules\AI\Providers\ProviderRegistry;
use Modules\Core\Mcp\McpToolbox;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Inbox\MessageMail;
use Modules\Crm\Models\Message;
use Modules\Crm\Models\PlanEnrollment;
use Modules\Insights\AskYourNumbers;
use Modules\Transactions\Models\Deal;
use Tests\Fixtures\FakeAiProvider;

/* AI-4..6: the assistant sends one message, starts a follow-up plan, reads a deal's documents, asks the numbers, shows
   the broker's risks and checks marketing words: writes only after "Do it", always with the person's own access. */

beforeEach(function (): void {
    Storage::fake('local');
    Notification::fake();
    Mail::fake();
    $this->travelTo(CarbonImmutable::parse('2026-06-01 15:00', 'UTC'));
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create();
    $this->agent = User::factory()->create(['first_name' => 'Pat', 'last_name' => 'Lee']);
    $this->other = User::factory()->create(['first_name' => 'Sam']);
    $this->bella = app(ManageContacts::class)->create(['first_name' => 'Bella', 'last_name' => 'Martinez', 'email' => 'bella@x.test'], $this->agent);
});

function assistantSkill(string $name): RightAllyTool
{
    foreach (app(McpToolbox::class)->all() as $class) {
        $tool = app($class);
        if ($tool->name() === $name) {
            return $tool;
        }
    }
    throw new RuntimeException("No skill {$name}");
}

it('sends one email to one contact only after "Do it", through the inbox checks', function (): void {
    $args = ['contact_id' => $this->bella->ulid, 'channel' => 'email', 'subject' => 'Showing moved', 'message' => 'Hi Bella, the showing moved to 3pm.'];

    $preview = assistantSkill('send_message')->forAssistant($this->agent, $args, false)['preview'];
    expect($preview)->toMatchArray(['to' => 'Bella Martinez', 'can_send' => 'Yes'])->and(Message::query()->count())->toBe(0);
    Mail::assertNothingSent();

    $sent = assistantSkill('send_message')->forAssistant($this->agent, $args, true)['data']['sent'];
    expect($sent['to'])->toBe('Bella Martinez');
    Mail::assertSent(MessageMail::class, fn (MessageMail $m): bool => $m->hasTo('bella@x.test'));
    expect(Message::query()->sole()->body)->toBe('Hi Bella, the showing moved to 3pm.');

    expect(assistantSkill('send_message')->forAssistant($this->agent, ['subject' => null] + $args, true)['error'])->toContain('subject');
    expect(assistantSkill('send_message')->forAssistant($this->other, $args, true)['error'])->toContain('No contact with that id that you can see');
    // A text without consent is refused by the same checks as the inbox.
    expect(assistantSkill('send_message')->forAssistant($this->agent, ['channel' => 'sms'] + $args, false)['preview']['can_send'])->toStartWith('No:');
});

it('starts a follow-up plan by name only after "Do it", and lists the plans when the name is unclear', function (): void {
    $args = ['contact_id' => $this->bella->ulid, 'plan' => 'new online lead'];
    expect(assistantSkill('start_follow_up_plan')->forAssistant($this->agent, $args, false)['preview']['plan'])->toBe('New online lead (10 days)')
        ->and(PlanEnrollment::query()->count())->toBe(0);
    expect(assistantSkill('start_follow_up_plan')->forAssistant($this->agent, $args, true)['data']['started'])
        ->toBe(['contact' => 'Bella Martinez', 'plan' => 'New online lead (10 days)'])->and(PlanEnrollment::query()->count())->toBe(1);
    expect(assistantSkill('start_follow_up_plan')->forAssistant($this->agent, ['plan' => 'zzz'] + $args, true)['error'])->toContain('Which plan?');
});

it('lists a deal\'s documents for the people who work on it, and no one else', function (): void {
    $this->actingAs($this->agent)->post('/deals', ['type' => 'buyer', 'street' => '12 Oak St', 'city' => 'Austin', 'state_code' => 'tx', 'price' => '400000', 'contact' => $this->bella->ulid])->assertRedirect();
    $deal = Deal::query()->latest('id')->firstOrFail();
    $pdf = new FPDF('P', 'pt', 'Letter');
    $pdf->AddPage();
    $pdf->SetFont('Helvetica', '', 12);
    $pdf->Text(72, 60, 'RESIDENTIAL CONTRACT');
    $this->actingAs($this->agent)->post("/deals/{$deal->ulid}/documents", ['file' => UploadedFile::fake()->createWithContent('contract.pdf', $pdf->Output('S'))])->assertSessionHasNoErrors();

    $list = assistantSkill('deal_documents')->forAssistant($this->agent, ['deal_id' => $deal->ulid], true)['data'];
    expect($list['deal'])->toBe('12 Oak St')->and($list['documents'])->toHaveCount(1)->and($list['documents'][0]['name'])->toBe('contract.pdf');
    expect(assistantSkill('deal_documents')->forAssistant($this->agent, ['deal_id' => $deal->ulid, 'document_id' => $list['documents'][0]['document_id']], true)['error'])
        ->toContain('Ask a question');
    expect(assistantSkill('deal_documents')->forAssistant($this->other, ['deal_id' => $deal->ulid], true)['error'])->toContain('No deal with that id');
});

it('shows the risk register to brokers only', function (): void {
    expect(assistantSkill('risk_register')->forAssistant($this->owner, [], true)['data'])->toHaveKeys(['open', 'shown', 'page']);
    expect(assistantSkill('risk_register')->forAssistant($this->agent, [], true))->toHaveKey('error');
});

it('answers questions about the numbers with the real rows', function (): void {
    $model = AiModel::factory()->create(['capabilities' => ['chat']]);
    AiFeatureRoute::query()->create(['feature_key' => AskYourNumbers::FEATURE, 'primary_model_id' => $model->id, 'fallback_model_ids' => [], 'credit_action_key' => 'ai.x']);
    app(ProviderRegistry::class)->fake($model->provider->key, $ai = new FakeAiProvider);
    $ai->respond(json_encode(['subject' => 'contacts', 'columns' => ['nonsense'], 'answer_intro' => 'Your contacts.']));

    $r = assistantSkill('ask_numbers')->forAssistant($this->agent, ['question' => 'how many contacts do I have?'], true)['data'];
    expect($r['intro'])->toBe('Your contacts.')->and($r['total'])->toBe(1);

    $ai->respond(json_encode(['subject' => 'payroll']));
    expect(assistantSkill('ask_numbers')->forAssistant($this->agent, ['question' => 'payroll?'], true)['error'])->toContain('couldn\'t turn that into a report');
});

it('checks marketing words for Fair Housing and the brokerage name, with fixes', function (): void {
    $r = assistantSkill('marketing_check')->forAssistant($this->agent, ['text' => 'Perfect for young families! Call Pat.', 'kind' => 'social'], true)['data'];
    expect($r['ready'])->toBeFalse()->and(collect($r['to_fix'])->pluck('why')->implode(' '))->toContain('Fair Housing')->toContain('brokerage');
});
