<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Modules\Core\Services\ConnectionCheck;

/* The OpenStreetMap check names RightAlly (anonymous requests get 406) and says "busy" when the free server is. */

it('checks an Overpass server as RightAlly, and says busy, not bad keys, when the server is overloaded', function (): void {
    Http::fakeSequence('overpass.example/*')->push(['elements' => []])->push('Bad gateway', 502)->push('Not acceptable', 406);
    $check = fn () => app(ConnectionCheck::class)->run('osm', 'test', ['host' => 'https://overpass.example/api/interpreter']);

    expect($check())->toBe(['ok' => true, 'message' => 'Connected. The keys work.']);
    Http::assertSent(fn (HttpRequest $r): bool => str_starts_with($r->header('User-Agent')[0] ?? '', 'RightAlly/1.0 (+'));
    expect($check()['message'])->toBe('The provider\'s server is busy or down just now (502), not a problem with your keys. Try again in a few minutes, or use another server.')
        ->and($check()['message'])->toContain('(406). Check the keys');
});
