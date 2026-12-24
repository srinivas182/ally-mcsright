<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Core\Identity\Notifications\SignInPausedNotification;
use Modules\Core\Security\Shield;
use Modules\Core\Support\Connections;

/* SEC1 (24 Dec 2026): blocking attackers, account lockout, stolen and idle sessions, two-step for admins at go-live. */

const ATTACKER = '8.8.4.4';
const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

beforeEach(function (): void {
    $this->tenant = $this->onTenantHost('acme');
    Notification::fake();
});

it('blocks an address that asks for a trap path, everywhere, and lets HQ lift it', function (): void {
    $this->withServerVariables(['REMOTE_ADDR' => ATTACKER])->get('/wp-login.php')->assertNotFound();
    expect(DB::connection(Connections::control())->table('security_blocks')->where('ip', ATTACKER)->value('reason'))->toContain('wp-login.php');

    $this->withServerVariables(['REMOTE_ADDR' => ATTACKER])->get('/login')->assertForbidden()->assertSee('Access from your network is paused');
    expect(DB::connection(Connections::control())->table('security_blocks')->where('ip', ATTACKER)->value('hits'))->toBe(1);

    app(Shield::class)->unblock(ATTACKER, 1);
    $this->withServerVariables(['REMOTE_ADDR' => ATTACKER])->get('/login')->assertOk();

    // A block ends by itself after a day.
    app(Shield::class)->block(ATTACKER, 'test');
    $this->travel(25)->hours();
    Cache::flush();
    $this->withServerVariables(['REMOTE_ADDR' => ATTACKER])->get('/login')->assertOk();
});

it('never blocks the server\'s own proxies or the team\'s allowed addresses', function (): void {
    expect(Shield::protected('127.0.0.1'))->toBeTrue()->and(Shield::protected('172.18.0.4'))->toBeTrue()->and(Shield::protected('10.1.2.3'))->toBeTrue()
        ->and(Shield::protected(ATTACKER))->toBeFalse();
    config(['core.shield_allow' => '8.8.4.0/24']);
    expect(Shield::protected(ATTACKER))->toBeTrue();
    $this->withServerVariables(['REMOTE_ADDR' => ATTACKER])->get('/.env')->assertNotFound();
    $this->withServerVariables(['REMOTE_ADDR' => ATTACKER])->get('/login')->assertOk();
    expect(Shield::isTrap('.well-known/security.txt'))->toBeFalse()->and(Shield::isTrap('.git/config'))->toBeTrue()->and(Shield::isTrap('wp-admin/setup.php'))->toBeTrue();
});

it('pauses an account after 20 wrong passwords in an hour from any addresses, emails the person, and blocks the guessing address', function (): void {
    $user = User::factory()->create(['email' => 'pat@acme.test']);
    foreach (range(1, 20) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => '9.9.'.intdiv($i, 5).'.'.$i])->post('/login', ['email' => 'pat@acme.test', 'password' => 'wrong-'.$i]);
    }
    Notification::assertSentTo($user, SignInPausedNotification::class);
    // Even the right password, from a new address, waits for the hour.
    expect($this->withServerVariables(['REMOTE_ADDR' => '9.9.9.9'])->post('/login', ['email' => 'pat@acme.test', 'password' => 'password'])->getStatusCode())->toBe(429);
    $this->assertGuest();

    // One address guessing many accounts is blocked everywhere.
    foreach (range(1, 20) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => ATTACKER])->post('/login', ['email' => "nobody{$i}@acme.test", 'password' => 'x']);
    }
    $this->withServerVariables(['REMOTE_ADDR' => ATTACKER])->get('/login')->assertForbidden();
});

it('ends a session that moves to another browser or country, but not on a browser update', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user)->withHeaders(['User-Agent' => BROWSER, 'CF-IPCountry' => 'US'])->get('/agent')->assertOk();
    $this->withHeaders(['User-Agent' => str_replace('131.0.0.0', '132.0.1.5', BROWSER), 'CF-IPCountry' => 'US'])->get('/agent')->assertOk(); // updated Chrome
    $this->withHeaders(['User-Agent' => BROWSER, 'CF-IPCountry' => 'RU'])->get('/agent')->assertRedirect('/login');
    $this->assertGuest();

    $this->actingAs($user)->withHeaders(['User-Agent' => BROWSER, 'CF-IPCountry' => 'US'])->get('/agent')->assertOk();
    $this->withHeaders(['User-Agent' => 'curl/8.5.0', 'CF-IPCountry' => 'US'])->get('/agent')->assertRedirect('/login');
    $this->assertGuest();
});

it('signs owners out after an hour without using RightAlly; agents keep their session', function (): void {
    config(['core.admin_idle_minutes' => 60]); // off in the rest of the test suite
    $owner = User::factory()->owner()->create();
    $this->actingAs($owner)->get('/users')->assertOk();
    $this->travel(30)->minutes();
    $this->get('/users')->assertOk();
    $this->travel(61)->minutes();
    $this->get('/users')->assertRedirect('/login');
    $this->assertGuest();

    $agent = User::factory()->create();
    $this->actingAs($agent)->get('/agent')->assertOk();
    $this->travel(90)->minutes();
    $this->get('/agent')->assertOk();
});

it('requires two-step sign-in for owners after 14 days once the go-live switch is on; agents stay optional', function (): void {
    $owner = User::factory()->owner()->withoutTwoFactor()->create();
    $agent = User::factory()->withoutTwoFactor()->create();
    $this->actingAs($owner)->get('/users')->assertOk(); // switch off (test period): optional

    config(['core.require_two_factor_for_admins' => true]);
    $this->actingAs($owner)->get('/users')->assertOk()->assertInertia(fn (Assert $p) => $p->where('security.secondFactorDaysLeft', 14));
    $this->travel(15)->days();
    $this->actingAs($owner)->get('/users')->assertRedirect('/settings/security');
    $this->actingAs($agent)->get('/agent')->assertOk();
});
