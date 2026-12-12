<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Modules\Core\Support\Connections;
use Modules\Roster\Verification\ServiceVerifier;

/* Dec 2026: the nightly license load writes only what changed (rewriting every license each night filled the disk). */

function licenceRows(): array
{
    return DB::connection(Connections::control())->table('licence_records')->where('state', 'FL')->orderBy('number')->get(['id', 'number', 'status', 'type'])
        ->map(fn ($r): array => (array) $r)->keyBy('number')->all();
}

it('keeps unchanged licenses as they are, updates changed ones, adds new ones and removes gone ones', function (): void {
    $head = "License Type,License Number,Full Name,License Status,License Expiration Date\n";
    expect(ServiceVerifier::load('FL', $head."SL,3001,\"DOE, JANE\",Current,2028-01-31\nSL,3002,\"ROE, RICK\",Current,2028-01-31\nSL,3003,\"POE, PAT\",Current,2028-01-31\n"))->toBe(3);
    // Florida's corporations come from their own file; the main file never removes them.
    $path = tempnam(sys_get_temp_dir(), 'cq');
    file_put_contents($path, $head."CQ,9001,ACME REALTY INC,Current,2028-01-31\n");
    ServiceVerifier::loadFile('FL', $path, null, 'CQ');
    $before = licenceRows();
    expect(array_map('strval', array_keys($before)))->toBe(['3001', '3002', '3003', '9001', 'CQ9001']);

    // Next night: Rick expired, Pat left the list, Sam is new; Jane is unchanged.
    expect(ServiceVerifier::load('FL', $head."SL,3001,\"DOE, JANE\",Current,2028-01-31\nSL,3002,\"ROE, RICK\",Expired,2028-01-31\nSL,3004,\"LEE, SAM\",Current,2029-01-31\n"))
        ->toBe(5);
    $after = licenceRows();
    expect(array_map('strval', array_keys($after)))->toBe(['3001', '3002', '3004', '9001', 'CQ9001'])
        ->and($after['3001']['id'])->toBe($before['3001']['id'])   // not deleted and added again
        ->and($after['3002']['id'])->toBe($before['3002']['id'])
        ->and($after['3002']['status'])->toBe('expired')
        ->and($after['CQ9001']['id'])->toBe($before['CQ9001']['id']);

    // The same file again changes nothing at all.
    $count = 0;
    DB::connection(Connections::control())->listen(function ($q) use (&$count): void {
        if (preg_match('/^\s*(insert|update|delete)/i', $q->sql) === 1 && str_contains($q->sql, 'licence_records')) {
            $count++;
        }
    });
    ServiceVerifier::load('FL', $head."SL,3001,\"DOE, JANE\",Current,2028-01-31\nSL,3002,\"ROE, RICK\",Expired,2028-01-31\nSL,3004,\"LEE, SAM\",Current,2029-01-31\n");
    expect($count)->toBe(0);
});
