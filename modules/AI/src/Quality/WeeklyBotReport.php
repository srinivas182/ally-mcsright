<?php

declare(strict_types=1);

namespace Modules\AI\Quality;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\AI\Models\AiAnswerFeedback;
use Modules\AI\Models\AiRequest;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Attributes\CrossTenantAccess;
use Modules\Core\Tenancy\CrossTenant;

/**
 * AI-7: one week of every bot, in one table for HQ: questions, failures, cost, speed and thumbs down, plus what the
 * website chat brought in (conversations, leads, calls and showings booked). Counts only: no questions, answers or names.
 */
#[CrossTenantAccess('HQ weekly AI report: counts per AI feature and website-chat outcomes across brokerages (no prompts, answers or names)')]
final class WeeklyBotReport
{
    /** The bots people talk to, by their plain names (every other AI feature is listed under its key). */
    public const BOTS = [
        'sites.ailly' => 'Website chat',
        'ai.assistant' => 'Back-office assistant',
        'crm.ai_responder' => 'Lead responder (texts and email)',
        'crm.reply_draft' => 'Inbox reply drafts',
        'crm.ask' => 'Ask your contacts',
        'insights.ask' => 'Ask your numbers',
        'docs.ask' => 'Ask a document',
        'docs.assistant' => 'Deal-IQ assistant',
        'docs.concierge' => 'Client deal concierge',
        'movewise.ailly' => 'Movewise chat',
    ];

    /** A bot needs a look when more than this share of its calls failed or its answers got a thumbs down. */
    public const WATCH_SHARE = 0.1;

    /**
     * @return array{from: string, to: string, bots: list<array{feature: string, name: string, calls: int, failed: int, cost_cents: int, avg_seconds: float, up: int, down: int, reason: string|null, watch: bool}>,
     *               website: array{conversations: int, questions: int, off_topic: int, leads: int, calls: int, showings: int}}
     */
    public function build(CarbonImmutable $to): array
    {
        $from = $to->subDays(7);
        $calls = CrossTenant::query(AiRequest::class, $this)->where('created_at', '>=', $from)->where('created_at', '<', $to)->where(fn ($q) => AiRequest::realUse($q))
            ->selectRaw("feature_key, count(*) as n, sum(case when status in ('ok', 'cached') then 0 else 1 end) as bad, sum(cost_microcents) as cost, avg(latency_ms) as ms,
                max(case when status in ('ok', 'cached') then null else failure_reason end) as reason")
            ->groupBy('feature_key')->get()->keyBy('feature_key');
        $votes = CrossTenant::query(AiAnswerFeedback::class, $this)->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->selectRaw('feature_key, sum(case when helpful then 1 else 0 end) as up, sum(case when helpful then 0 else 1 end) as down')
            ->groupBy('feature_key')->get()->keyBy('feature_key');

        $bots = [];
        foreach (array_unique([...array_keys(self::BOTS), ...$calls->keys()->all(), ...$votes->keys()->all()]) as $key) {
            $c = $calls->get($key);
            $v = $votes->get($key);
            $n = (int) $c?->getAttribute('n');
            $bad = (int) $c?->getAttribute('bad');
            $up = (int) $v?->getAttribute('up');
            $down = (int) $v?->getAttribute('down');
            if ($n === 0 && $up + $down === 0 && ! isset(self::BOTS[$key])) {
                continue;
            }
            $bots[] = ['feature' => (string) $key, 'name' => self::BOTS[$key] ?? (string) $key, 'calls' => $n, 'failed' => $bad,
                'cost_cents' => intdiv((int) $c?->getAttribute('cost'), 1_000_000), 'avg_seconds' => round((float) $c?->getAttribute('ms') / 1000, 1),
                'up' => $up, 'down' => $down, 'reason' => $c !== null && $bad > 0 ? (string) $c->getAttribute('reason') : null,
                'watch' => ($n >= 5 && $bad / $n > self::WATCH_SHARE) || ($up + $down >= 5 && $down / ($up + $down) > self::WATCH_SHARE)];
        }
        // The bots people talk to first, then the busiest features.
        usort($bots, fn (array $a, array $b): int => [! isset(self::BOTS[$a['feature']]), -$a['calls']] <=> [! isset(self::BOTS[$b['feature']]), -$b['calls']]);

        $w = DB::connection(Connections::cell())->table('ailly_conversations')->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->selectRaw("count(*) as n, coalesce(sum(visitor_messages), 0) as q, coalesce(sum(off_topic), 0) as off,
                sum(case when outcome = 'lead' then 1 else 0 end) as leads, sum(case when outcome = 'call' then 1 else 0 end) as calls,
                sum(case when outcome = 'showing' then 1 else 0 end) as showings")->first();

        return ['from' => $from->toDateString(), 'to' => $to->subDay()->toDateString(), 'bots' => $bots,
            'website' => ['conversations' => (int) ($w->n ?? 0), 'questions' => (int) ($w->q ?? 0), 'off_topic' => (int) ($w->off ?? 0),
                'leads' => (int) ($w->leads ?? 0), 'calls' => (int) ($w->calls ?? 0), 'showings' => (int) ($w->showings ?? 0)]];
    }
}
