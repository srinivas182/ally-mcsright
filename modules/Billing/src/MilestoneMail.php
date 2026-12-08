<?php

declare(strict_types=1);

namespace Modules\Billing;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Owner's request (Dec 2026): a warm congratulation from Sunil when the agents' share reaches half, all or twice the fee. */
final class MilestoneMail extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $milestone, public readonly string $brokerage, public readonly int $share, public readonly int $fee,
        public readonly int $agents, public readonly string $month) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $signer = (array) config('core.welcome_signer');
        $name = $notifiable instanceof User ? trim((string) $notifiable->first_name) : '';
        $first = $name !== '' ? $name : 'there';
        $usd = fn (int $c): string => PartnerMilestones::usd($c);
        $when = CarbonImmutable::parse($this->month.'-01')->format('F');
        $net = $this->share - $this->fee;
        $lead = match ($this->milestone) {
            50 => "In {$when}, your agents' seats earned {$this->brokerage} **{$usd($this->share)}**: more than half of your **{$usd($this->fee)}** RightAlly package. That amount now comes off your bill each month.",
            100 => "In {$when}, your agents' seats earned {$this->brokerage} **{$usd($this->share)}**, more than your **{$usd($this->fee)}** package. Your website, CRM and transaction tools now cost you nothing.",
            default => "In {$when}, your agents' seats earned {$this->brokerage} **{$usd($this->share)}**, twice your **{$usd($this->fee)}** package. RightAlly is now paying you about **{$usd($net)} a month**.",
        };

        return (new MailMessage)
            ->subject(PartnerMilestones::headline($this->milestone, $this->share, $this->fee).', '.$first)
            ->greeting("Congratulations, {$first}.")
            ->line($lead)
            ->line("**Paying agents:** {$this->agents}  \n**Your share:** {$usd($this->share)}  \n**Your package:** {$usd($this->fee)}  \n**".($net >= 0 ? 'Net to you:** +'.$usd($net).' a month' : 'Left to pay:** '.$usd(-$net).' a month'))
            ->line('Each new agent who joins adds to it. Your monthly statement under Settings › Partner shows every line.')
            ->action('See my earnings', url('/settings/partner'))
            ->line('Thank you for building your brokerage with us.')
            ->salutation("Warm regards,  \n**".($signer['name'] ?? 'Sunil')."**  \n".($signer['title'] ?? 'CEO, RightAlly'));
    }
}
