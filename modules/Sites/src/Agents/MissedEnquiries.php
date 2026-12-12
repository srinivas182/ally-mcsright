<?php

declare(strict_types=1);

namespace Modules\Sites\Agents;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Notices\Notices;
use Modules\Core\Tenancy\Host;
use Modules\Core\Tenancy\TenantContext;
use Modules\Sites\Models\Site;

/**
 * Dec 2026: an agent without a plan (where agents pay, after the grace period) is shown, in their back office, how many
 * enquiries from their page went to the broker instead, with one link to choose a plan; and once a week, when there
 * were any, they are told. Visitors never see this.
 */
final class MissedEnquiries
{
    public function __construct(private readonly TenantContext $tenants) {}

    /** @return array{asked: int, url: string}|null  null when the person has a seat (or isn't an agent) */
    public function for(User $user): ?array
    {
        if (! $user->isKind(UserKind::Agent) || ! app()->bound('core.agent_has_seat') || (app('core.agent_has_seat'))($user)) {
            return null;
        }

        return ['asked' => $this->asked($user, CarbonImmutable::now()->subDays(30)), 'url' => '/plans'];
    }

    /** Weekly: tells each agent without a plan how many enquiries went to the broker in the last 7 days (only when some did). */
    public function weekly(): int
    {
        $told = 0;
        foreach (User::query()->where('kind', UserKind::Agent)->where('status', UserStatus::Active)->get() as $agent) {
            if ($this->for($agent) === null) {
                continue;
            }
            $asked = $this->asked($agent, CarbonImmutable::now()->subDays(7));
            if ($asked === 0 || ! Cache::add('missed-enquiries:'.$this->tenants->id().':'.$agent->id.':'.CarbonImmutable::now()->format('o-W'), true, now()->addDays(8))) {
                continue;
            }
            app(Notices::class)->add($agent, 'missed_enquiries', $asked === 1 ? '1 buyer or seller asked about you this week' : "{$asked} buyers and sellers asked about you this week",
                ($asked === 1 ? 'It went' : 'They went').' to your broker, because you don\'t have a RightAlly plan. Choose a plan and new enquiries come straight to you.',
                'https://'.Host::platformHostFor((string) $this->tenants->current()->slug).'/plans', false, true);
            $told++;
        }

        return $told;
    }

    private function asked(User $agent, CarbonImmutable $since): int
    {
        $slug = Site::query()->where('kind', 'agent')->where('user_id', $agent->id)->value('slug');

        return is_string($slug) && $slug !== '' ? AgentLeads::since('/agents/'.$slug, $since) : 0;
    }
}
