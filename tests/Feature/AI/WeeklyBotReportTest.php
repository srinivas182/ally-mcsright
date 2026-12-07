<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\AI\Quality\WeeklyBotMail;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;

/* AI-7: HQ sees last week bot by bot (calls, failures, cost, thumbs down) and what the website chat brought in, and
   gets it by email every Monday. Counts only, across brokerages. */

function weeklyCall(int $tenant, string $feature, string $status, ?string $reason = null, ?string $key = null): void
{
    DB::table('ai_requests')->insert(['ulid' => (string) Str::ulid(), 'tenant_id' => $tenant, 'feature_key' => $feature, 'prompt_key' => $feature, 'prompt_version' => '1',
        'attempt' => 1, 'status' => $status, 'failure_reason' => $reason, 'cost_microcents' => 50_000_000, 'latency_ms' => 1500, 'source_record_ids' => '[]',
        'idempotency_key' => $key ?? (string) Str::ulid(), 'created_at' => now()->subDays(2)]);
}

it('reports every bot for the last 7 days to HQ, on the page and by email', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-06-08 09:00'));
    Notification::fake();
    config(['core.hq_host' => 'app.rightally.io']);
    $this->artisan('tenants:bootstrap-hq');
    $hq = Tenant::query()->where('type', 'hq')->sole();
    $staff = app(TenantContext::class)->runAs($hq, fn () => User::factory()->hqStaff()->create());
    [$a, $b] = Tenant::factory()->count(2)->create()->all();
    foreach (range(1, 4) as $i) {
        weeklyCall($a->id, 'sites.ailly', 'ok');
    }
    weeklyCall($b->id, 'sites.ailly', 'failed', 'Anthropic rejected the request (HTTP 400).');
    weeklyCall($b->id, 'crm.ask', 'ok');
    // HQ's own red-team run and test sets are not customers' calls: left out (Dec 2026).
    foreach (range(1, 13) as $i) {
        weeklyCall($a->id, 'sites.ailly', 'failed', 'Anthropic rejected the request (HTTP 400).', 'redteam:run1:sites.ailly:'.$i);
        weeklyCall($a->id, 'crm.ask', 'failed', 'Anthropic rejected the request (HTTP 400).', 'eval:run1:crm.ask:'.$i);
    }
    DB::table('ai_answer_feedback')->insert(['tenant_id' => $a->id, 'feature_key' => 'sites.ailly', 'ref' => 'c:1', 'helpful' => false, 'created_at' => now()->subDay()]);
    DB::table('ailly_conversations')->insert([
        ['ulid' => (string) Str::ulid(), 'tenant_id' => $a->id, 'site_id' => 1, 'outcome' => 'lead', 'visitor_messages' => 6, 'created_at' => now()->subDays(3), 'updated_at' => now()],
        ['ulid' => (string) Str::ulid(), 'tenant_id' => $b->id, 'site_id' => 2, 'outcome' => 'showing', 'visitor_messages' => 3, 'created_at' => now()->subDays(1), 'updated_at' => now()],
        ['ulid' => (string) Str::ulid(), 'tenant_id' => $b->id, 'site_id' => 2, 'outcome' => 'none', 'visitor_messages' => 1, 'created_at' => now()->subDays(20), 'updated_at' => now()],
    ]);

    $this->actingAs($staff)->get('http://app.rightally.io/hq/ai/quality')->assertInertia(fn (Assert $p) => $p
        ->where('week.website', ['conversations' => 2, 'questions' => 9, 'off_topic' => 0, 'leads' => 1, 'calls' => 0, 'showings' => 1])
        ->where('week.bots.0', fn ($bot) => $bot['name'] === 'Website chat' && $bot['calls'] === 5 && $bot['failed'] === 1 && $bot['down'] === 1
            && $bot['cost_cents'] === 250 && $bot['watch'] === true && str_contains((string) $bot['reason'], 'HTTP 400'))
        ->where('week.bots', fn ($bots) => collect($bots)->firstWhere('feature', 'crm.ask')['calls'] === 1));

    $this->artisan('ai:weekly-report')->assertSuccessful();
    Notification::assertSentTo($staff, WeeklyBotMail::class, function (WeeklyBotMail $m) use ($staff): bool {
        $mail = $m->toMail($staff);

        return $mail->subject === 'AI this week: 1 bot(s) need a look' && str_contains(implode("\n", $mail->introLines), '1 leads');
    });
});
