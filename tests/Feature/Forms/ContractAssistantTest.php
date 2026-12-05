<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Compensation\Actions\ManagePlans;
use Modules\Compensation\Enums\PlanType;
use Modules\Forms\Contracts\ContractInterview;
use Modules\Forms\Templates;
use Modules\Transactions\Models\Deal;

/* CA1 (Dec 2026): the contract assistant asks plain questions one at a time, reads the offer back with anything that
   looks wrong, picks the TREC addenda the answers call for and fills the contract from the answers; nothing is sent. */

beforeEach(function (): void {
    Storage::fake('local');
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00'));
    $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create();
    $this->agent = User::factory()->create(['first_name' => 'Pat']);
    $this->other = User::factory()->create(['first_name' => 'Sam']);
    $plans = app(ManagePlans::class);
    $plan = $plans->create(PlanType::Commission, '80/20', ['split' => ['mode' => 'percentage', 'agent_percent' => '80']]);
    $plans->publish($plan->versions()->sole(), CarbonImmutable::parse('2026-01-01'));
    $plans->setDefault($plan->fresh());
    $this->actingAs($this->agent)->post('/deals', ['type' => 'buyer', 'street' => '1408 Wren Ln', 'city' => 'Frisco', 'state_code' => 'TX', 'price' => '470000']);
    $this->deal = Deal::query()->latest('id')->firstOrFail();
});

/** A form in the brokerage's library, with fields bound to the contract assistant's answers. */
function caTemplate(object $t, string $name, array $binds = []): string
{
    $pdf = new FPDF('P', 'pt', 'Letter');
    $pdf->AddPage();
    $pdf->SetFont('Helvetica', '', 12);
    $pdf->Text(72, 60, strtoupper($name));
    $templates = app(Templates::class);
    $tpl = $templates->upload($name, UploadedFile::fake()->createWithContent('f.pdf', $pdf->Output('S')), null, $t->owner);
    $fields = [];
    foreach ($binds as $i => $bind) {
        $fields[] = ['key' => 'f'.$i, 'type' => 'text', 'page' => 1, 'x' => 72, 'y' => 100 + $i * 20, 'w' => 300, 'h' => 14, 'bind' => $bind, 'label' => $bind];
    }
    if ($fields !== []) {
        $templates->saveFields($tpl, $fields, $t->owner);
    }

    return $tpl;
}

function caAnswer(object $t, string $key, mixed $value, bool $later = false): Illuminate\Testing\TestResponse
{
    return $t->actingAs($t->agent)->post('/forms/deals/'.$t->deal->ulid.'/contract/answer', ['key' => $key, 'value' => $value, 'later' => $later]);
}

it('asks one plain question at a time, suggests only what RightAlly knows, and skips loan questions for cash', function (): void {
    $this->actingAs($this->agent)->get('/forms/deals/'.$this->deal->ulid.'/contract')->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('forms/contract')->where('supported', true)->where('interview.next', 'buyers')
        ->where('interview.questions', fn ($q) => collect($q)->firstWhere('key', 'price')['suggestion'] === 47_000_000
            && collect($q)->firstWhere('key', 'earnest_money')['suggestion'] === null // never an amount to pay
            && collect($q)->pluck('key')->doesntContain('down_payment')));
    $this->actingAs($this->other)->get('/forms/deals/'.$this->deal->ulid.'/contract')->assertNotFound(); // another agent's deal

    caAnswer($this, 'buyers', 'John Smith and Mary Smith')->assertSessionHasNoErrors();
    caAnswer($this, 'sellers', null, true)->assertSessionHasNoErrors(); // "I don't know yet"
    caAnswer($this, 'price', 'nope')->assertSessionHasErrors('value');
    caAnswer($this, 'price', '$470,000')->assertSessionHasNoErrors();
    caAnswer($this, 'financing', 'cash')->assertSessionHasNoErrors();
    $state = app(ContractInterview::class)->state($this->deal->fresh());
    expect($state['next'])->toBe('earnest_money')->and(collect($state['questions'])->pluck('key'))->not->toContain('down_payment')->not->toContain('loan_days');
    caAnswer($this, 'financing', 'conventional');
    expect(collect(app(ContractInterview::class)->state($this->deal->fresh())['questions'])->pluck('key'))->toContain('down_payment')->toContain('loan_days');
    $this->actingAs($this->other)->post('/forms/deals/'.$this->deal->ulid.'/contract/answer', ['key' => 'price', 'value' => '1'])->assertNotFound();
});

