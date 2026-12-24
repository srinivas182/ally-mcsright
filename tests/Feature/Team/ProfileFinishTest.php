<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Ads\Studio\StudioHeadshots;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Support\Connections;
use Modules\Core\Support\Phone;
use Modules\Sites\AgentSites;
use Modules\Sites\SiteSetup;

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
    $this->actingAs($this->agent)->get('/profile/finish')->assertInertia(fn (Assert $p) => $p->where('percent', 67) // 4 of the 6 needed (the meeting link is optional, QA 17 Dec B065)
        ->where('details.title', 'Buyer Specialist')->whereNot('photo', null));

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

it('makes studio versions of the photo from the cut-out, without touching the person, and uses the one picked (owner, Dec 2026)', function (): void {
    $this->actingAs($this->agent)->post('/profile/finish', ['photo' => UploadedFile::fake()->image('me.jpg', 600, 600)])->assertSessionHasNoErrors();
    // Without the photo tool there is no cut-out, so nothing to pick from.
    $this->actingAs($this->agent)->get('/profile/finish')->assertInertia(fn (Assert $p) => $p->where('studio', [])->where('photoTool', false));

    // A cut-out as remove.bg returns it: a transparent picture with the person in the middle.
    $cut = imagecreatetruecolor(500, 600);
    imagealphablending($cut, false);
    imagesavealpha($cut, true);
    imagefill($cut, 0, 0, imagecolorallocatealpha($cut, 0, 0, 0, 127));
    $skin = imagecolorallocatealpha($cut, 200, 150, 120, 0);
    imagefilledellipse($cut, 250, 200, 180, 220, $skin);
    imagefilledrectangle($cut, 120, 320, 380, 599, $skin);
    ob_start();
    imagepng($cut);
    Storage::disk('public')->put('studio/cut.png', (string) ob_get_clean());
    DB::connection(Connections::cell())->table('studio_brand_kits')->where('user_id', $this->agent->id)->update(['cutout_path' => 'studio/cut.png']);

    $options = app(StudioHeadshots::class)->make($this->agent);
    expect(array_column($options, 'key'))->toBe(['grey', 'white', 'warm', 'navy', 'brand']);
    $path = Str::after(parse_url($options[3]['url'], PHP_URL_PATH) ?: '', '/storage/');
    $img = imagecreatefromstring((string) Storage::disk('public')->get($path));
    expect([imagesx($img), imagesy($img)])->toBe([1024, 1024]);
    $px = imagecolorsforindex($img, imagecolorat($img, 512, 900));
    expect(abs($px['red'] - 200) + abs($px['green'] - 150) + abs($px['blue'] - 120))->toBeLessThan(6); // the person is unchanged (JPEG rounding only)

    $original = $this->actingAs($this->agent)->get('/profile/finish')->viewData('page')['props']['photo'];
    $this->actingAs($this->agent)->post('/profile/finish/headshot', ['choice' => 'navy'])->assertSessionHasNoErrors();
    $this->actingAs($this->agent)->get('/profile/finish')->assertInertia(fn (Assert $p) => $p->where('photo', $options[3]['url'])->has('studio', 5));
    $this->actingAs($this->agent)->post('/profile/finish/headshot', ['choice' => 'original'])->assertSessionHasNoErrors();
    $this->actingAs($this->agent)->get('/profile/finish')->assertInertia(fn (Assert $p) => $p->where('photo', $original));
    $this->actingAs($this->agent)->post('/profile/finish/headshot', ['choice' => 'nope'])->assertSessionHasErrors('choice');
});

it('takes only a real US phone and keeps it as (713) 555-0142 everywhere (QA 16 Dec, Deeksha B018, B021; Lakshmi B040)', function (): void {
    $this->actingAs($this->agent)->post('/profile/finish', ['phone' => '12457878787788787878'])->assertSessionHasErrors(['phone' => Phone::MESSAGE]);
    $this->actingAs($this->agent)->post('/profile/finish', ['phone' => '+17135550172'])->assertSessionHasNoErrors();
    $this->actingAs($this->agent)->get('/profile/finish')->assertInertia(fn (Assert $p) => $p->where('details.phone', '(713) 555-0172'));
    expect(Phone::format('7135550172'))->toBe('(713) 555-0172')
        ->and(Phone::format('Call the office'))->toBe('Call the office') // not a number: left as typed
        ->and(Phone::isUs('(555) 012-3456'))->toBeFalse();
});

it('starts a new agent website from the finished profile, without overwriting what the agent typed there (Story 1)', function (): void {
    $owner = User::factory()->owner()->create();
    $sites = app(SiteSetup::class);
    $sites->publish($sites->create('modern', ['name' => 'Acme Realty'], $owner), true, $owner);

    $this->actingAs($this->agent)->post('/profile/finish', ['title' => 'Buyer Specialist', 'phone' => '(713) 555-0142', 'areas' => 'Katy, Cypress',
        'bio' => 'Ann helps first-time buyers in Katy.', 'photo' => UploadedFile::fake()->image('me.jpg', 600, 600)])->assertSessionHasNoErrors();
    $this->actingAs($this->agent)->post('/settings/my-website')->assertSessionHasNoErrors();

    $info = (array) app(AgentSites::class)->forUser($this->agent)->info;
    expect($info['tagline'])->toBe('Buyer Specialist')->and($info['areas'])->toBe('Katy, Cypress')->and($info['bio'])->toBe('Ann helps first-time buyers in Katy.')
        ->and(Phone::format((string) $info['phone']))->toBe('(713) 555-0142')->and($info['photo'])->not->toBeEmpty();
});

it('uses the profile phone as the agent mobile for lead alerts when none is set, never replacing one (Story 2)', function (): void {
    $this->actingAs($this->agent)->post('/profile/finish', ['phone' => '(713) 555-0188'])->assertSessionHasNoErrors();
    expect($this->agent->fresh()->phone)->toBe('+17135550188');
    $this->actingAs($this->agent)->post('/profile/finish', ['phone' => '(713) 555-0199'])->assertSessionHasNoErrors();
    expect($this->agent->fresh()->phone)->toBe('+17135550188');
});
