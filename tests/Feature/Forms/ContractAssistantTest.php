<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Compensation\Actions\ManagePlans;
use Modules\Compensation\Enums\PlanType;
use Modules\Core\Mcp\McpToolbox;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Inbox\Inbox;
use Modules\Forms\Contracts\ContractByText;
use Modules\Forms\Contracts\ContractInterview;
use Modules\Forms\Contracts\FormsMissingMail;
use Modules\Forms\Contracts\TexasResale;
use Modules\Forms\Library\FieldMapper;
use Modules\Forms\Library\FillableFields;
use Modules\Forms\Library\Libraries;
use Modules\Forms\Packets;
use Modules\Forms\Pdf;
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

function caAnswer(object $t, string $key, mixed $value, bool $later = false): TestResponse
{
    return $t->actingAs($t->agent)->post('/forms/deals/'.$t->deal->ulid.'/contract/answer', ['key' => $key, 'value' => $value, 'later' => $later]);
}

it('asks one plain question at a time, suggests only what RightAlly knows, and skips loan questions for cash', function (): void {
    $this->actingAs($this->agent)->get('/forms/deals/'.$this->deal->ulid.'/contract')->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('forms/contract')->where('supported', true)->where('interview.next', 'property_kind')
        ->where('interview.questions', fn ($q) => collect($q)->firstWhere('key', 'price')['suggestion'] === 47_000_000
            && collect($q)->firstWhere('key', 'earnest_money')['suggestion'] === null // never an amount to pay
            && collect($q)->pluck('key')->doesntContain('down_payment')));
    $this->actingAs($this->other)->get('/forms/deals/'.$this->deal->ulid.'/contract')->assertNotFound(); // another agent's deal

    caAnswer($this, 'property_kind', 'house')->assertSessionHasNoErrors();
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
    $answers = ['property_kind' => 'house', 'buyers' => 'John Smith', 'price' => '470000', 'financing' => 'conventional', 'down_payment' => '94,000', 'earnest_money' => '5000', 'option_fee' => '0',
        'option_days' => '7', 'title_company' => 'Frisco Title', 'seller_contribution' => '5000', 'closing_date' => '2027-01-30', 'loan_days' => '21', 'possession' => 'closing',
        'year_built' => '1972', 'hoa' => 'yes', 'other_sale' => 'no', 'survey' => 'existing', 'title_policy' => 'seller', 'disclosure' => 'received', 'survey_days' => '5', 'survey_fallback' => 'buyer', 'condition' => 'as_is', 'water' => 'received', 'loan_years' => '30', 'max_rate' => '7.5', 'max_origination' => '1', 'warranty' => '0'];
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
    caTemplate($this, 'TREC 20-18 One to Four Family Residential Contract (Resale)', ['contract.earnest_money', 'contract.loan_amount', 'contract.cash_portion', 'contract.closing_date', 'contract.title_company', 'deal.address',
        'buyer.names', 'deal.price', 'deal.closing_date', 'brokerage.listing_firm', 'brokerage.buyer_firm']);
    caTemplate($this, 'TREC 40-11 Third Party Financing Addendum');
    caTemplate($this, 'TREC 36-10 Addendum for Property Subject to Mandatory Membership in a Property Owners Association');
    caTemplate($this, 'TREC OP-L Addendum for Seller’s Disclosure of Information on Lead-Based Paint');
    // TREC's subdivision information form also mentions owners' associations: never mistaken for the HOA addendum.
    caTemplate($this, 'TREC 37-5 Subdivision Information, Including Resale Certificate for Property Subject to Mandatory Membership in a Property Owners Association');

    $this->actingAs($this->agent)->post('/forms/deals/'.$this->deal->ulid.'/contract/prepare')->assertRedirect();
    expect(DB::table('form_packet_forms')->join('form_templates', 'form_templates.id', '=', 'form_packet_forms.template_id')->pluck('form_templates.name')->implode('|'))->not->toContain('37-5');
    $packet = DB::table('form_packets')->sole();
    expect($packet->status)->toBe('draft')->and(DB::table('form_packet_forms')->where('packet_id', $packet->id)->count())->toBe(4);
    $values = json_decode((string) DB::table('form_packet_forms')->where('packet_id', $packet->id)->orderBy('sort')->first()->values, true);
    expect($values)->toMatchArray(['f0' => '5,000.00', 'f1' => '376,000.00', 'f2' => '94,000.00', 'f3' => '01/30/2027', 'f4' => 'Frisco Title'])
        ->and($values['f5'])->toContain('1408 Wren Ln')
        // QA 16 Dec (Lakshmi B018): the answers fill the parties, offer price and closing date; only our side's firm.
        ->and($values['f6'])->toBe('John Smith')->and($values['f7'])->toBe('470,000.00')->and($values['f8'])->toBe('01/30/2027')
        ->and($values['f9'] ?? '')->toBe('')->and($values['f10'])->not->toBe('');
});

it('only writes contracts in Texas, Florida, Illinois and Mississippi for now', function (): void {
    $this->actingAs($this->agent)->post('/deals', ['type' => 'buyer', 'street' => '1 Ocean Ave', 'city' => 'Santa Monica', 'state_code' => 'CA', 'price' => '500000']);
    $fl = Deal::query()->latest('id')->firstOrFail();
    $this->actingAs($this->agent)->get('/forms/deals/'.$fl->ulid.'/contract')->assertInertia(fn (Assert $p) => $p->where('supported', false)->where('interview', null));
    $this->actingAs($this->agent)->post('/forms/deals/'.$fl->ulid.'/contract/answer', ['key' => 'price', 'value' => '1'])->assertSessionHasErrors('deal');
});

