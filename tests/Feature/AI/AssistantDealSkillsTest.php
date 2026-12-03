<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Modules\Compensation\Actions\ManagePlans;
use Modules\Compensation\Enums\PlanType;
use Modules\Core\Mcp\McpToolbox;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Actions\Pipelines;
use Modules\Forms\Templates;
use Modules\Transactions\Jobs\ReadDocument;
use Modules\Transactions\Models\Deal;
use Modules\Transactions\Models\Document;

/* The assistant moves a lead along the pipeline, starts a buyer deal and prepares its contract forms with previews:
   each only after "Do it", with the person's own access, never sending anything for signing. */

beforeEach(function (): void {
    Storage::fake('local');
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-06-01 09:00'));
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create();
    $this->agent = User::factory()->create(['first_name' => 'Pat']);
    $this->other = User::factory()->create(['first_name' => 'Sam']);
    $plans = app(ManagePlans::class);
    $plan = $plans->create(PlanType::Commission, '80/20', ['split' => ['mode' => 'percentage', 'agent_percent' => '80']]);
    $plans->publish($plan->versions()->sole(), CarbonImmutable::parse('2026-01-01'));
    $plans->setDefault($plan->fresh());
    $this->bella = app(ManageContacts::class)->create(['first_name' => 'Bella', 'last_name' => 'Martinez', 'email' => 'bella@x.test'], $this->agent);
});

function skill(string $name): RightAllyTool
{
    foreach (app(McpToolbox::class)->all() as $class) {
        $tool = app($class);
        if ($tool->name() === $name) {
            return $tool;
        }
    }
    throw new RuntimeException("No skill {$name}");
}

it('moves a contact to another stage only after "Do it", by stage name', function (): void {
    $buyers = app(Pipelines::class)->all()->firstWhere('name', 'Buyers');
    $stage = $buyers->stages->firstWhere('name', 'Showing');
    $args = ['contact_id' => $this->bella->ulid, 'stage' => 'SHOWING'];

    $preview = skill('move_contact_stage')->forAssistant($this->agent, $args, false);
    expect($preview['preview'])->toMatchArray(['contact' => 'Bella Martinez'])->and($this->bella->fresh()->stage_id)->not->toBe($stage->id);

    expect(skill('move_contact_stage')->forAssistant($this->agent, $args, true))->toHaveKey('data')
        ->and($this->bella->fresh()->stage_id)->toBe($stage->id);
    expect(skill('move_contact_stage')->forAssistant($this->agent, ['contact_id' => $this->bella->ulid, 'stage' => 'Nowhere'], true)['error'])
        ->toContain('No stage called "Nowhere"')->toContain($stage->name);
    // Both pipelines have "Lost": it asks which one, then moves on the named pipeline.
    expect(skill('move_contact_stage')->forAssistant($this->agent, ['contact_id' => $this->bella->ulid, 'stage' => 'Lost'], true)['error'])->toContain('say which pipeline');
    skill('move_contact_stage')->forAssistant($this->agent, ['contact_id' => $this->bella->ulid, 'stage' => 'Lost', 'pipeline' => 'buyers'], true);
    expect($this->bella->fresh()->stage_id)->toBe($buyers->stages->firstWhere('name', 'Lost')->id);
    expect(skill('move_contact_stage')->forAssistant($this->other, $args, true)['error'])->toContain('No contact with that id that you can see');
});

