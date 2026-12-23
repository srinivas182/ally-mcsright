<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/* QA 18 Dec (Dinakar BUG-026): a signed-in person's "not found" on a page that exists is recorded, to find its cause. */

it('records where a not found on a full page load came from', function (): void {
    $this->onTenantHost('acme');
    $agent = User::factory()->create();
    $this->actingAs($agent)->get('/contacts/01MA48VK8YM2D3V9V1XCYP6YMS')->assertNotFound();
    $row = DB::connection(Connections::control())->table('watchtower_incidents')->latest('id')->first();
    expect($row)->not->toBeNull()->and((string) json_encode($row, JSON_UNESCAPED_SLASHES))->toContain('contacts/{contact}')->toContain('Contact not found')->toContain('on acme.');
})->skip(fn (): bool => ! Schema::connection(Connections::control())->hasTable('watchtower_incidents'), 'no watchtower table');

/* WT-0XMTWQ and others: an address that belongs to no brokerage (a scanner trying old or made-up names) gets the
   neutral "not found" on purpose. That is not BUG-026, so it is not recorded as a problem. */
it('does not record the neutral not found of an address that belongs to no brokerage', function (): void {
    $before = DB::connection(Connections::control())->table('watchtower_incidents')->count();
    $this->get('http://no-such-brokerage.rightally.app/')->assertNotFound();
    expect(DB::connection(Connections::control())->table('watchtower_incidents')->count())->toBe($before);
})->skip(fn (): bool => ! Schema::connection(Connections::control())->hasTable('watchtower_incidents'), 'no watchtower table');