it('works by chat or voice in the assistant: reads back what it understood, saves it, and asks the next question (CA2)', function (): void {
    $skill = fn (string $name) => collect(app(McpToolbox::class)->all())->map(fn ($c) => app($c))->first(fn ($t) => $t->name() === $name);
    $status = $skill('contract_questions')->forAssistant($this->agent, ['deal_id' => $this->deal->ulid], true)['data'];
    expect($status['next_question'])->toMatchArray(['key' => 'property_kind', 'ask' => 'What kind of home is it?'])->and($status['done'])->toBeFalse();

    // A voice note: "John Smith, 470 thousand, conventional loan, 20 percent down, 5,000 earnest, close January 29; not sure about the sellers."
    $args = ['deal_id' => $this->deal->ulid, 'property_kind' => 'house', 'buyers' => 'John Smith', 'price' => '470000', 'financing' => 'conventional', 'down_payment' => '94000',
        'earnest_money' => '5000', 'closing_date' => '2027-01-29', 'option_days' => 'seven', 'later' => ['sellers']];
    $preview = $skill('contract_answers')->forAssistant($this->agent, $args, false)['preview'];
    expect($preview['understood'])->toContain('How will the buyer pay?: Conventional loan')->toContain('Seller names: later')
        ->and($this->deal->fresh()->contract_answers)->toBeNull(); // nothing saved before "Do it"
    $done = $skill('contract_answers')->forAssistant($this->agent, $args, true)['data'];
    expect($done['saved'])->toBe(8)->and($done['please_check'])->toBe(['How many option days?: Type a number of days.'])
        ->and($done['next_question']['key'])->toBe('option_fee')
        ->and(ContractInterview::answers($this->deal->fresh()))->toMatchArray(['price' => 47_000_000, 'down_payment' => 9_400_000, 'closing_date' => '2027-01-29']);

    // Someone else's deal, or a deal outside Texas: not here.
    expect($skill('contract_answers')->forAssistant($this->other, $args, true)['error'])->toContain('No deal with that id');
    expect($skill('prepare_contract')->forAssistant($this->agent, ['deal_id' => $this->deal->ulid], true)['error'])->toContain('Answer these first');
});

it('sends a contract to the broker before the client, and checks the deal before writing (CA3)', function (): void {
    foreach (['property_kind' => 'house', 'buyers' => 'John Smith', 'price' => '470000', 'financing' => 'cash', 'earnest_money' => '5000', 'option_fee' => '300', 'option_days' => '7',
        'title_company' => 'Frisco Title', 'seller_contribution' => '0', 'closing_date' => '2027-01-29', 'possession' => 'closing', 'year_built' => '2004', 'hoa' => 'no',
        'other_sale' => 'no', 'survey' => 'existing', 'title_policy' => 'seller', 'disclosure' => 'received', 'survey_days' => '5', 'survey_fallback' => 'buyer', 'condition' => 'as_is', 'water' => 'received', 'warranty' => '0'] as $k => $v) {
        caAnswer($this, $k, $v)->assertSessionHasNoErrors();
    }
    expect(app(ContractInterview::class)->summary($this->deal->fresh())['warnings'])->toContain('No signed buyer representation agreement is on this deal. Texas law requires a written agreement before you work with a buyer.');
    // The agreement signed and recorded at the buyer consultation counts for this deal's client.
    $buyer = app(ManageContacts::class)->create(['first_name' => 'John', 'last_name' => 'Smith', 'email' => 'john@x.test'], $this->agent);
    $this->deal->forceFill(['contact_id' => $buyer->id])->save();
    DB::table('appt_consultations')->insert(['ulid' => (string) Str::ulid(), 'tenant_id' => app(TenantContext::class)->id(), 'kind' => 'buyer',
        'contact_id' => $buyer->id, 'user_id' => $this->agent->id, 'status' => 'done', 'answers' => '{}', 'agreement_status' => 'signed', 'agreement_ends_on' => '2027-03-07',
        'created_at' => now(), 'updated_at' => now()]);
    expect(app(ContractInterview::class)->summary($this->deal->fresh())['warnings'])->not->toContain('No signed buyer representation agreement is on this deal. Texas law requires a written agreement before you work with a buyer.');
    DB::table('appt_consultations')->update(['agreement_ends_on' => '2026-12-01']); // ended: the warning is back
    expect(app(ContractInterview::class)->summary($this->deal->fresh())['warnings'])->toContain('No signed buyer representation agreement is on this deal. Texas law requires a written agreement before you work with a buyer.');
    caTemplate($this, 'TREC 20-18 One to Four Family Residential Contract (Resale)', ['contract.earnest_money']);
    $this->actingAs($this->agent)->post('/forms/deals/'.$this->deal->ulid.'/contract/prepare')->assertRedirect();
    $packet = DB::table('form_packets')->sole();
    expect((bool) $packet->contract)->toBeTrue();

    // Not to the client until the broker approves.
    $problems = app(Packets::class)->check($packet->ulid, $this->agent);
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
    expect(app(Packets::class)->check($packet->ulid, $this->agent))->not->toContain('Your broker is checking this contract.')
        ->and(collect(app(Packets::class)->check($packet->ulid, $this->agent))->filter(fn ($p) => str_contains($p, 'broker')))->toBeEmpty();

    // A change after approval needs a new approval.
    $form = DB::table('form_packet_forms')->where('packet_id', $packet->id)->first();
    app(Packets::class)->setValues($packet->ulid, (int) $form->id, ['f0' => '6,000.00'], $this->agent);
    expect(app(Packets::class)->check($packet->ulid, $this->agent))->toContain('The contract changed after your broker approved it. Send it to your broker again.');

    // The brokerage can switch it off; other packets were never affected.
    $this->actingAs($this->owner)->post('/forms/contract-setting', ['on' => false])->assertSessionHasNoErrors();
    expect(collect(app(Packets::class)->check($packet->ulid, $this->agent))->filter(fn ($p) => str_contains($p, 'broker')))->toBeEmpty();
    $this->actingAs($this->agent)->post('/forms/contract-setting', ['on' => true])->assertSessionHasErrors('contracts_need_broker');
});

