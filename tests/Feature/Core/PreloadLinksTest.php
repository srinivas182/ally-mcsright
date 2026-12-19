<?php

declare(strict_types=1);

use Modules\Core\Http\Middleware\PreloadLinks;

/* 19 Dec 2026: Apache refuses a response header over 8 KB, so a long brokerage address showed "not found". */

it('lists preloaded files by path and keeps the Link header under 6 KB, however long the address and the list', function (): void {
    $assets = [];
    foreach (range(1, 120) as $i) {
        $assets["https://bluebonnet-qa-realty-office.rightally.app/build/assets/chunk-{$i}-AbCdEf12.js"] = ['rel="modulepreload"', 'as="script"', 'nonce="XhAmGR0QllbrFniuvzd9pwjOpQl6v0mnbST"'];
    }
    $header = PreloadLinks::header($assets);

    expect(strlen($header))->toBeLessThanOrEqual(PreloadLinks::MAX_BYTES)
        ->and($header)->toStartWith('</build/assets/chunk-1-AbCdEf12.js>; rel="modulepreload"; as="script"; nonce=')
        ->and($header)->not->toContain('rightally.app');
    expect(PreloadLinks::header(['https://x.test/build/a.css' => ['rel="preload"', 'as="style"']]))->toBe('</build/a.css>; rel="preload"; as="style"');
});