it('starts a buyer deal for a contact and prepares its forms with a preview link each, sending nothing', function (): void {
    $templates = app(Templates::class);
    $pdf = new FPDF('P', 'pt', 'Letter');
    $pdf->AddPage();
    $pdf->SetFont('Helvetica', '', 12);
    $pdf->Text(72, 60, 'BUYER REPRESENTATION AGREEMENT');
    $t = $templates->upload('Buyer representation agreement', UploadedFile::fake()->createWithContent('b.pdf', $pdf->Output('S')), null, $this->owner);
    $templates->saveFields($t, [['key' => 'address', 'type' => 'text', 'page' => 1, 'x' => 72, 'y' => 100, 'w' => 400, 'h' => 14, 'bind' => 'deal.address', 'label' => 'Address']], $this->owner);

    $args = ['contact_id' => $this->bella->ulid, 'type' => 'buyer', 'street' => '1408 Wren Ln', 'city' => 'Pflugerville', 'state_code' => 'tx', 'price' => 395000];
    expect(skill('start_deal')->forAssistant($this->agent, $args, false)['preview'])->toMatchArray(['kind' => 'Buyer deal', 'client' => 'Bella Martinez', 'price' => '$395,000'])
        ->and(Deal::query()->count())->toBe(0);
    $started = skill('start_deal')->forAssistant($this->agent, $args, true)['data']['started'];
    $deal = Deal::query()->where('ulid', $started['deal_id'])->sole();
    expect($deal->type)->toBe('buyer')->and($deal->status)->toBe('pre_contract')->and($deal->agent_user_id)->toBe($this->agent->id)
        ->and($deal->contact_id)->toBe($this->bella->id)->and($deal->price_cents)->toBe(39_500_000);

    $forms = skill('list_forms')->forAssistant($this->agent, ['contains' => 'buyer'], true)['data']['forms'];
    expect($forms)->toBe([['form_id' => $t, 'name' => 'Buyer representation agreement']]);

    $prep = ['deal_id' => $deal->ulid, 'form_ids' => [$t], 'title' => 'Buyer contract'];
    expect(skill('prepare_forms')->forAssistant($this->agent, $prep, false)['preview'])->toMatchArray(['forms' => 'Buyer representation agreement']);
    $done = skill('prepare_forms')->forAssistant($this->agent, $prep, true)['data']['prepared'];
    expect($done['forms'][0]['name'])->toBe('Buyer representation agreement')->and($done['forms'][0]['preview'])->toContain('/preview')
        ->and(DB::table('form_packets')->sole()->status)->toBe('draft'); // nothing sent for signing
    $this->actingAs($this->agent)->get(parse_url($done['forms'][0]['preview'], PHP_URL_PATH))->assertOk();

    // Someone else's deal: not theirs to prepare.
    expect(skill('prepare_forms')->forAssistant($this->other, $prep, true)['error'])->toContain('No deal with that id that you can see');
});

it('files a document attached in the assistant on a deal after "Do it", then reports what the file still needs', function (): void {
    Queue::fake();
    $this->actingAs($this->agent)->post('/deals', ['type' => 'buyer', 'street' => '1408 Wren Ln', 'city' => 'Pflugerville', 'state_code' => 'TX', 'price' => '395000']);
    $deal = Deal::query()->latest('id')->firstOrFail();
    $pdf = new FPDF('P', 'pt', 'Letter');
    $pdf->AddPage();
    $pdf->SetFont('Helvetica', '', 12);
    $pdf->Text(72, 60, 'RESIDENTIAL CONTRACT');

    $this->actingAs($this->agent)->postJson('/assistant/attachments', ['file' => UploadedFile::fake()->createWithContent('a.exe', 'MZ')])->assertUnprocessable();
    $file = $this->actingAs($this->agent)->postJson('/assistant/attachments', ['file' => UploadedFile::fake()->createWithContent('contract.pdf', $pdf->Output('S'))])
        ->assertOk()->json();
    expect($file['name'])->toBe('contract.pdf');

    $args = ['deal_id' => $deal->ulid, 'attachment_id' => $file['id']];
    expect(skill('attach_to_deal')->forAssistant($this->agent, $args, false)['preview'])->toMatchArray(['file' => 'contract.pdf', 'deal' => '1408 Wren Ln'])
        ->and(Document::query()->count())->toBe(0);
    expect(skill('attach_to_deal')->forAssistant($this->other, $args, true)['error'])->toContain('No deal'); // not theirs
    expect(skill('attach_to_deal')->forAssistant($this->agent, $args, true)['data']['filed']['file'])->toBe('contract.pdf');
    expect(Document::query()->sole()->deal_id)->toBe($deal->id);
    Queue::assertPushed(ReadDocument::class);

    $check = skill('check_deal_file')->forAssistant($this->agent, ['deal_id' => $deal->ulid], true)['data'];
    expect($check)->toHaveKeys(['to_fix', 'missing_paperwork', 'still_reading', 'note'])
        ->and($check['still_reading'])->toContain('still being read')
        ->and($check['note'])->toContain('not a legal opinion');

    // Someone else cannot use this person's attachment.
    expect(skill('attach_to_deal')->forAssistant($this->owner, $args, true)['error'])->toContain('no longer here');
});