it('makes a counter-offer from the agent\'s words, and answers a "contract" text only with a sign-in link (CA4)', function (): void {
    foreach (['property_kind' => 'house', 'buyers' => 'John Smith', 'price' => '470000', 'financing' => 'cash', 'earnest_money' => '5000', 'option_fee' => '300', 'option_days' => '7',
        'title_company' => 'Frisco Title', 'seller_contribution' => '0', 'closing_date' => '2027-01-29', 'possession' => 'closing', 'year_built' => '2004', 'hoa' => 'no',
        'other_sale' => 'no', 'survey' => 'existing', 'title_policy' => 'seller', 'disclosure' => 'received', 'survey_days' => '5', 'survey_fallback' => 'buyer', 'condition' => 'as_is', 'water' => 'received', 'warranty' => '0'] as $k => $v) {
        caAnswer($this, $k, $v);
    }
    caTemplate($this, 'TREC 20-18 One to Four Family Residential Contract (Resale)', ['contract.cash_portion', 'contract.closing_date', 'contract.earnest_money']);
    $this->actingAs($this->agent)->post('/forms/deals/'.$this->deal->ulid.'/contract/prepare');
    $packet = DB::table('form_packets')->sole();
    $skill = fn (string $name) => collect(app(McpToolbox::class)->all())->map(fn ($c) => app($c))->first(fn ($t) => $t->name() === $name);
    $args = ['deal_id' => $this->deal->ulid, 'price' => '480000', 'closing_date' => '2027-02-05'];
    expect($skill('counter_contract')->forAssistant($this->agent, $args, true)['error'])->toContain('no sent contract');

    DB::table('form_packets')->where('id', $packet->id)->update(['status' => 'sent']); // sent to the listing agent; the seller countered
    expect($skill('counter_contract')->forAssistant($this->agent, $args, false)['preview']['changes'])->toBe(['Offer price: $470,000 → 480000', 'Closing date: Fri, Jan 29, 2027 → 2027-02-05']);
    $link = $skill('counter_contract')->forAssistant($this->agent, $args, true)['data']['counter']['link'];
    $counter = DB::table('form_packets')->where('kind', 'counter')->sole();
    expect($link)->toEndWith('/forms/packets/'.$counter->ulid)->and((bool) $counter->contract)->toBeTrue()->and($counter->status)->toBe('draft');
    $values = json_decode((string) DB::table('form_packet_forms')->where('packet_id', $counter->id)->value('values'), true);
    expect($values)->toMatchArray(['f0' => '480,000.00', 'f1' => '02/05/2027', 'f2' => '5,000.00']);
    expect(app(Packets::class)->check($counter->ulid, $this->agent))->toContain('Your broker approves contracts before they go to the client. Press "Send to my broker".');

    // Texting the brokerage's number: the agent gets only a sign-in link; anyone else gets nothing from this.
    $this->agent->forceFill(['phone' => '+15125550123'])->save();
    $reply = app(Inbox::class)->receiveSms('+15125550123', 'Contract for John Smith 1408 Wren Ln offer 470', 'SMx1');
    expect($reply)->toContain('/deals')->toContain('never sent by text')->not->toContain('Wren')->not->toContain('470');
    expect(ContractByText::reply('+15125559999', 'contract please'))->toBeNull();
    expect(ContractByText::reply('+15125550123', 'STOP'))->toBeNull();
});

/** A TREC form page as TREC's website shows it: title, Form ID, effective date, the form's PDF and its redline. */
function trecPage(string $title, string $id, string $date, string $file): string
{
    // As TREC's live pages are: the site's name is the page's first heading; the form's name is under "Form Name".
    return '<html><head><title>'.strtolower($title).' | Texas Real Estate Commission</title></head><body><h1 class="site-name">Texas Real Estate Commission</h1>'
        .'<div class="label">Form Name:</div><div>'.$title.' (Form ID: '.$id.')</div><div class="label">Effective Date:</div><div>'.$date.'</div>'
        .'<a href="/sites/default/files/pdf-forms/'.$id.' draft 11.2022.pdf">'.$id.' Redline</a>'
        .'<a href="https://www.trec.texas.gov/sites/default/files/pdf-forms/'.$file.'">'.$title.' Download Form</a>'
        .'<a href="https://evil.example/x.pdf">Elsewhere</a></body></html>';
}

