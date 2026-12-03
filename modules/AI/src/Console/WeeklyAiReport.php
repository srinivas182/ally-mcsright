<?php

declare(strict_types=1);

namespace Modules\AI\Console;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;
use Modules\AI\Quality\WeeklyBotMail;
use Modules\AI\Quality\WeeklyBotReport;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Tenancy\Attributes\CrossTenantAccess;
use Modules\Core\Tenancy\CrossTenant;

/** AI-7: every Monday, emails HQ staff last week's AI report, bot by bot. */
#[CrossTenantAccess('Emails RightAlly HQ staff the weekly AI report (counts only)')]
final class WeeklyAiReport extends Command
{
    protected $signature = 'ai:weekly-report';

    protected $description = 'Email HQ last week\'s AI report, bot by bot';

    public function handle(WeeklyBotReport $reports): int
    {
        $report = $reports->build(CarbonImmutable::today());
        $hq = CrossTenant::query(User::class, $this)->where('kind', UserKind::HqStaff)->where('status', 'active')->get();
        if ($hq->isNotEmpty()) {
            Notification::send($hq, new WeeklyBotMail($report));
        }
        $this->info(count($report['bots']).' AI feature(s) reported to '.$hq->count().' HQ staff.');

        return self::SUCCESS;
    }
}
