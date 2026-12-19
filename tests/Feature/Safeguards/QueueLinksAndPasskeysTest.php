<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Modules\Core\Http\Middleware\ConfirmPasswordInline;
use Modules\Core\Identity\Http\Middleware\PasskeysForThisHost;
use Modules\Core\Identity\Security\VerifyBrokeragePasskey;
use Modules\Core\Tenancy\TenantContext;

/*
| QA1: a link built while a brokerage's job runs (an email's "Open contact") points at that brokerage's back office,
| and a passkey is offered for the address the person is on (acme-office.rightally.app), not the platform's own.
*/

final class QaLinkJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue;

    public function handle(): void
    {
        Cache::put('qa1.link', url('/contacts/abc'));
    }
}

it('builds links in a brokerage job on that brokerage\'s back-office address', function (): void {
    config(['queue.default' => 'database']);
    $tenant = $this->onTenantHost('acme');
    QaLinkJob::dispatch();
    URL::forceRootUrl('http://app.rightally.io'); // as a worker sees it: the platform's own address
    $this->artisan('queue:work', ['--once' => true, '--stop-when-empty' => true]);
    $host = $tenant->primaryDomain()->host;
    // The scheme follows the address the app runs on (https in production).
    expect(parse_url((string) Cache::get('qa1.link'), PHP_URL_HOST))->toBe($host)
        ->and(parse_url((string) Cache::get('qa1.link'), PHP_URL_PATH))->toBe('/contacts/abc');
});

it('offers passkeys for the address the person is on', function (): void {
    $tenant = $this->onTenantHost('acme');
    $user = User::factory()->owner()->create();
    $host = $tenant->primaryDomain()->host;
    $this->actingAs($user)->get('http://'.$host.'/settings/security');
    // 16 Dec 2026: one passkey for all of a brokerage's RightAlly addresses (back office and website).
    $platform = (string) config('core.platform_domain');
    expect(config('passkeys.relying_party_id'))->toBe(str_ends_with($host, '.'.$platform) ? $platform : $host)
        ->and(config('passkeys.allowed_origins'))->toBe(['http://'.$host]); // only the address actually in use may sign in

    expect(PasskeysForThisHost::relyingParty('acme-office.'.$platform))->toBe($platform)
        ->and(PasskeysForThisHost::relyingParty('acme.'.$platform))->toBe($platform)
        ->and(PasskeysForThisHost::relyingParty((string) config('core.hq_host')))->toBe((string) config('core.hq_host')) // HQ keeps its own
        ->and(PasskeysForThisHost::relyingParty('www.acmehomes.com'))->toBe('www.acmehomes.com'); // a brokerage's own domain
});

it('lets someone add a passkey right after signing in without a password box, and asks again later (QA 15 Dec, Deeksha B013)', function (): void {
    $tenant = $this->onTenantHost('acme');
    $user = User::factory()->owner()->create();
    $host = 'http://'.$tenant->primaryDomain()->host;
    $signedIn = ConfirmPasswordInline::SIGNED_IN;

    $this->actingAs($user)->withSession([$signedIn => time() - 60])->getJson($host.'/user/passkeys/options')->assertOk();
    $this->actingAs($user)->withSession([$signedIn => time() - 3600])->getJson($host.'/user/passkeys/options')->assertStatus(423);
    // Only adding a passkey: removing one still needs the password.
    expect(ConfirmPasswordInline::SIGNED_IN)->toBe('auth.signed_in_at');
});

it('removes brokerage passkeys made before the shared address, only with --force, and keeps HQ and newer ones (16 Dec)', function (): void {
    $this->onTenantHost('acme');
    $owner = User::factory()->owner()->create();
    $hq = User::factory()->hqStaff()->create();
    $add = fn (User $u, string $id, string $at) => DB::table('passkeys')->insert(['user_id' => $u->id, 'name' => 'Phone', 'credential_id' => $id, 'credential' => '{}', 'created_at' => $at, 'updated_at' => $at]);
    $add($owner, 'old', '2026-12-15 10:00:00');
    $add($owner, 'new', '2026-12-16 06:00:00');
    $add($hq, 'hq-old', '2026-12-15 10:00:00');

    $this->artisan('security:remove-old-passkeys')->expectsOutputToContain('Old brokerage passkeys: 1, belonging to 1 people')->assertSuccessful();
    expect(DB::table('passkeys')->count())->toBe(3);

    $this->artisan('security:remove-old-passkeys --force')->expectsOutputToContain('Removed 1.')->assertSuccessful();
    expect(DB::table('passkeys')->orderBy('credential_id')->pluck('credential_id')->all())->toBe(['hq-old', 'new']);
});

it('says "Passkey not recognized" for a passkey whose person is in another brokerage or removed, instead of crashing (Watchtower 19 Dec)', function (): void {
    $this->onTenantHost('acme');
    $mine = User::factory()->create();
    $gone = User::factory()->create();
    $this->onTenantHost('other');
    $theirs = User::factory()->create();
    foreach ([[$mine, 'mine'], [$gone, 'gone'], [$theirs, 'theirs']] as [$u, $id]) {
        DB::table('passkeys')->insert(['user_id' => $u->id, 'name' => 'Phone', 'credential_id' => $id, 'credential' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    }
    app(TenantContext::class)->set($mine->tenant()->first());
    $gone->delete();
    $key = fn (string $id): Passkey => Passkey::query()->where('credential_id', $id)->firstOrFail();

    expect(app(VerifyPasskey::class))->toBeInstanceOf(VerifyBrokeragePasskey::class)
        ->and(VerifyBrokeragePasskey::belongsHere($key('mine'))->credential_id)->toBe('mine');
    expect(fn () => VerifyBrokeragePasskey::belongsHere($key('theirs')))->toThrow(InvalidPasskeyException::class, 'Passkey not recognized');
    expect(fn () => VerifyBrokeragePasskey::belongsHere($key('gone')))->toThrow(InvalidPasskeyException::class, 'Passkey not recognized');
});
