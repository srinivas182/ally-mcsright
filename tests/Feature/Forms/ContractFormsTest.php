<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Core\Tenancy\TenantContext;
use Modules\Setup\Guide\Guide;

/* Owner's request (19 Dec 2026): a "Contract forms" setup step listing the forms Ally fills for the brokerage's state. */

beforeEach(function (): void {
    Storage::fake('local');
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create();
});

function cfState(object $t, string $state): void
{
    $t->tenant->forceFill(['state_code' => $state])->save();
    app(TenantContext::class)->set($t->tenant->fresh());
}

it('lists a Florida brokerage\'s missing forms, adds one uploaded from the list, and counts it in setup', function (): void {
    cfState($this, 'FL');
    $this->actingAs($this->owner)->get('/forms/contract-forms')->assertOk()->assertInertia(fn (Assert $p) => $p->component('forms/contract-forms')
        ->where('checklist.supported', true)->where('checklist.auto', false)->where('checklist.ready', false)->where('checklist.missing', 3)
        ->where('checklist.groups.0.forms', fn ($forms) => collect($forms)->where('needed', true)->pluck('name')->contains('"AS IS" Residential Contract For Sale And Purchase (Florida Realtors/Florida Bar)')));
    expect(collect(app(Guide::class)->readiness()['steps'])->firstWhere('key', 'forms'))->toMatchArray(['done' => false, 'href' => '/forms/contract-forms']);

    $pdf = new FPDF('P', 'pt', 'Letter');
    $pdf->AddPage();
    foreach (['"AS IS" Residential Contract For Sale And Purchase (Florida Realtors/Florida Bar)', 'Residential Contract For Sale And Purchase (Florida Realtors/Florida Bar)', 'Your listing agreement'] as $name) {
        $this->actingAs($this->owner)->post('/forms/templates', ['name' => $name, 'file' => UploadedFile::fake()->createWithContent('f.pdf', $pdf->Output('S'))])->assertSessionHasNoErrors();
    }
    $this->actingAs($this->owner)->get('/forms/contract-forms')->assertInertia(fn (Assert $p) => $p->where('checklist.ready', true)->where('checklist.missing', 0));
    expect(collect(app(Guide::class)->readiness()['steps'])->firstWhere('key', 'forms')['done'])->toBeTrue();
})->skip(fn (): bool => ! class_exists(FPDF::class), 'FPDF missing');

it('tells a Texas brokerage RightAlly adds the TREC forms, and leaves out states the assistant does not cover', function (): void {
    cfState($this, 'TX');
    $this->actingAs($this->owner)->get('/forms/contract-forms')->assertInertia(fn (Assert $p) => $p->where('checklist.auto', true)
        ->where('checklist.state_name', 'Texas'));
    cfState($this, 'CA');
    $this->actingAs($this->owner)->get('/forms/contract-forms')->assertInertia(fn (Assert $p) => $p->where('checklist.supported', false));
    expect(collect(app(Guide::class)->readiness()['steps'])->firstWhere('key', 'forms'))->toBeNull();
    $this->actingAs(User::factory()->create())->get('/forms/contract-forms')->assertForbidden();
});
