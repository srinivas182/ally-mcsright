<?php

declare(strict_types=1);

namespace Modules\Sites\Content;

use Illuminate\Support\Str;

/**
 * The blog's block editor (owner's request, Dec 2026). People build a post from blocks (heading, text, photo, list,
 * tip, quote, questions, video, divider) instead of typing Markdown. The blocks are kept for editing, and the same
 * post is saved as Markdown in `body`, which is what the website shows, search engines read and every other part of
 * RightAlly (the AI writer, market updates, the API) already uses. Posts written before the block editor open as
 * blocks read from their Markdown, so nothing needs converting.
 */
final class BlogBlocks
{
    public const TYPES = ['heading', 'text', 'image', 'list', 'tip', 'quote', 'faq', 'video', 'divider'];

    private const MAX_BLOCKS = 200;

    /**
     * Untrusted blocks from the editor, cleaned: unknown types and malformed values dropped, text trimmed and capped.
     *
     * @return list<array<string, mixed>>
     */
    public static function clean(mixed $blocks): array
    {
        $out = [];
        foreach (array_slice(is_array($blocks) ? array_values($blocks) : [], 0, self::MAX_BLOCKS) as $b) {
            if (! is_array($b) || ! in_array($b['type'] ?? null, self::TYPES, true)) {
                continue;
            }
            $t = static fn (mixed $v, int $max): string => mb_substr(trim(str_replace("\r", '', strip_tags(is_scalar($v) ? (string) $v : ''))), 0, $max);
            $id = is_string($b['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $b['id']) === 1 ? $b['id'] : Str::random(10);
            $block = match ($b['type']) {
                'heading' => ['text' => self::oneLine($t($b['text'] ?? '', 200)), 'level' => (int) ($b['level'] ?? 2) === 3 ? 3 : 2],
                'text', 'tip', 'quote' => ['text' => $t($b['text'] ?? '', 10_000)],
                'image' => ['src' => self::src($b['src'] ?? null), 'alt' => self::oneLine($t($b['alt'] ?? '', 250)), 'caption' => self::oneLine($t($b['caption'] ?? '', 250))],
                'list' => ['ordered' => (bool) ($b['ordered'] ?? false), 'items' => array_values(array_filter(array_map(fn ($i): string => self::oneLine($t($i, 1000)),
                    array_slice((array) ($b['items'] ?? []), 0, 50)), fn (string $i): bool => $i !== ''))],
                'faq' => ['title' => self::oneLine($t($b['title'] ?? '', 120)) ?: 'Questions', 'items' => array_values(array_filter(array_map(
                    fn ($i): array => is_array($i) ? ['q' => self::oneLine($t($i['q'] ?? '', 300)), 'a' => $t($i['a'] ?? '', 2000)] : ['q' => '', 'a' => ''],
                    array_slice((array) ($b['items'] ?? []), 0, 30)), fn (array $i): bool => $i['q'] !== '' || $i['a'] !== ''))],
                'video' => ['url' => self::youtube(is_string($b['url'] ?? null) ? $b['url'] : '') ?? '', 'title' => self::oneLine($t($b['title'] ?? '', 160))],
                default => [],
            };
            $out[] = ['id' => $id, 'type' => (string) $b['type']] + $block;
        }

        return $out;
    }

    /**
     * The post's Markdown, built from its blocks. Empty blocks are left out.
     *
     * @param  list<array<string, mixed>>  $blocks  cleaned blocks
     */
    public static function toMarkdown(array $blocks, ?MediaLibrary $media = null): string
    {
        $media ??= app(MediaLibrary::class);
        $parts = [];
        foreach ($blocks as $b) {
            $md = match ($b['type']) {
                'heading' => $b['text'] !== '' ? str_repeat('#', (int) $b['level']).' '.$b['text'] : '',
                'text' => self::paragraphs((string) $b['text']),
                'tip' => $b['text'] !== '' ? self::quoted('**Tip:** '.$b['text']) : '',
                'quote' => $b['text'] !== '' ? self::quoted((string) $b['text']) : '',
                'image' => self::image($b, $media),
                'list' => self::listMarkdown((array) $b['items'], (bool) $b['ordered']),
                'faq' => $b['items'] !== [] ? '## '.$b['title']."\n\n".implode("\n\n", array_map(fn (array $i): string => '**'.self::escape($i['q']).'** '.self::oneLine($i['a']), $b['items'])) : '',
                'video' => $b['url'] !== '' ? '['.self::escape($b['title'] !== '' ? $b['title'] : 'Watch the video').']('.$b['url'].')' : '',
                'divider' => '---',
                default => '',
            };
            if (trim($md) !== '') {
                $parts[] = $md;
            }
        }

        return implode("\n\n", $parts)."\n";
    }

    /**
     * Blocks read from a post's Markdown (posts from before the block editor, the AI writer, market updates).
     *
     * @return list<array<string, mixed>>
     */
    public static function fromMarkdown(string $markdown): array
    {
        $chunks = preg_split("/\n\s*\n/", str_replace("\r", '', trim($markdown))) ?: [];
        /** @var list<array<string, mixed>> $blocks */
        $blocks = [];
        /** @var array<int, list<array{q: string, a: string}>> $qa questions for each questions block, by its place */
        $qa = [];
        $faq = null; // place of the questions block being filled
        foreach ($chunks as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') {
                continue;
            }
            // A "Questions" heading starts a questions block: each "**Question?** Answer" paragraph after it.
            if (preg_match('/^##\s+(questions|frequently asked questions|faqs?|preguntas(?: frecuentes)?)\s*$/i', $chunk) === 1) {
                $blocks[] = ['type' => 'faq', 'title' => trim(substr($chunk, 2)), 'items' => []];
                $faq = count($blocks) - 1;
                $qa[$faq] = [];

                continue;
            }
            if ($faq !== null && preg_match('/^\*\*(.+?)\*\*\s*(.*)$/s', $chunk, $m) === 1) {
                $qa[$faq][] = ['q' => trim($m[1]), 'a' => trim($m[2])];

                continue;
            }
            // The older "### Question" then answer paragraph style (from "Add FAQ").
            if ($faq !== null && preg_match('/^###\s+(.+)$/', $chunk, $m) === 1 && ! str_contains($chunk, "\n")) {
                $qa[$faq][] = ['q' => trim($m[1]), 'a' => ''];

                continue;
            }
            $open = $faq !== null ? count($qa[$faq]) - 1 : -1;
            if ($faq !== null && $open >= 0 && $qa[$faq][$open]['a'] === '' && ! str_starts_with($chunk, '#')) {
                $qa[$faq][$open]['a'] = $chunk;

                continue;
            }
            $faq = null;
            if (preg_match('/^(#{1,6})\s+(.+)$/', $chunk, $m) === 1 && ! str_contains($chunk, "\n")) {
                $blocks[] = ['type' => 'heading', 'level' => strlen($m[1]) >= 3 ? 3 : 2, 'text' => trim($m[2])];
            } elseif (preg_match('/^(-{3,}|\*{3,}|_{3,})$/', $chunk) === 1) {
                $blocks[] = ['type' => 'divider'];
            } elseif (preg_match('/^!\[([^\]]*)\]\((\S+?)(?:\s+"([^"]*)")?\)$/', $chunk, $m) === 1) {
                $blocks[] = ['type' => 'image', 'src' => $m[2], 'alt' => $m[1], 'caption' => $m[3] ?? ''];
            } elseif (preg_match('/^\[([^\]]*)\]\((\S+)\)$/', $chunk, $m) === 1 && self::youtube($m[2]) !== null) {
                $blocks[] = ['type' => 'video', 'url' => $m[2], 'title' => $m[1]];
            } elseif (preg_match('/^(?:[-*+]\s+.+(?:\n|$))+$/', $chunk) === 1) {
                $blocks[] = ['type' => 'list', 'ordered' => false, 'items' => array_map(fn (string $l): string => trim((string) preg_replace('/^[-*+]\s+/', '', $l)), explode("\n", $chunk))];
            } elseif (preg_match('/^(?:\d+[.)]\s+.+(?:\n|$))+$/', $chunk) === 1) {
                $blocks[] = ['type' => 'list', 'ordered' => true, 'items' => array_map(fn (string $l): string => trim((string) preg_replace('/^\d+[.)]\s+/', '', $l)), explode("\n", $chunk))];
            } elseif (str_starts_with($chunk, '>')) {
                $text = trim((string) preg_replace('/^>\s?/m', '', $chunk));
                $blocks[] = preg_match('/^\*\*Tip:\*\*\s*(.*)$/s', $text, $m) === 1 ? ['type' => 'tip', 'text' => trim($m[1])] : ['type' => 'quote', 'text' => $text];
            } else {
                // Consecutive text paragraphs stay one text block (people write several paragraphs in one box).
                $last = count($blocks) - 1;
                if ($last >= 0 && ($blocks[$last]['type'] ?? null) === 'text') {
                    $blocks[$last]['text'] = ((string) ($blocks[$last]['text'] ?? ''))."\n\n".$chunk;
                } else {
                    $blocks[] = ['type' => 'text', 'text' => $chunk];
                }
            }
        }
        foreach ($qa as $at => $items) {
            $blocks[$at]['items'] = $items;
        }

        return self::clean($blocks);
    }

    /** @param array<mixed> $items */
    private static function listMarkdown(array $items, bool $ordered): string
    {
        $lines = [];
        foreach (array_values($items) as $n => $item) {
            $lines[] = ($ordered ? ($n + 1).'. ' : '- ').(is_scalar($item) ? (string) $item : '');
        }

        return implode("\n", $lines);
    }

    /** A YouTube address, normalised, or null when it isn't one. */
    public static function youtube(string $url): ?string
    {
        $url = trim($url);

        return preg_match('#^https://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?v=|shorts/|embed/)|youtu\.be/)([A-Za-z0-9_-]{6,20})#', $url, $m) === 1
            ? 'https://www.youtube.com/watch?v='.$m[1] : null;
    }

    /** @param array<string, mixed> $b */
    private static function image(array $b, MediaLibrary $media): string
    {
        $src = (string) ($b['src'] ?? '');
        $url = preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $src) === 1 ? $media->url($src, 'hero') : ($src !== '' ? $src : null);
        if ($url === null) {
            return '';
        }
        $alt = (string) ($b['alt'] ?? '');
        $caption = (string) ($b['caption'] ?? '');

        return '!['.self::escape($alt).']('.$url.($caption !== '' ? ' "'.str_replace('"', "'", $caption).'"' : '').')';
    }

    /** A photo: one of the website's own (its id) or an https address. */
    private static function src(mixed $v): string
    {
        $v = is_string($v) ? trim($v) : '';
        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $v) === 1) {
            return $v;
        }

        return preg_match('#^https://[^\s"<>()]{1,500}$#', $v) === 1 ? $v : '';
    }

    /** Text paragraphs as typed; a line that would start a heading, list or quote by accident is escaped. */
    private static function paragraphs(string $text): string
    {
        return (string) preg_replace('/^(\s*)(#{1,6}\s|>|[-*+]\s|\d+[.)]\s|-{3,}$)/m', '$1\\\\$2', trim($text));
    }

    private static function quoted(string $text): string
    {
        return implode("\n", array_map(fn (string $l): string => '> '.$l, explode("\n", trim($text))));
    }

    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    private static function escape(string $text): string
    {
        return str_replace(['[', ']', '*'], ['\[', '\]', '\*'], $text);
    }
}