it('adds TREC\'s forms from TREC\'s website to every Texas brokerage, keeping forms a brokerage added itself (owner, Dec 2026)', function (): void {
    $pdf = new FPDF('P', 'pt', 'Letter');
    $pdf->AddPage();
    $pdf->SetFont('Helvetica', '', 12);
    $pdf->Text(72, 60, 'TREC FORM');
    $bytes = $pdf->Output('S');
    Http::fake([
        'www.trec.texas.gov/agency-information/contracts' => Http::response('<a href="/forms/addendum-property-subject-mandatory-membership-property-owners-association">HOA</a>'
            .'<a href="https://www.trec.texas.gov/forms/notice-buyers-termination-contract">Termination</a>'),
        'www.trec.texas.gov/forms/one-four-family-residential-contract-resale' => Http::response(trecPage('One to Four Family Residential Contract (Resale)', '20-18', '01/03/2025', '20-18_0.pdf')),
        'www.trec.texas.gov/forms/third-party-financing-addendum-0' => Http::response(trecPage('Third Party Financing Addendum', '40-11', '01/03/2025', '40-11.pdf')),
        'www.trec.texas.gov/forms/addendum-regarding-residential-leases-0' => Http::response(trecPage('Addendum Regarding Residential Leases', '51-1', '02/01/2023', '51-1_0.pdf')),
        'www.trec.texas.gov/forms/addendum-property-subject-mandatory-membership-property-owners-association' => Http::response(trecPage('Addendum for Property Subject to Mandatory Membership in a Property Owners Association', '36-10', '01/03/2025', '36-10.pdf')),
        'www.trec.texas.gov/forms/notice-buyers-termination-contract' => Http::response('<h1>Moved</h1>'), // no PDF: skipped
        'www.trec.texas.gov/sites/default/files/pdf-forms/*' => Http::response($bytes),
    ]);
    $this->artisan('forms:trec-setup --check')->expectsOutputToContain('TREC 20-18 One to Four Family Residential Contract (Resale)')->assertSuccessful();

    // The brokerage already uploaded its own financing addendum: it keeps it.
    caTemplate($this, 'Third Party Financing Addendum (our copy)');
    Tenant::query()->where('slug', 'acme')->update(['state_code' => 'TX']);
    $this->artisan('forms:trec-setup')->expectsOutputToContain('2 form(s) added.')->assertSuccessful();
    $names = DB::table('form_templates')->where('active', true)->pluck('name')->all();
    expect($names)->toContain('TREC 20-18 One to Four Family Residential Contract (Resale)')
        ->toContain('TREC 36-10 Addendum for Property Subject to Mandatory Membership in a Property Owners Association')
        ->not->toContain('TREC 40-11 Third Party Financing Addendum')->not->toContain('TREC 51-1 Addendum Regarding Residential Leases'); // not needed by the assistant
    expect(DB::table('form_templates')->where('name', 'like', 'TREC 20-18%')->value('edition'))->toBe('20-18 (01/03/2025)');
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'evil.example') || str_contains($r->url(), 'draft'));

    // Running again adds nothing twice.
    $this->artisan('forms:trec-setup')->expectsOutputToContain('0 form(s) added.')->assertSuccessful();
});

it('uses TREC\'s condominium contract for a condo, without the HOA addendum', function (): void {
    expect(array_column(TexasResale::forms(['property_kind' => 'condo', 'hoa' => true, 'financing' => 'cash']), 'name'))
        ->toBe(['Residential Condominium Contract (Resale)']);
});

it('writes listing agreements and leases on the brokerage\'s own forms; the fee is typed on the page only (owner, Dec 2026)', function (): void {
    $skill = fn (string $name) => collect(app(McpToolbox::class)->all())->map(fn ($c) => app($c))->first(fn ($t) => $t->name() === $name);
    $this->actingAs($this->agent)->post('/deals', ['type' => 'listing', 'street' => '22 Elm St', 'city' => 'Austin', 'state_code' => 'TX', 'price' => '525000']);
    $listing = Deal::query()->latest('id')->firstOrFail();
    $this->actingAs($this->agent)->get('/forms/deals/'.$listing->ulid.'/contract')->assertInertia(fn (Assert $p) => $p->where('supported', true)
        ->where('interview.name', 'Listing agreement')->where('interview.next', 'sellers')
        ->where('interview.questions', fn ($q) => collect($q)->firstWhere('key', 'list_price')['suggestion'] === 52_500_000));

    // By voice: everything but the fee, which the assistant never fills.
    $done = $skill('contract_answers')->forAssistant($this->agent, ['deal_id' => $listing->ulid, 'sellers' => 'Ana Ruiz', 'property_kind' => 'house', 'year_built' => '1965',
        'hoa' => 'no', 'list_price' => '525000', 'fee' => '6%', 'start_date' => '2026-12-08', 'end_date' => '2027-06-08', 'mls' => 'yes', 'lockbox' => 'yes'], true)['data'];
    expect($done['next_question'])->toBe(['ask' => 'Your brokerage\'s fee, as agreed with the seller', 'note' => 'The agent types this on the contract page; do not ask for it here.'])
        ->and(ContractInterview::answers($listing->fresh()))->not->toHaveKey('fee');
    $this->actingAs($this->agent)->post('/forms/deals/'.$listing->ulid.'/contract/answer', ['key' => 'fee', 'value' => '6% of the sales price'])->assertSessionHasNoErrors();
    $summary = app(ContractInterview::class)->summary($listing->fresh());
    expect(array_column($summary['forms'], 'name'))->toBe(['Your listing agreement', 'Addendum for Seller\'s Disclosure of Information on Lead-Based Paint'])
        ->and($summary['forms'][0]['template'])->toBeNull();
    caTemplate($this, 'Acme Exclusive Right to Sell Listing Agreement', ['contract.list_price', 'contract.fee', 'contract.end_date']);
    caTemplate($this, 'Listing Agreement Amendment');
    caTemplate($this, 'TREC OP-L Addendum for Seller’s Disclosure of Information on Lead-Based Paint');
    $this->actingAs($this->agent)->post('/forms/deals/'.$listing->ulid.'/contract/prepare')->assertRedirect();
    $packet = DB::table('form_packets')->where('deal_id', $listing->id)->sole();
    expect($packet->title)->toBe('Listing agreement for 22 Elm St')->and((bool) $packet->contract)->toBeTrue();
    $values = json_decode((string) DB::table('form_packet_forms')->where('packet_id', $packet->id)->orderBy('sort')->first()->values, true);
    expect($values)->toMatchArray(['f0' => '525,000.00', 'f1' => '6% of the sales price', 'f2' => '06/08/2027']);

    // A lease: the brokerage's own lease, never TREC's temporary leases; checks that dates make sense.
    $this->actingAs($this->agent)->post('/deals', ['type' => 'lease', 'street' => '9 Oak Ave', 'city' => 'Austin', 'state_code' => 'TX', 'price' => '2400']);
    $lease = Deal::query()->latest('id')->firstOrFail();
    $done = $skill('contract_answers')->forAssistant($this->agent, ['deal_id' => $lease->ulid, 'landlords' => 'Oak Holdings LLC', 'tenants' => 'Sam Lee', 'rent' => '2400',
        'deposit' => '2400', 'rent_due_day' => '1', 'start_date' => '2027-01-01', 'end_date' => '2026-12-31', 'year_built' => '2010', 'pets' => 'yes', 'pet_deposit' => '500',
        'utilities' => 'tenant', 'later' => ['occupants', 'special']], true)['data'];
    expect($done['done'])->toBeTrue()->and($done['warnings'])->toContain('The end date is not after the start date.');
    caTemplate($this, "TREC 15-6 Buyer's Temporary Residential Lease");
    expect(app(ContractInterview::class)->summary($lease->fresh())['forms'][0]['template'])->toBeNull(); // a temporary lease is not a lease
    caTemplate($this, 'Acme Residential Lease');
    expect(app(ContractInterview::class)->summary($lease->fresh())['forms'][0]['template'])->not->toBeNull();
});

