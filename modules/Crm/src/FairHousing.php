<?php

declare(strict_types=1);

namespace Modules\Crm;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\TenantContext;

/**
 * Wording that can steer buyers or refer to protected characteristics (US Fair Housing Act). One check for every
 * channel: ads, texts and emails, AIlly, websites, AI content, templates and listing descriptions
 * (specs/grow/12). A guardrail, not legal advice.
 *
 * screen() is the check with a record: it counts what each channel checked and logs every time it stopped,
 * removed or warned about wording, so the monthly audit pack can show what changed and why.
 */
final class FairHousing
{
    /** The channels in the audit pack. */
    public const CHANNELS = ['ads' => 'Ads', 'messages' => 'Texts and emails', 'ailly' => 'Ally website assistant', 'websites' => 'Websites and funnels',
        'ai_content' => 'AI drafts and summaries', 'templates' => 'Templates and plans', 'listings' => 'Listing descriptions'];

    public const FLAGS = ['safe neighborhood', 'safe neighbourhood', 'safe area', 'safe community', 'safe place to live', 'family-friendly', 'family friendly', 'good for families', 'perfect for families', 'ideal for families', 'young professionals', 'empty nesters',
        'perfect for young', 'great for kids', 'church', 'mosque', 'synagogue', 'integrated', 'exclusive neighborhood', 'no children',
        'adults only', 'walking distance to temple', 'traditional neighborhood', 'ethnic', 'bachelor pad', 'handicap',
        // Familial status, as people actually write it ("Perfect for a young family", "a growing family").
        'young family', 'young families', 'young couple', 'growing family', 'growing families', 'great for families', 'kid-friendly', 'kid friendly',
        // QA 28 Dec (BUG-094): age and family wording that names who should live there.
        'retiree', 'seniors', 'senior citizen', 'elderly', 'mature adults', 'perfect for a couple', 'ideal for a couple', 'great for a couple', 'perfect for couples',
        'ideal for couples', 'perfect for singles', 'ideal for singles', 'single person', 'newlyweds', 'exclusive community', 'exclusive enclave', 'exclusive area',
        'christian', 'jewish', 'muslim', 'hispanic neighborhood', 'able-bodied', 'no wheelchairs'];