it('reads the offer back, flags what looks wrong, picks the TREC addenda and fills the contract without sending it', function (): void {
    $answers = ['buyers' => 'John Smith', 'price' => '470000', 'financing' => 'conventional', 'down_payment' => '94,000', 'earnest_money' => '5000', 'option_fee' => '0',
        'option_days' => '7', 'title_company' => 'Frisco Title', 'seller_contribution' => '5000', 'closing_date' => '2027-01-30', 'loan_days' => '21', 'possession' => 'closing',
        'year_built' => '1972', 'hoa' => 'yes', 'other_sale' => 'no', 'survey' => 'existing', 'title_policy' => 'seller', 'disclosure' => 'received', 'warranty' => '0'];
    foreach ($answers as $k => $v) {
        caAnswer($this, $k, $v)->assertSessionHasNoErrors();
    }
    $summary = app(ContractInterview::class)->summary($this->deal->fresh());
    expect($summary['blanks'])->toBe([])
        ->and($summary['warnings'])->toContain('The closing date is a Saturday. Title companies usually close on weekdays.')->toContain('There are option days but no option fee.')
        ->and(collect($summary['lines'])->firstWhere('label', 'Loan amount (worked out)')['value'])->toBe('$376,000')
        ->and(array_column($summary['forms'], 'name'))->toBe(['One to Four Family Residential Contract (Resale)', 'Third Party Financing Addendum',
            'Addendum for Property Subject to Mandatory Membership in a Property Owners Association', 'Addendum for Seller\'s Disclosure of Information on Lead-Based Paint']);

    // The forms aren't in the library yet: it says which to add.
    $this->actingAs($this->agent)->post('/forms/deals/'.$this->deal->ulid.'/contract/prepare')->assertSessionHasErrors('forms');
    caTemplate($this, 'TREC 20-18 One to Four Family Residential Contract (Resale)', ['contract.earnest_money', 'contract.loan_amount', 'contract.cash_portion', 'contract.closing_date', 'contract.title_company', 'deal.address']);
    caTemplate($this, 'TREC 40-11 Third Party Financing Addendum');
    caTemplate($this, 'TREC 36-10 Addendum for Property Subject to Mandatory Membership in a Property Owners Association');
    caTemplate($this, 'TREC OP-L Addendum for Seller’s Disclosure of Information on Lead-Based Paint');

    $this->actingAs($this->agent)->post('/forms/deals/'.$this->deal->ulid.'/contract/prepare')->assertRedirect();
    $packet = DB::table('form_packets')->sole();
    expect($packet->status)->toBe('draft')->and(DB::table('form_packet_forms')->where('packet_id', $packet->id)->count())->toBe(4);
    $values = json_decode((string) DB::table('form_packet_forms')->where('packet_id', $packet->id)->orderBy('sort')->first()->values, true);
    expect($values)->toMatchArray(['f0' => '5,000.00', 'f1' => '376,000.00', 'f2' => '94,000.00', 'f3' => '01/30/2027', 'f4' => 'Frisco Title'])
        ->and($values['f5'])->toContain('1408 Wren Ln');
});

it('only writes Texas buyer contracts for now', function (): void {
    $this->actingAs($this->agent)->post('/deals', ['type' => 'buyer', 'street' => '1 Ocean Dr', 'city' => 'Miami', 'state_code' => 'FL', 'price' => '500000']);
    $fl = Deal::query()->latest('id')->firstOrFail();
    $this->actingAs($this->agent)->get('/forms/deals/'.$fl->ulid.'/contract')->assertInertia(fn (Assert $p) => $p->where('supported', false)->where('interview', null));
    $this->actingAs($this->agent)->post('/forms/deals/'.$fl->ulid.'/contract/answer', ['key' => 'price', 'value' => '1'])->assertSessionHasErrors('deal');
});