it('writes Mississippi listing agreements and leases with the commission\'s forms (beta, Dec 2026)', function (): void {
    $this->actingAs($this->agent)->post('/deals', ['type' => 'listing', 'street' => '5 Magnolia Dr', 'city' => 'Ridgeland', 'state_code' => 'MS', 'price' => '310000']);
    $listing = Deal::query()->latest('id')->firstOrFail();
    $this->actingAs($this->agent)->get('/forms/deals/'.$listing->ulid.'/contract')->assertInertia(fn (Assert $p) => $p->where('supported', true)->where('interview.name', 'Listing agreement'));
    $summary = app(ContractInterview::class)->summary($listing->fresh());
    expect(array_column($summary['forms'], 'name'))->toBe(['Your listing agreement', 'Working With a Real Estate Broker (MREC agency disclosure)', 'Property Condition Disclosure Statement (PCDS)'])
        ->and($summary['warnings'])->not->toContain('No signed buyer representation agreement is on this deal. Texas law requires a written agreement before you work with a buyer.');
    caTemplate($this, 'MREC Working With a Real Estate Broker');
    caTemplate($this, 'MREC Property Condition Disclosure Statement (PCDS)');
    expect(collect(app(ContractInterview::class)->summary($listing->fresh())['forms'])->pluck('template')->filter()->count())->toBe(2);

    $this->actingAs($this->agent)->post('/deals', ['type' => 'lease', 'street' => '8 Pine St', 'city' => 'Jackson', 'state_code' => 'MS', 'price' => '1500']);
    $lease = Deal::query()->latest('id')->firstOrFail();
    expect(array_column(app(ContractInterview::class)->summary($lease)['forms'], 'name'))->toBe(['Your residential lease', 'Working With a Real Estate Broker (MREC agency disclosure)']);

});

it('lets the agent tell the broker which forms are missing (QA 16 Dec B043)', function (): void {
    $this->actingAs($this->other)->post('/forms/deals/'.$this->deal->ulid.'/contract/ask-for-forms')->assertNotFound(); // other agents' deals are not even found
    $this->actingAs($this->agent)->post('/forms/deals/'.$this->deal->ulid.'/contract/ask-for-forms')->assertSessionHas('inertia.flash_data.toast'); // QA 21 Dec (FL-01): shown on the page
    Notification::assertSentTo($this->owner, FormsMissingMail::class, fn ($n): bool => $n->agent === $this->agent->name && $n->forms !== []);
    Notification::assertNotSentTo($this->other, FormsMissingMail::class);
});

