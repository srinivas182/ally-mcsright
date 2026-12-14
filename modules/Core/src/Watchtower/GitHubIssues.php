<?php

declare(strict_types=1);

namespace Modules\Core\Watchtower;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Dec 2026 (owner's request): serious Watchtower problems become GitHub issues, so a daily task can find the cause,
 * fix it with a test, and ship it once every check passes. The issue closes itself when Watchtower sees the problem is
 * fixed, resolved or ignored, and reopens if it comes back.
 *
 * The repository is public, so an issue holds only what is safe in public: the kind of problem, the error's class, the
 * route pattern, where in our code, how often, the releases and the top frames of the trace. Never the error message,
 * addresses, brokerage names, the AI's notes or anything about a person; those stay in HQ › Watchtower. Problems in
 * sensitive areas (sign-in, permissions, one brokerage's data, money) get a bare issue marked for the owner, so nobody
 * learns about a weakness before it's fixed, and the daily task asks the owner instead of fixing it alone.
 *
 * Off until WATCHTOWER_GITHUB_TOKEN is set: a fine-grained token that can only read and write issues on this repository.
 */
final class GitHubIssues
{
    /** Issues opened per run, so a bad minute never floods GitHub. */
    public const PER_RUN = 10;

    public const LABEL = 'watchtower';

    public const OWNER_LABEL = 'needs-owner';

    /** Kinds about the server rather than our code: the daily task suggests server commands for these. */
    public const SERVER_KINDS = ['check', 'queue', 'downtime', 'scheduler'];

    private const SENSITIVE = '/auth|login|password|two.?factor|passkey|permission|polic(y|ies)|access|tenan|guard|impersonat|session|csrf|token|billing|payout|payment|stripe|wallet|commission|invoice|dwolla|plaid|revenue|split|bank|ledger|w9|1099/i';

    public static function enabled(): bool
    {
        return (string) config('core.watchtower.github.token') !== '' && (string) config('core.watchtower.github.repo') !== '';
    }

    /** @return array{opened: int, closed: int, reopened: int} */
    public function sync(): array
    {
        $done = ['opened' => 0, 'closed' => 0, 'reopened' => 0];
        if (! self::enabled()) {
            return $done;
        }
        $new = Incident::query()->whereNull('github_issue')->whereIn('status', Incident::OPEN)
            ->where(fn ($q) => $q->whereIn('severity', ['critical', 'high'])->orWhereNotNull('regressed_at'))
            ->where('last_seen_at', '>=', now()->subDays(2))
            ->orderByRaw("case severity when 'critical' then 0 when 'high' then 1 else 2 end")->orderByDesc('last_seen_at')->limit(self::PER_RUN)->get();
        foreach ($new as $i) {
            if (self::sameAsScheduledTask($i)) {
                $i->forceFill(['github_issue' => 0, 'github_synced_at' => now()])->save(); // 0: covered by the scheduled task's issue

                continue;
            }
            $sensitive = self::sensitive($i);
            $labels = [self::LABEL, 'severity:'.$i->severity, ...($sensitive ? [self::OWNER_LABEL] : []), ...(in_array($i->kind, self::SERVER_KINDS, true) ? ['server'] : [])];
            $number = $this->call('post', '/issues', ['title' => self::title($i, $sensitive), 'body' => self::body($i, $sensitive), 'labels' => $labels])['number'] ?? null;
            if (is_int($number)) {
                $i->forceFill(['github_issue' => $number, 'github_open' => true, 'github_synced_at' => now()])->save();
                $done['opened']++;
            }
        }
        foreach (Incident::query()->where('github_issue', '>', 0)->where('github_open', true)->whereNotIn('status', Incident::OPEN)->limit(50)->get() as $i) {
            $this->call('post', '/issues/'.$i->github_issue.'/comments', ['body' => match ($i->status) {
                'fixed' => 'Watchtower: marked fixed'.($i->fixed_in !== null ? ' in release '.$i->fixed_in : '').'. Closing.',
                'ignored' => 'Watchtower: HQ chose to ignore this problem. Closing.',
                default => 'Watchtower: no longer happening. Closing.',
            }]);
            if ($this->call('patch', '/issues/'.$i->github_issue, ['state' => 'closed', 'state_reason' => $i->status === 'ignored' ? 'not_planned' : 'completed']) !== null) {
                $i->forceFill(['github_open' => false, 'github_synced_at' => now()])->save();
                $done['closed']++;
            }
        }
        foreach (Incident::query()->where('github_issue', '>', 0)->where('github_open', false)->whereIn('status', Incident::OPEN)->limit(20)->get() as $i) {
            $this->call('post', '/issues/'.$i->github_issue.'/comments', ['body' => 'Watchtower: this came back'.($i->last_release !== null ? ' in release '.$i->last_release : '')
                .' ('.$i->occurrences.' times in all). Reopening.']);
            if ($this->call('patch', '/issues/'.$i->github_issue, ['state' => 'open']) !== null) {
                $i->forceFill(['github_open' => true, 'github_synced_at' => now()])->save();
                $done['reopened']++;
            }
        }

        return $done;
    }

    /**
     * A failed scheduled task is recorded twice: as the task that failed and as the scheduler's own "exit code 1"
     * error. One issue (the task's) is enough.
     */
    public static function sameAsScheduledTask(Incident $i): bool
    {
        return in_array($i->kind, ['exception', 'scheduler'], true) && $i->exception_class !== null && str_contains((string) strtok((string) $i->trace, "\n"), 'Console/Scheduling/ScheduleRunCommand.php');
    }

    /** Sign-in, permissions, tenant separation and money: kept out of public detail. */
    public static function sensitive(Incident $i): bool
    {
        return preg_match(self::SENSITIVE, implode(' ', [(string) $i->exception_class, (string) $i->file, (string) $i->location])) === 1;
    }

    public static function title(Incident $i, bool $sensitive): string
    {
        $kind = Incident::KINDS[$i->kind] ?? $i->kind;
        if ($sensitive) {
            return "[Watchtower] {$i->reference()}: {$kind} in a sensitive area";
        }
        $what = in_array($i->kind, self::SERVER_KINDS, true) ? self::serverLabel($i) : trim(class_basename((string) $i->exception_class).($i->file !== null ? ' in '.basename($i->file).':'.$i->line : ''));

        return mb_substr("[Watchtower] {$i->reference()}: {$kind}".($what !== '' ? ": {$what}" : ''), 0, 200);
    }

    /** A server check's name without its message ("Database: …" → "Database"), which can name hosts or accounts. */
    private static function serverLabel(Incident $i): string
    {
        // "Scheduled task "ai:eval" failed (exit code 1)": split at ": " so a command's own colon stays.
        return trim(mb_substr(explode(': ', $i->title, 2)[0], 0, 80));
    }

    /** Only what's safe in a public repository (see the class note). */
    public static function body(Incident $i, bool $sensitive): string
    {
        $head = [
            '**Watchtower problem:** '.$i->reference(),
            '**Kind:** '.(Incident::KINDS[$i->kind] ?? $i->kind).' · **Severity:** '.(Incident::SEVERITIES[$i->severity] ?? $i->severity)
                .($i->regressed_at !== null ? ' · **came back after being marked fixed'.($i->fixed_in !== null ? " in {$i->fixed_in}" : '').'**' : ''),
        ];
        $tail = ['', 'Full details (the error message and Watchtower\'s AI root cause) are in HQ › Watchtower › '.$i->reference().'. This issue closes itself when Watchtower sees the problem is fixed.',
            '', '<!-- watchtower:'.$i->reference().' -->'];
        if ($sensitive) {
            return implode("\n", [...$head, '', 'This is in a sensitive area (sign-in, permissions, brokerage data or money), so the details stay in Watchtower. **The owner decides how to fix it; the daily fix task does not change this code on its own.**', ...$tail]);
        }
        $lines = [...$head, '**Releases:** first seen in '.($i->first_release ?? '?').', last seen in '.($i->last_release ?? '?')];
        if (in_array($i->kind, self::SERVER_KINDS, true)) {
            $lines[] = '**Problem:** '.self::serverLabel($i).' (the details are in Watchtower)';
        }
        if ($i->exception_class !== null) {
            $lines[] = '**Error type:** `'.$i->exception_class.'`';
        }
        if ($i->location !== null) {
            $lines[] = '**Where:** `'.$i->location.'`'.($i->surface !== null ? ' ('.$i->surface.')' : '');
        }
        if ($i->file !== null && $i->file !== '') {
            $lines[] = '**In our code at:** `'.$i->file.':'.$i->line.'`';
        }
        $lines[] = '**How often:** '.$i->occurrences.' time'.($i->occurrences === 1 ? '' : 's').' since '.$i->first_seen_at->toDateString()
            .($i->brokerages > 0 ? '; '.$i->brokerages.' brokerage'.($i->brokerages === 1 ? '' : 's').' affected' : '');
        if ($i->trace !== null && $i->trace !== '') {
            // The "Caused by" line carries the earlier error's message: its class only.
            $frames = implode("\n", array_map(fn (string $l): string => str_starts_with($l, 'Caused by ') ? (string) preg_replace('/^Caused by ([^:]+):.*$/', 'Caused by $1 (message in Watchtower)', $l) : $l,
                array_slice(explode("\n", $i->trace), 0, 16)));
            $lines = [...$lines, '', '**Stack trace (top frames, arguments removed):**', '```', $frames, '```'];
        }

        return implode("\n", [...$lines, ...$tail]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function call(string $method, string $path, array $data): ?array
    {
        try {
            $res = Http::withToken((string) config('core.watchtower.github.token'))->acceptJson()->withHeaders(['X-GitHub-Api-Version' => '2022-11-28'])->timeout(15)
                ->{$method}('https://api.github.com/repos/'.config('core.watchtower.github.repo').$path, $data);
            if ($res->successful()) {
                return (array) $res->json();
            }
            Log::warning('Watchtower: GitHub said '.$res->status().' to '.$method.' '.$path);
        } catch (\Throwable $e) {
            Log::warning('Watchtower: GitHub could not be reached ('.$e::class.')');
        }

        return null;
    }
}
