<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Core\Identity\Enums\UserKind;

/*
| Broker feedback (Dec 2026): a complete profile in about five minutes, with a reminder bar until it's done.
*/

beforeEach(function (): void {
    Storage::fake('public');
    $this->onTenantHost('acme');
    $this->agent = User::factory()->create(['kind' => UserKind::Agent, 'first_name' => 'Ann', 'last_name' => 'Agent', 'phone' => null]);
});

it('shows how complete the profile is, saves each part, and writes a bio from three answers', function (): void {
    $this->actingAs($this->agent)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('profileProgress', 0));
    $this->actingAs($this->agent)->get('/profile/finish')->assertInertia(fn (Assert $p) => $p->component('profile/finish')->where('percent', 0)->has('items', 7));

    $this->actingAs($this->agent)->post('/profile/finish', ['title' => 'Buyer Specialist', 'phone' => '(713) 555-0142', 'areas' => 'Katy, Cypress'])->assertSessionHasNoErrors();
    $this->actingAs($this->agent)->post('/profile/finish', ['photo' => UploadedFile::fake()->image('me.jpg', 600, 600)])->assertSessionHasNoErrors();
    $this->actingAs($this->agent)->get('/profile/finish')->assertInertia(fn (Assert $p) => $p->where('percent', 57)->where('details.title', 'Buyer Specialist')->whereNot('photo', null));

    $bio = $this->actingAs($this->agent)->postJson('/profile/finish/bio', ['years' => 'since 2015', 'areas' => 'Katy and West Houston', 'different' => 'I answer fast'])->assertOk()->json('bio');
    expect($bio)->toContain('Katy and West Houston')->toContain('since 2015');
    $this->actingAs($this->agent)->postJson('/profile/finish/bio', [])->assertUnprocessable();

    $this->actingAs($this->agent)->post('/profile/finish', ['bio' => $bio, 'instagram' => '@annsells', 'booking_url' => 'https://calendly.com/ann'])->assertSessionHasNoErrors();
    $this->actingAs($this->agent)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('profileProgress', null)); // 100%: no reminder
    // Saving one part kept the others.
    $this->actingAs($this->agent)->get('/profile/finish')->assertInertia(fn (Assert $p) => $p->where('percent', 100)->where('details.areas', 'Katy, Cypress'));
});

it('is for owners and agents only', function (): void {
    $staff = User::factory()->staff()->create();
    $this->actingAs($staff)->get('/profile/finish')->assertForbidden();
    $this->actingAs($staff)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('profileProgress', null));
});