it('writes Florida, Illinois and Mississippi buyer offers on the brokerage\'s uploaded association forms, with a guide when one is missing (owner, Dec 2026)', function (): void {
    $deal = function (string $state, string $city): Deal {
        $this->actingAs($this->agent)->post('/deals', ['type' => 'buyer', 'street' => '1 Main St', 'city' => $city, 'state_code' => $state, 'price' => '400000']);

        return Deal::query()->latest('id')->firstOrFail();
    };
    $answer = function (Deal $d, array $answers): void {
        foreach ($answers as $k => $v) {
            $this->actingAs($this->agent)->post('/forms/deals/'.$d->ulid.'/contract/answer', ['key' => $k, 'value' => $v])->assertSessionHasNoErrors();
        }
    };
    $common = ['property_kind' => 'condo', 'buyers' => 'Ana Ruiz', 'price' => '400000', 'financing' => 'fha', 'down_payment' => '14000', 'earnest_money' => '10000',
        'title_company' => 'Sunshine Title', 'seller_contribution' => '0', 'closing_date' => '2027-02-26', 'loan_days' => '30', 'year_built' => '1970', 'other_sale' => 'yes', 'warranty' => '0'];

    // Florida: the "AS IS" contract with the riders the answers call for; nothing is shipped by RightAlly.
    $fl = $deal('FL', 'Tampa');
    $this->actingAs($this->agent)->get('/forms/deals/'.$fl->ulid.'/contract')->assertInertia(fn (Assert $p) => $p->where('supported', true)
        ->where('interview.name', 'Buyer contract (Florida)')->where('guide.state', 'Florida'));
    $answer($fl, $common + ['contract_form' => 'as_is', 'additional_deposit' => '0', 'inspection_days' => '15']);
    $forms = app(ContractInterview::class)->summary($fl->fresh())['forms'];
    expect(array_column($forms, 'name'))->toBe(['"AS IS" Residential Contract For Sale And Purchase (Florida Realtors/Florida Bar)', 'Condominium rider', 'FHA/VA financing rider',
        'Sale of Buyer\'s Property rider', 'Lead-based paint disclosure', 'Brokerage relationship disclosure (transaction broker notice)'])
        ->and(collect($forms)->firstWhere('name', 'Brokerage relationship disclosure (transaction broker notice)')['optional'])->toBeTrue();
    // Missing forms: the broker gets the list and Florida's guide.
    $this->actingAs($this->agent)->post('/forms/deals/'.$fl->ulid.'/contract/ask-for-forms')->assertSessionHas('inertia.flash_data.toast'); // QA 21 Dec (FL-01): shown on the page
    Notification::assertSentTo($this->owner, FormsMissingMail::class, fn ($n): bool => ($n->guide['state'] ?? null) === 'Florida'
        && ! in_array('Brokerage relationship disclosure (transaction broker notice)', $n->forms, true));
    // Once uploaded (matched by name, not the standard contract), the contract is made: the optional notice does not hold it up.
    caTemplate($this, 'FR/BAR Residential Contract For Sale And Purchase');
    caTemplate($this, 'FR/BAR AS IS Residential Contract For Sale And Purchase', ['contract.price', 'contract.additional_deposit', 'contract.inspection_days']);
    foreach (['Condominium Rider', 'FHA/VA Financing Rider', 'Sale of Buyer\'s Property Rider', 'Lead-Based Paint Disclosure'] as $name) {
        caTemplate($this, $name);
    }
    $forms = app(ContractInterview::class)->summary($fl->fresh())['forms'];
    expect(DB::connection(Connections::cell())->table('form_templates')->where('ulid', $forms[0]['template'])->value('name'))->toBe('FR/BAR AS IS Residential Contract For Sale And Purchase');
    $this->actingAs($this->agent)->post('/forms/deals/'.$fl->ulid.'/contract/prepare')->assertSessionHasNoErrors()->assertRedirect();
    expect(ContractInterview::fieldValues($fl->fresh()))->toMatchArray(['contract.price' => '400,000.00', 'contract.inspection_days' => '15']);

    // Illinois (Chicago): the Multi-Board contract; the seller's disclosures attach when the brokerage has them.
    $il = $deal('IL', 'Chicago');
    $answer($il, array_diff_key($common, ['warranty' => 0]) + ['additional_deposit' => '0', 'possession_date' => '2027-02-26', 'inspection' => 'yes']);
    $forms = app(ContractInterview::class)->summary($il->fresh())['forms'];
    expect(array_column($forms, 'name'))->toContain('Multi-Board Residential Real Estate Contract (or your board\'s purchase contract)', 'Residential Real Property Disclosure Report')
        ->and(collect($forms)->where('optional', true)->pluck('name')->all())->toBe(['Residential Real Property Disclosure Report', 'Disclosure of Information on Radon Hazards']);
    $summary = app(ContractInterview::class)->summary($il->fresh());
    expect($summary['warnings'])->toContain('No signed buyer agreement is on this deal. MLS rules (since August 2024) require a written agreement with the buyer before you show homes.');

    // Mississippi: the REALTORS F1 contract and the Commission's Working With a Real Estate Broker.
    $ms = $deal('MS', 'Jackson');
    $this->actingAs($this->agent)->get('/forms/deals/'.$ms->ulid.'/contract')->assertInertia(fn (Assert $p) => $p->where('supported', true)->where('interview.name', 'Buyer contract (Mississippi)'));
    $answer($ms, $common + ['inspection_days' => '10']);
    expect(array_column(app(ContractInterview::class)->summary($ms->fresh())['forms'], 'name'))->toContain('Contract for the Sale and Purchase of Real Estate (Mississippi REALTORS F1)', 'Working With a Real Estate Broker (MREC agency disclosure)');
});

it('prepares with a closing date left as "I don\'t know yet", and the broker sees contracts to approve but can\'t approve one with an empty required box (QA 18 Dec BUG-028, FB-27)', function (): void {
    foreach (['property_kind' => 'house', 'buyers' => 'John Smith', 'price' => '470000', 'financing' => 'cash', 'earnest_money' => '5000', 'option_fee' => '300', 'option_days' => '7',
        'title_company' => 'Frisco Title', 'seller_contribution' => '0', 'possession' => 'closing', 'year_built' => '2004', 'hoa' => 'no',
        'other_sale' => 'no', 'survey' => 'existing', 'title_policy' => 'seller', 'disclosure' => 'received', 'survey_days' => '5', 'survey_fallback' => 'buyer', 'condition' => 'as_is', 'water' => 'received', 'warranty' => '0'] as $k => $v) {
        caAnswer($this, $k, $v)->assertSessionHasNoErrors();
    }
    caAnswer($this, 'closing_date', null, true)->assertSessionHasNoErrors();
    expect(app(ContractInterview::class)->summary($this->deal->fresh())['blanks'])->toBe([]);
    $ulid = caTemplate($this, 'TREC 20-18 One to Four Family Residential Contract (Resale)', ['contract.earnest_money']);
    $tpl = DB::table('form_templates')->where('ulid', $ulid)->first();
    $fields = json_decode((string) $tpl->fields, true);
    $fields[] = ['key' => 'closing', 'type' => 'text', 'page' => 1, 'x' => 72, 'y' => 300, 'w' => 200, 'h' => 14, 'bind' => 'deal.closing_date', 'label' => 'Closing date', 'required' => true];
    DB::table('form_templates')->where('id', $tpl->id)->update(['fields' => json_encode($fields)]);
    $this->actingAs($this->agent)->post('/forms/deals/'.$this->deal->ulid.'/contract/prepare')->assertSessionHasNoErrors()->assertRedirect();
    $packet = DB::table('form_packets')->sole();
    $this->actingAs($this->agent)->post('/forms/packets/'.$packet->ulid.'/broker')->assertSessionHasNoErrors();

    $this->actingAs($this->owner)->get('/deals/review')->assertInertia(fn (Assert $p) => $p->where('contracts.0.packet', $packet->ulid));
    $this->actingAs($this->owner)->post('/forms/packets/'.$packet->ulid.'/broker/decide', ['approve' => true])->assertSessionHasErrors('packet');
    expect(DB::table('form_packets')->value('broker_status'))->toBe('waiting');
})->skip(fn (): bool => ! class_exists(FPDF::class), 'FPDF missing');