    /**
     * QA 30 Dec (B158): words people type about themselves (a bio, a tagline, the areas they serve) are public too.
     * Refuses the save with the words found, per field, so they can be fixed before anyone sees them.
     *
     * @param  array<string, string|null>  $fields  field => text
     * @param  array<string, string>  $labels  field => what it is called on the page
     */
    public static function refuse(array $fields, array $labels = []): void
    {
        $errors = [];
        foreach ($fields as $field => $text) {
            $found = self::flags((string) $text);
            if ($found !== []) {
                $what = $labels[$field] ?? 'This text';
                $errors[$field] = "{$what} has words that can break Fair Housing rules: \"".implode('", "', $found).'". Describe the homes and your service, not who should live there.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @return list<string> the risky phrases found
     */
    public static function flags(string $text): array
    {
        $lower = mb_strtolower($text);

        // A phrase counts where a word starts ("seniors", "churches"), so "seniority" style words inside others still
        // match only when they begin a word.
        $found = array_values(array_filter(self::FLAGS, fn (string $flag): bool => preg_match('/(?<![\p{L}])'.preg_quote($flag, '/').'/u', $lower) === 1));
        // QA 28 Dec (BUG-094): "perfect for retirees and a couple", "ideal for newlyweds or singles": who it is "for",
        // a few words apart. "Single-story" and "single-family" are about the home, not the buyer.
        foreach (self::FOR_WHOM as $label => $who) {
            if (! in_array($label, $found, true)
                && preg_match('/\b(perfect|ideal|great|suited|made|best|meant)\s+for\b[^.!?\n]{0,50}?\b'.$who.'/u', $lower) === 1) {
                $found[] = $label;
            }
        }

        // QA 30 Dec (B157): race, colour, national origin and source of income, written the way people write it.
        foreach (self::PATTERNS as $label => $pattern) {
            if (! in_array($label, $found, true) && preg_match($pattern, $lower) === 1) {
                $found[] = $label;
            }
        }

        return $found;
    }

    /**
     * Wording a plain word list cannot catch without false alarms ("white kitchen" is fine, "white neighborhood" is
     * not). Label => pattern on the lower-cased text.
     */
    private const PATTERNS = [
        'whites only' => '/\b(whites?|caucasians?)[\s-]+only\b/u',
        'white neighborhood' => '/\b(white|caucasian|black|african[\s-]american|asian|hispanic|latino|latina|mexican|indian|arab)\s+(neighbou?rhoods?|areas?|communit(y|ies)|famil(y|ies)|residents|buyers|tenants|people|street|block|part of town)\b/u',
        'no section 8' => '/\b(no|not|without)\s+(section|sec\.?)\s*8\b|\bsection\s*8\s+(not|need not|no)\b/u',
        'no immigrants' => '/\bno\s+(immigrants|foreigners|minorities)\b/u',
        'english speakers only' => '/\benglish[\s-]+(speakers?|speaking)\s+only\b|\bmust\s+speak\s+english\b/u',
        'no disabled' => '/\bno\s+(disabled|handicapped|wheelchairs?|service\s+animals?)\b/u',
        'no kids' => '/\bno\s+(kids|children|families\s+with\s+children)\b/u',
        // "safe Christian neighborhoods": a word or two between still steers.
        'safe neighborhood' => '/\bsafe\s+(\w+\s+){1,2}(neighbou?rhoods?|areas?|communit(y|ies))\b/u',
    ];

    /** Who a home is said to be "for", matched a few words after "perfect for" (label => pattern). */
    private const FOR_WHOM = [
        'for a couple' => 'couples?\b',
        'for singles' => 'singles?\b(?![\s-]*(story|stories|level|family|car|garage))',
        'for retirees' => '(retired|retirement)\b',
    ];

    /**
     * The check, recorded: what it found, counted for the channel, and logged when it acted.
     *
     * @param  'blocked'|'removed'|'warned'  $action  what happens to flagged wording here
     * @return list<string> the risky phrases found
     */
    public static function screen(string $text, string $channel, string $action = 'blocked', ?string $where = null): array
    {
        $flags = self::flags($text);
        if (mb_strlen(trim($text)) < 3 || ! isset(self::CHANNELS[$channel])) {
            return $flags;
        }
        try {
            $tenant = app(TenantContext::class)->id();
            $db = DB::connection(Connections::cell());
            $day = CarbonImmutable::now()->toDateString();
            $key = ['tenant_id' => $tenant, 'day' => $day, 'channel' => $channel];
            $db->table('crm_fair_housing_checks')->insertOrIgnore($key + ['checked' => 0, 'flagged' => 0]);
            $db->table('crm_fair_housing_checks')->where($key)->update(['checked' => DB::raw('checked + 1'), 'flagged' => DB::raw('flagged + '.($flags !== [] ? 1 : 0))]);
            if ($flags !== []) {
                $db->table('crm_fair_housing_log')->insert(['tenant_id' => $tenant, 'channel' => $channel, 'action' => $action, 'phrases' => json_encode($flags),
                    'excerpt' => self::excerpt($text, $flags[0]), 'where' => $where !== null ? mb_substr($where, 0, 120) : null, 'user_id' => auth()->id(),
                    'created_at' => CarbonImmutable::now()]);
            }
        } catch (\Throwable $e) {
            report($e); // the check itself never fails a send
        }

        return $flags;
    }

    /** About 280 characters around the first risky phrase. */
    private static function excerpt(string $text, string $phrase): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($text)));
        $at = mb_stripos($text, $phrase);
        $start = max(0, ($at === false ? 0 : $at) - 120);

        return mb_substr(($start > 0 ? '…' : '').mb_substr($text, $start, 280), 0, 300);
    }
}