it('works by chat or voice in the assistant: reads back what it understood, saves it, and asks the next question (CA2)', function (): void {
    $skill = fn (string $name) => collect(app(Modules\Core\Mcp\McpToolbox::class)->all())->map(fn ($c) => app($c))->first(fn ($t) => $t->name() === $name);
    $status = $skill('contract_questions')->forAssistant($this->agent, ['deal_id' => $this->deal->ulid], true)['data'];
    expect($status['next_question'])->toMatchArray(['key' => 'buyers', 'ask' => 'Buyer names, as they will sign'])->and($status['done'])->toBeFalse();

    // A voice note: "John Smith, 470 thousand, conventional loan, 20 percent down, 5,000 earnest, close January 29; not sure about the sellers."
    $args = ['deal_id' => $this->deal->ulid, 'buyers' => 'John Smith', 'price' => '470000', 'financing' => 'conventional', 'down_payment' => '94000',
        'earnest_money' => '5000', 'closing_date' => '2027-01-29', 'option_days' => 'seven', 'later' => ['sellers']];
    $preview = $skill('contract_answers')->forAssistant($this->agent, $args, false)['preview'];
    expect($preview['understood'])->toContain('How will the buyer pay?: Conventional loan')->toContain('Seller names: later')
        ->and($this->deal->fresh()->contract_answers)->toBeNull(); // nothing saved before "Do it"
    $done = $skill('contract_answers')->forAssistant($this->agent, $args, true)['data'];
    expect($done['saved'])->toBe(7)->and($done['please_check'])->toBe(['How many option days?: Type a number of days.'])
        ->and($done['next_question']['key'])->toBe('option_fee')
        ->and(ContractInterview::answers($this->deal->fresh()))->toMatchArray(['price' => 47_000_000, 'down_payment' => 9_400_000, 'closing_date' => '2027-01-29']);

    // Someone else's deal, or a deal outside Texas: not here.
    expect($skill('contract_answers')->forAssistant($this->other, $args, true)['error'])->toContain('No deal with that id');
    expect($skill('prepare_contract')->forAssistant($this->agent, ['deal_id' => $this->deal->ulid], true)['error'])->toContain('Answer these first');
});

it('sends a contract to the broker before the client, and checks the deal before writing (CA3)', function (): void {
    foreach (['buyers' => 'John Smith', 'price' => '470000', 'financing' => 'cash', 'earnest_money' => '5000', 'option_fee' => '300', 'option_days' => '7',
        'title_company' => 'Frisco Title', 'seller_contribution' => '0', 'closing_date' => '2027-01-29', 'possession' => 'closing', 'year_built' => '2004', 'hoa' => 'no',
        'other_sale' => 'no', 'survey' => 'existing', 'title_policy' => 'seller', 'disclosure' => 'received', 'warranty' => '0'] as $k => $v) {
        caAnswer($this, $k, $v)->assertSessionHasNoErrors();
    }
    expect(app(ContractInterview::class)->summary($this->deal->fresh())['warnings'])->toContain('No signed buyer representation agreement is on this deal. Texas law requires a written agreement before you work with a buyer.');
    caTemplate($this, 'TREC 20-18 One to Four Family Residential Contract (Resale)', ['contract.earnest_money']);
    $this->actingAs($this->agent)->post('/forms/deals/'.$this->deal->ulid.'/contract/prepare')->assertRedirect();
    $packet = DB::table('form_packets')->sole();
    expect((bool) $packet->contract)->toBeTrue();

    // Not to the client until the broker approves.
    $problems = app(Modules\Forms\Packets::class)->check($packet->ulid, $this->agent);
    expect($problems)->toContain('Your broker approves contracts before they go to the client. Press "Send to my broker".');
    $this->actingAs($this->agent)->post('/forms/packets/'.$packet->ulid.'/broker')->assertSessionHasNoErrors();
    expect(DB::table('user_notices')->where('user_id', $this->owner->id)->where('type', 'contract_review')->exists())->toBeTrue();
    $this->actingAs($this->agent)->post('/forms/packets/'.$packet->ulid.'/broker/decide', ['approve' => true])->assertSessionHasErrors('packet'); // agents can't approve
    $this->actingAs($this->owner)->post('/forms/packets/'.$packet->ulid.'/broker/decide', ['approve' => false])->assertSessionHasErrors('note');
    $this->actingAs($this->owner)->post('/forms/packets/'.$packet->ulid.'/broker/decide', ['approve' => false, 'note' => 'Use our usual title company.']);
    $this->actingAs($this->agent)->get('/forms/packets/'.$packet->ulid)->assertInertia(fn (Assert $p) => $p->where('broker_review.status', 'returned')
        ->where('broker_review.note', 'Use our usual title company.'));
    $this->actingAs($this->agent)->post('/forms/packets/'.$packet->ulid.'/broker');
    $this->actingAs($this->owner)->post('/forms/packets/'.$packet->ulid.'/broker/decide', ['approve' => true])->assertSessionHasNoErrors();
    expect(app(Modules\Forms\Packets::class)->check($packet->ulid, $this->agent))->not->toContain('Your broker is checking this contract.')
        ->and(collect(app(Modules\Forms\Packets::class)->check($packet->ulid, $this->agent))->filter(fn ($p) => str_contains($p, 'broker')))->toBeEmpty();

    // A change after approval needs a new approval.
    $form = DB::table('form_packet_forms')->where('packet_id', $packet->id)->first();
    app(Modules\Forms\Packets::class)->setValues($packet->ulid, (int) $form->id, ['f0' => '6,000.00'], $this->agent);
    expect(app(Modules\Forms\Packets::class)->check($packet->ulid, $this->agent))->toContain('The contract changed after your broker approved it. Send it to your broker again.');

    // The brokerage can switch it off; other packets were never affected.
    $this->actingAs($this->owner)->post('/forms/contract-setting', ['on' => false])->assertSessionHasNoErrors();
    expect(collect(app(Modules\Forms\Packets::class)->check($packet->ulid, $this->agent))->filter(fn ($p) => str_contains($p, 'broker')))->toBeEmpty();
    $this->actingAs($this->agent)->post('/forms/contract-setting', ['on' => true])->assertSessionHasErrors('contracts_need_broker');
});

