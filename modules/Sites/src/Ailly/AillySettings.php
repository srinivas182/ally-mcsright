<?php

declare(strict_types=1);

namespace Modules\Sites\Ailly;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditLogger;
use Modules\Sites\Content\MediaLibrary;
use Modules\Sites\Models\Site;

/**
 * The brokerage's AIlly settings (specs/websites/11), kept with its website and used on its agents' websites too.
 *
 * - gate: when AIlly offers to take the visitor's name and phone. "after" (the default: after N answers, N = 5, and again
 *   every N answers; the visitor can keep chatting) or "booking" (only when booking a call or a showing). Every brokerage
 *   gives value first: the assistant never asks before answering and never stops answering to ask. An older "before"
 *   setting reads as "after".
 * - visitor_daily: most messages one visitor may send a day; daily_cap: most new conversations a day.
 */
final class AillySettings
{
    /** The default name carries the platform's name, so visitors learn it; brokers and agents can rename it. */
    public const DEFAULT_NAME = 'Ask RightAlly';

    /** The earlier default: a brokerage that never renamed it gets the new one. */
    public const OLD_DEFAULT_NAME = 'Ask Ally';

    /** Answers before the first gentle offer to take details (and between offers). */
    public const GATE_AFTER = 5;

    public const GATES = ['after', 'booking'];

    public const DEFAULTS = ['enabled' => true, 'name' => self::DEFAULT_NAME, 'photo' => null, 'greeting' => '', 'gate' => 'after', 'gate_after' => self::GATE_AFTER, 'visitor_daily' => 20, 'daily_cap' => 300,
        'team' => [], 'nudge' => true];

    /**
     * team: the agents who take bookings from the brokerage's website (empty: everyone who set their hours).
     * nudge: a gentle offer on listing pages after a while (no chat starts until the visitor clicks).
     *
     * @return array{enabled: bool, name: string, photo: string|null, greeting: string, gate: string, gate_after: int, visitor_daily: int, daily_cap: int, team: list<int>, nudge: bool}
     */
    public static function for(?Site $brokerage): array
    {
        $s = (array) (($brokerage !== null ? ($brokerage->settings ?? []) : [])['ailly'] ?? []);

        // FT1: on for every website unless the brokerage turns it off (within its daily limits).
        $name = (string) ($s['name'] ?? '');

        return ['enabled' => (bool) ($s['enabled'] ?? true), 'name' => $name === '' || $name === self::OLD_DEFAULT_NAME ? self::DEFAULT_NAME : $name,
            'photo' => is_string($s['photo'] ?? null) && $s['photo'] !== '' ? $s['photo'] : null, 'greeting' => (string) ($s['greeting'] ?? ''),
            'gate' => self::gate($s['gate'] ?? null), 'gate_after' => self::gateAfter($s['gate_after'] ?? null), 'visitor_daily' => max(5, min(100, (int) ($s['visitor_daily'] ?? 20))),
            'daily_cap' => max(10, min(10_000, (int) ($s['daily_cap'] ?? 300))),
            'team' => array_values(array_map('intval', array_filter(is_array($s['team'] ?? null) ? $s['team'] : [], 'is_numeric'))), 'nudge' => (bool) ($s['nudge'] ?? true)];
    }

    /** @param array<string, mixed> $in */
    public static function save(Site $brokerage, array $in, User $by): void
    {
        $name = trim((string) ($in['name'] ?? self::DEFAULT_NAME));
        if (mb_strlen($name) > 30 || preg_match('/[<>{}]/', $name) === 1) {
            throw ValidationException::withMessages(['name' => 'Use a short name (up to 30 characters).']);
        }
        $old = self::for($brokerage);
        $new = ['enabled' => (bool) ($in['enabled'] ?? false), 'name' => $name !== '' ? $name : self::DEFAULT_NAME, 'photo' => self::photo($in['photo'] ?? null), 'greeting' => mb_substr(trim(strip_tags((string) ($in['greeting'] ?? ''))), 0, 240),
            'gate' => self::gate($in['gate'] ?? null), 'gate_after' => self::gateAfter($in['gate_after'] ?? null), 'visitor_daily' => max(5, min(100, (int) ($in['visitor_daily'] ?? 20))),
            'daily_cap' => max(10, min(10_000, (int) ($in['daily_cap'] ?? 300))),
            'team' => array_slice(array_values(array_unique(array_map('intval', array_filter(is_array($in['team'] ?? null) ? $in['team'] : [], 'is_numeric')))), 0, 200),
            'nudge' => (bool) ($in['nudge'] ?? true)];
        $brokerage->settings = [...($brokerage->settings ?? []), 'ailly' => $new];
        $brokerage->save();
        app(AuditLogger::class)->record('sites.ailly.settings', $brokerage, changes: ['ailly' => ['old' => $old, 'new' => $new]], severity: 'notice');
    }

