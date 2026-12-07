<?php

declare(strict_types=1);

namespace Modules\AI\Console;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Modules\AI\AiFailureAlert;
use Modules\AI\Models\AiRequest;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Tenancy\Attributes\CrossTenantAccess;
use Modules\Core\Tenancy\CrossTenant;

/**
 * Every 15 minutes: tells HQ when an AI feature is failing (more than a fifth of at least 5 calls in the last hour),
 * with the provider's own reason, so a broken key or model is fixed within the hour, not found days later. Each
 * feature is reported at most once every 6 hours.
 */
#[CrossTenantAccess('Reads AI request results across brokerages (no prompts or answers) and emails RightAlly HQ staff')]
final class WatchAiFailures extends Command
{
    protected $signature = 'ai:failure-watch';

    protected $description = 'Email HQ when an AI feature is failing';

    public const MIN_CALLS = 5;

    public const SHARE = 0.2;

    public function handle(): int
    {
        $rows = CrossTenant::query(AiRequest::class, $this)->where('created_at', '>=', now()->subHour())
            ->where(fn ($q) => AiRequest::realUse($q))
            ->selectRaw("feature_key, count(*) as n, sum(case when status in ('ok', 'cached') then 0 else 1 end) as bad, max(failure_reason) as reason")
            ->groupBy('feature_key')->get();
        $failing = [];
        foreach ($rows as $r) {
            $n = (int) $r->getAttribute('n');
            $bad = (int) $r->getAttribute('bad');
            $key = 'ai-failure-alert:'.$r->getAttribute('feature_key');
            if ($n >= self::MIN_CALLS && $bad / $n > self::SHARE && Cache::add($key, true, now()->addHours(6))) {
                $failing[] = ['feature' => (string) $r->getAttribute('feature_key'), 'calls' => $n, 'failed' => $bad, 'reason' => (string) $r->getAttribute('reason')];
            }
        }
        if ($failing === []) {
            $this->info('No AI feature is failing.');

            return self::SUCCESS;
        }
        $hq = CrossTenant::query(User::class, $this)->where('kind', UserKind::HqStaff)->where('status', 'active')->get();
        if ($hq->isNotEmpty()) {
            Notification::send($hq, new AiFailureAlert($failing));
        }
        $this->warn(count($failing).' AI feature(s) failing.');

        return self::SUCCESS;
    }
}