it('makes a counter-offer from the agent\'s words, and answers a "contract" text only with a sign-in link (CA4)', function (): void {
    foreach (['buyers' => 'John Smith', 'price' => '470000', 'financing' => 'cash', 'earnest_money' => '5000', 'option_fee' => '300', 'option_days' => '7',
        'title_company' => 'Frisco Title', 'seller_contribution' => '0', 'closing_date' => '2027-01-29', 'possession' => 'closing', 'year_built' => '2004', 'hoa' => 'no',
        'other_sale' => 'no', 'survey' => 'existing', 'title_policy' => 'seller', 'disclosure' => 'received', 'warranty' => '0'] as $k => $v) {
        caAnswer($this, $k, $v);
    }
    caTemplate($this, 'TREC 20-18 One to Four Family Residential Contract (Resale)', ['contract.cash_portion', 'contract.closing_date', 'contract.earnest_money']);
    $this->actingAs($this->agent)->post('/forms/deals/'.$this->deal->ulid.'/contract/prepare');
    $packet = DB::table('form_packets')->sole();
    $skill = fn (string $name) => collect(app(Modules\Core\Mcp\McpToolbox::class)->all())->map(fn ($c) => app($c))->first(fn ($t) => $t->name() === $name);
    $args = ['deal_id' => $this->deal->ulid, 'price' => '480000', 'closing_date' => '2027-02-05'];
    expect($skill('counter_contract')->forAssistant($this->agent, $args, true)['error'])->toContain('no sent contract');

    DB::table('form_packets')->where('id', $packet->id)->update(['status' => 'sent']); // sent to the listing agent; the seller countered
    expect($skill('counter_contract')->forAssistant($this->agent, $args, false)['preview']['changes'])->toBe(['Offer price: $470,000 → 480000', 'Closing date: Fri, Jan 29, 2027 → 2027-02-05']);
    $link = $skill('counter_contract')->forAssistant($this->agent, $args, true)['data']['counter']['link'];
    $counter = DB::table('form_packets')->where('kind', 'counter')->sole();
    expect($link)->toEndWith('/forms/packets/'.$counter->ulid)->and((bool) $counter->contract)->toBeTrue()->and($counter->status)->toBe('draft');
    $values = json_decode((string) DB::table('form_packet_forms')->where('packet_id', $counter->id)->value('values'), true);
    expect($values)->toMatchArray(['f0' => '480,000.00', 'f1' => '02/05/2027', 'f2' => '5,000.00']);
    expect(app(Modules\Forms\Packets::class)->check($counter->ulid, $this->agent))->toContain('Your broker approves contracts before they go to the client. Press "Send to my broker".');

    // Texting the brokerage's number: the agent gets only a sign-in link; anyone else gets nothing from this.
    $this->agent->forceFill(['phone' => '+15125550123'])->save();
    $reply = app(Modules\Crm\Inbox\Inbox::class)->receiveSms('+15125550123', 'Contract for John Smith 1408 Wren Ln offer 470', 'SMx1');
    expect($reply)->toContain('/deals')->toContain('never sent by text')->not->toContain('Wren')->not->toContain('470');
    expect(Modules\Forms\Contracts\ContractByText::reply('+15125559999', 'contract please'))->toBeNull();
    expect(Modules\Forms\Contracts\ContractByText::reply('+15125550123', 'STOP'))->toBeNull();
});
