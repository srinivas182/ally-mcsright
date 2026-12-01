<?php

declare(strict_types=1);

namespace Modules\Core\Support;

/**
 * OG1: page titles (the browser tab, search results and shared links) in Title Case, as most professional websites
 * write them: "Run Your Whole Brokerage in One Place". Short joining words stay small unless they start or end a part;
 * words already written with capitals or digits (CRM, AI, RightAlly, TX, 3%) are kept as written. Only the title tags
 * change, never the page's own headings.
 */
final class TitleCase
{
    /** Joining words kept in lower case in the middle of a title. */
    /** Units written in lower case in listing titles ("4 bd, 2 ba, 1,700 sq ft"). */
    private const UNITS = ['bd', 'bds', 'ba', 'bas', 'sq', 'ft', 'sqft', 'mi', 'km', 'ac', 'yr', 'yrs', 'mo'];

    private const SMALL = ['a', 'an', 'and', 'as', 'at', 'but', 'by', 'for', 'from', 'in', 'into', 'nor', 'of', 'on', 'or', 'per', 'the', 'to', 'vs', 'via', 'with'];

    public static function apply(string $title): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));
        if ($title === '') {
            return '';
        }
        // QA4: Spanish titles keep sentence case ("Cómo vender su casa en Austin"), as Spanish writes them.
        if (self::spanish($title)) {
            return $title;
        }
        // Each part after ":", "|", "–", "—", "?" or "!" starts again with a capital.
        $parts = preg_split('/(\s*[:|–—?!]\s*|\s+-\s+)/u', $title, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$title];
        $out = '';
        foreach ($parts as $i => $part) {
            $out .= $i % 2 === 1 ? $part : self::part($part);
        }

        return $out;
    }

    private static function part(string $part): string
    {
        $words = explode(' ', $part);
        $last = count($words) - 1;
        foreach ($words as $i => $word) {
            $pieces = explode('-', $word);
            foreach ($pieces as $j => $w) {
                $pieces[$j] = self::word($w, $j === 0 && ($i === 0 || $i === $last));
            }
            $words[$i] = implode('-', $pieces);
        }

        return implode(' ', $words);
    }

    private static function word(string $word, bool $edge): string
    {
        if ($word === '') {
            return $word;
        }
        // Already has capitals after the first letter, digits, an @ or a dot (CRM, RightAlly, 3%, name@x.com, x.com): kept.
        if (preg_match('/^.\p{L}*\p{Lu}|\d|[@.\/]/u', $word) === 1) {
            return $word;
        }
        $lower = mb_strtolower($word);
        $bare = (string) preg_replace('/[^\p{L}]/u', '', $lower);
        if (in_array($bare, self::UNITS, true) || (! $edge && in_array($bare, self::SMALL, true))) {
            return $lower;
        }

        // The first letter (after any opening quote or bracket) in capitals.
        return (string) preg_replace_callback('/\p{L}/u', fn (array $m): string => mb_strtoupper($m[0]), $word, 1);
    }

    /** QA4: a title in Spanish: its accents and question marks, or two or more of its common small words. */
    public static function spanish(string $title): bool
    {
        if (preg_match('/[áéíóúñ¿¡]/iu', $title) === 1) {
            return true;
        }
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower($title), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return count(array_intersect($words, ['de', 'la', 'el', 'los', 'las', 'del', 'para', 'su', 'sus', 'con', 'una', 'que', 'y', 'en', 'por', 'cómo', 'como', 'nuestro', 'nuestra'])) >= 2;
    }
}
