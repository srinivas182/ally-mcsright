<?php

declare(strict_types=1);

use App\Models\User;

/* QA 19 Dec (Dinakar BUG-041): plurals and every word of a search find pages. */

it('finds My money for "payouts" and My commission plan for "commission plans"', function (): void {
    $this->onTenantHost('acme');
    $agent = User::factory()->create();
    $titles = fn (string $q): array => collect(collect($this->actingAs($agent)->getJson('/search?q='.urlencode($q))->json('groups'))->firstWhere('key', 'pages')['items'] ?? [])->pluck('title')->all();

    expect($titles('payouts'))->toContain('My money')
        ->and($titles('commission plans'))->toContain('My commission plan');
});