    /**
     * Who the assistant is on a website: on an agent's website the agent's own name and photo for it (if they set
     * them), otherwise the brokerage's; the brokerage's default is "Ask RightAlly" with the built-in illustration.
     *
     * @return array{name: string, photo: string|null}
     */
    public static function persona(?Site $site, ?Site $brokerage): array
    {
        $b = self::for($brokerage);
        $a = $site !== null && $site->kind === 'agent' ? (array) (($site->settings ?? [])['ailly'] ?? []) : [];
        $name = trim((string) ($a['name'] ?? ''));
        $photo = is_string($a['photo'] ?? null) && $a['photo'] !== '' ? $a['photo'] : $b['photo'];

        $name = $name !== '' ? $name : $b['name'];
        // QA 16 Dec (Dinakar FB-6): on a brokerage's own website the default assistant carries the brokerage's name.
        if ($name === self::DEFAULT_NAME && $brokerage !== null && trim($brokerage->displayName()) !== '' && $brokerage->displayName() !== 'Our brokerage') {
            $name = mb_substr('Ask '.$brokerage->displayName(), 0, 40);
        }

        return ['name' => $name, 'photo' => $photo !== null ? app(MediaLibrary::class)->url($photo, 'thumb') : null];
    }

    /** An agent's own name and photo for the assistant on their website (empty = the brokerage's). */
    public static function saveAgentPersona(Site $agentSite, ?string $name, ?string $photo, User $by): void
    {
        $name = trim((string) $name);
        if (mb_strlen($name) > 30 || preg_match('/[<>{}]/', $name) === 1) {
            throw ValidationException::withMessages(['ailly_name' => 'Use a short name (up to 30 characters).']);
        }
        $agentSite->settings = [...($agentSite->settings ?? []), 'ailly' => ['name' => $name, 'photo' => self::photo($photo)]];
        $agentSite->save();
        app(AuditLogger::class)->record('sites.ailly.agent_persona', $agentSite, metadata: ['name' => $name], severity: 'info');
    }

    /** A photo from this brokerage's media library (by id), or none. */
    private static function photo(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        if (app(MediaLibrary::class)->find($value) === null) {
            throw ValidationException::withMessages(['photo' => 'Choose a photo from your media library.']);
        }

        return $value;
    }

    /** "after" or "booking"; anything else (including the retired "before") is "after". */
    public static function gate(mixed $gate): string
    {
        return in_array($gate, self::GATES, true) ? (string) $gate : 'after';
    }

    /** 3 to 10 answers (older settings below 3 read as 3, so visitors always get real answers first). */
    public static function gateAfter(mixed $n): int
    {
        return max(3, min(10, $n === null || $n === '' ? self::GATE_AFTER : (int) $n));
    }

    /** @param array{name: string, greeting: string} $s */
    public static function greeting(array $s, string $name): string
    {
        // "Ask RightAlly" introduces itself as "the RightAlly assistant", never "Hi, I'm Ask RightAlly".
        $who = preg_match('/^Ask\s+(.+)$/i', trim($name), $m) === 1 ? 'the '.$m[1].' assistant' : $name;

        return $s['greeting'] !== '' ? $s['greeting']
            : 'Hi! I\'m '.$who.'. I can help you find homes, answer questions about buying or selling, or connect you with an agent. What are you looking for?';
    }
}