/** A real TREC form from the fixtures, its boxes mapped the way TREC setup maps them. */
function caTrec(object $t, string $file, string $name): string
{
    $bytes = (string) file_get_contents(base_path('tests/Fixtures/trec/'.$file));
    $templates = app(Templates::class);
    $tpl = $templates->upload($name, UploadedFile::fake()->createWithContent($file, $bytes), null, $t->owner);
    $templates->saveFields($tpl, FieldMapper::map(FillableFields::read($bytes), Libraries::sizes($bytes), buyerLeft: true), $t->owner);

    return $tpl;
}

it('puts every answer in the right box of TREC\'s own forms, and asks once for the seller (QA 18 Dec BUG-029, BUG-030)', function (): void {
    foreach (['property_kind' => 'house', 'buyers' => 'Test Buyer Reed', 'sellers' => 'Sam Seller', 'price' => '438000', 'financing' => 'conventional',
        'down_payment' => '38000', 'earnest_money' => '4000', 'option_fee' => '200', 'option_days' => '7', 'title_company' => 'Test Title Co',
        'seller_contribution' => '0', 'closing_date' => '2027-01-29', 'loan_days' => '21', 'possession' => 'closing', 'year_built' => '2004', 'hoa' => 'yes',
        'other_sale' => 'no', 'survey' => 'existing', 'title_policy' => 'seller', 'disclosure' => 'received', 'survey_days' => '5', 'survey_fallback' => 'buyer', 'condition' => 'as_is', 'water' => 'received', 'loan_years' => '30', 'max_rate' => '7.5', 'max_origination' => '1', 'warranty' => '0'] as $k => $v) {
        caAnswer($this, $k, $v)->assertSessionHasNoErrors();
    }
    caTrec($this, 'trec-20-19.pdf', 'TREC 20-19 One to Four Family Residential Contract (Resale)');
    caTrec($this, 'trec-40-11.pdf', 'TREC 40-11 Third Party Financing Addendum');
    caTemplate($this, 'TREC 36-10 Addendum for Property Subject to Mandatory Membership in a Property Owners Association', ['deal.address']);
    $this->actingAs($this->agent)->post('/forms/deals/'.$this->deal->ulid.'/contract/prepare')->assertSessionHasNoErrors()->assertRedirect();
    $packet = DB::table('form_packets')->sole();
    $forms = DB::table('form_packet_forms')->where('packet_id', $packet->id)->orderBy('sort')->get();

    $text = function (int $formId, int $page): string {
        $file = tempnam(sys_get_temp_dir(), 'trec-');
        file_put_contents($file, app(Packets::class)->preview(DB::table('form_packets')->value('ulid'), $formId, $this->agent));
        $out = (string) shell_exec('pdftotext -layout -f '.$page.' -l '.$page.' '.escapeshellarg($file).' -');
        unlink($file);

        return (string) preg_replace('/[ \t]+/', ' ', $out);
    };
    $p1 = $text((int) $forms[0]->id, 1);
    expect($p1)->toMatch('/parties to this contract are Sam Seller/')
        ->toMatch('/\(Seller\) and Test Buyer Reed/')
        ->toMatch('/Texas, known as 1408 Wren Ln, Frisco, TX/')
        ->toMatch('/at closing \.+ \$ 38,000\.00/')
        ->toMatch('/Seller Financing Addendum \.+ \$ 400,000\.00/')
        ->toMatch('/Sum of A and B\) \.+ \$ 438,000\.00/');
    $p2 = $text((int) $forms[0]->id, 2);
    expect($p2)->toContain('Test Title Co (Escrow Agent)')->toMatch('/\$ ?4,000\.00 as earnest money and \$ ?200\.00/')
        ->toMatch('/issued by Test Title Co/')->toContain('1408 Wren Ln');
    expect($text((int) $forms[0]->id, 6))->toContain('on or before January 29 , 20 27');
    // The ticked boxes (read from the values, since text extraction places an X differently by version).
    $ticked = function (object $form): array {
        $fields = json_decode((string) DB::table('form_templates')->where('id', $form->template_id)->value('fields'), true);
        $values = json_decode((string) $form->values, true);

        return collect($fields)->filter(fn ($f) => $f['type'] === 'checkbox' && ($values[$f['key']] ?? '') === '1')->pluck('bind')->unique()->sort()->values()->all();
    };
    expect($ticked($forms[0]))->toBe(['contract.check.as_is', 'contract.check.disclosure_received', 'contract.check.hoa_yes', 'contract.check.loan', 'contract.check.possession_closing',
        'contract.check.survey_existing', 'contract.check.survey_fallback_buyer', 'contract.check.title_seller', 'contract.check.water_received'])
        ->and($ticked($forms[1]))->toBe(['contract.check.buyer_approval', 'contract.check.conventional']);
    expect($text((int) $forms[1]->id, 1))->toMatch('/principal amount of \$ 400,000\.00/')
        // QA 28 Dec (#15): the loan term and rate limits are filled too.
        ->and($text((int) $forms[1]->id, 1))->toMatch('/due in full in\s*30\s*year/')->toMatch('/not to exceed\s*7\.5\s*%/');
    // QA 28 Dec (#32, #33): the survey days and As Is are on the contract.
    expect($text((int) $forms[0]->id, 3))->toMatch('/Within\s*5\b/');

    // Who signs: one line for the missing seller, never 18 "unassigned" ones.
    $problems = app(Packets::class)->check($packet->ulid, $this->agent);
    expect(collect($problems)->filter(fn ($p) => str_contains($p, 'unassigned')))->toBeEmpty()
        ->and(collect($problems)->filter(fn ($p) => str_contains($p, 'Add the seller')))->toHaveCount(1);
})->skip(fn (): bool => ! is_executable('/usr/bin/qpdf') && ! is_executable('/usr/local/bin/qpdf'), 'qpdf missing');

it('keeps every word of long special terms, refuses approval with no closing date, and asks only people with a box to sign (QA 21 Dec B111, B115, B123)', function (): void {
    $special = 'QA test TX-17: Seller will leave the washer, dryer and refrigerator in place. Seller will give Buyer copies of the last two years of utility bills within 3 days. '
        .'Closing at the Test Title Co Frisco office. Keys handed over at funding. END-OF-TERMS';
    foreach (['property_kind' => 'house', 'buyers' => 'Test Buyer Reed', 'sellers' => 'Sam Seller', 'price' => '438000', 'financing' => 'cash', 'earnest_money' => '4000',
        'option_fee' => '200', 'option_days' => '7', 'title_company' => 'Test Title Co', 'seller_contribution' => '0', 'possession' => 'closing', 'year_built' => '2004',
        'hoa' => 'no', 'other_sale' => 'no', 'survey' => 'existing', 'title_policy' => 'seller', 'disclosure' => 'received', 'survey_days' => '5', 'survey_fallback' => 'buyer', 'condition' => 'as_is', 'water' => 'received', 'warranty' => '0', 'special' => $special] as $k => $v) {
        caAnswer($this, $k, $v)->assertSessionHasNoErrors();
    }
    caAnswer($this, 'closing_date', null, true)->assertSessionHasNoErrors();
    caTrec($this, 'trec-20-19.pdf', 'TREC 20-19 One to Four Family Residential Contract (Resale)');
    $this->actingAs($this->agent)->post('/forms/deals/'.$this->deal->ulid.'/contract/prepare')->assertSessionHasNoErrors()->assertRedirect();
    $packet = DB::table('form_packets')->sole();
    $form = DB::table('form_packet_forms')->where('packet_id', $packet->id)->sole();

    // B111: the three lines together hold every word, and line 1 is no wider than its short blank.
    $fields = collect(json_decode((string) DB::table('form_templates')->where('id', $form->template_id)->value('fields'), true));
    $values = json_decode((string) $form->values, true);
    $lines = $fields->filter(fn ($f) => str_starts_with((string) ($f['bind'] ?? ''), 'contract.special_'))->sortBy('bind')->values();
    expect(trim(implode(' ', $lines->map(fn ($f) => $values[$f['key']] ?? '')->all())))->toBe($special)
        ->and(Pdf::fits((string) $values[$lines[0]['key']], (float) $lines[0]['w'], (float) $lines[0]['h']))->toBeTrue();

    // B115: the empty closing date is listed, and the broker can't approve until it is filled in.
    expect(app(Packets::class)->check($packet->ulid, $this->agent))->toContain('TREC 20-19 One to Four Family Residential Contract (Resale): the closing date is empty. Fill it in on this page before sending.');
    $this->actingAs($this->agent)->post('/forms/packets/'.$packet->ulid.'/broker')->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post('/forms/packets/'.$packet->ulid.'/broker/decide', ['approve' => true])->assertSessionHasErrors('packet');

    // B123: TREC 20-19 has no box for the buyer's agent, so she is not asked to sign.
    expect(DB::table('form_signers')->where('packet_id', $packet->id)->pluck('role')->all())->not->toContain('buyer_agent');
})->skip(fn (): bool => ! is_executable('/usr/bin/qpdf') && ! is_executable('/usr/local/bin/qpdf'), 'qpdf missing');

it('links one-word association boxes (Seller, Buyer, Deposit, Financing), and names each "Fill from" choice in plain words (QA 21 Dec B120, FL-02)', function (): void {
    $map = fn (string $name): ?string => FieldMapper::map([['name' => $name, 'type' => 'text', 'page' => 1, 'rect' => [72, 600, 300, 614]]], [[612, 792]])[0]['bind'];
    expect($map('Seller'))->toBe('seller.names')->and($map('Buyer'))->toBe('buyer.names')->and($map('Deposit'))->toBe('contract.earnest_money')
        ->and($map('Financing'))->toBe('contract.financing')->and($map('Seller Initials'))->toBeNull();
    expect(Packets::bindingLabels()['seller.names'])->toBe('Seller names (all)')
        ->and(Packets::bindingLabels()['contract.earnest_money'])->toStartWith('Contract: ');
});
