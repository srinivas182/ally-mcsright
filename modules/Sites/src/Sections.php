<?php

declare(strict_types=1);

namespace Modules\Sites;

use Modules\Sites\Content\BlogBlocks;
use Modules\Sites\Content\DemoPhotos;
use Modules\Sites\Content\StarterSite;

/**
 * The section types a page is built from (specs/websites/05). Each section is {type, id, props}; props are cleaned
 * here so a page can never carry markup or scripts — text is escaped when rendered and links must be site paths or
 * https.
 */
final class Sections
{
    public const TYPES = ['hero', 'listings', 'features', 'text', 'faq', 'cta', 'contact', 'testimonials', 'team', 'stats', 'gallery', 'video', 'neighbourhoods', 'banner', 'split', 'agent', 'recruit',
        'columns', 'rich'];

    /** What the page builder shows for each type. */
    public const LABELS = ['hero' => 'Hero with search', 'listings' => 'Homes for sale', 'features' => 'Features', 'text' => 'Text', 'faq' => 'Questions and answers',
        'cta' => 'Call to action', 'contact' => 'Contact form', 'testimonials' => 'Testimonials', 'team' => 'Team', 'stats' => 'Numbers', 'gallery' => 'Photo gallery',
        'video' => 'Video', 'neighbourhoods' => 'Neighborhoods', 'banner' => 'Photo banner', 'split' => 'Photo and text', 'agent' => 'Agent profile', 'recruit' => 'Join our team',
        'columns' => 'Columns', 'rich' => 'Article (blocks)'];

    /**
     * Style choices for any section (Dec 2026), always inside the brand kit: the backgrounds are the design's own
     * colours, so agents (who may not change colours) stay on brand. Empty = the design's standard.
     */
    public const STYLES = [
        'bg' => ['light' => 'Light', 'brand' => 'Brand colour', 'dark' => 'Dark'],
        'space' => ['small' => 'Less space', 'large' => 'More space'],
        'align' => ['center' => 'Centered'],
        'phone' => ['hide' => 'Hidden on phones'],
    ];

    /**
     * Ready-made layouts for a section (owner's request, Dec 2026: "like Wix or WordPress"): the same content shown
     * another way, chosen from pictures in the builder. An empty layout is the design's standard one, so pages made
     * before this look exactly as they did.
     */
    public const LAYOUTS = [
        'hero' => ['center' => 'Centered', 'short' => 'Shorter'],
        'features' => ['two' => 'Two across', 'list' => 'One per row', 'cards' => 'In cards'],
        'text' => ['center' => 'Centered', 'wide' => 'Full width'],
        'faq' => ['two' => 'Two columns'],
        'cta' => ['card' => 'In a card', 'center' => 'Centered'],
        'testimonials' => ['one' => 'One big quote at a time'],
        'team' => ['round' => 'Round photos', 'four' => 'Four across'],
        'stats' => ['boxes' => 'In boxes'],
        'gallery' => ['two' => 'Two across', 'four' => 'Four across'],
        'columns' => ['cards' => 'In cards', 'photos' => 'Photos on top'],
    ];

    /**
     * Cleans untrusted section data (from the builder, a stored version or AI): unknown types and malformed values
     * are dropped.
     *
     * @param  array<mixed>  $sections
     * @return list<array<string, mixed>>
     */
    public static function clean(array $sections): array
    {
        $out = [];
        foreach (array_slice(array_values($sections), 0, 40) as $i => $s) {
            if (! is_array($s)) {
                continue;
            }
            $type = (string) ($s['type'] ?? '');
            if (! in_array($type, self::TYPES, true)) {
                continue;
            }
            $p = is_array($s['props'] ?? null) ? $s['props'] : [];
            $t = static fn (string $k, int $max = 200): string => mb_substr(trim(strip_tags((string) (is_scalar($p[$k] ?? null) ? $p[$k] : ''))), 0, $max);
            $items = static fn (int $max): array => array_slice(array_values(array_filter((array) ($p['items'] ?? []), 'is_array')), 0, $max);
            $s2 = static fn (array $it, string $k, int $max): string => mb_substr(trim(strip_tags((string) (is_scalar($it[$k] ?? null) ? $it[$k] : ''))), 0, $max);
            $props = match ($type) {
                'hero' => ['headline' => $t('headline', 120), 'subhead' => $t('subhead', 240), 'image' => self::image($p['image'] ?? null), 'search' => (bool) ($p['search'] ?? true)],
                'listings' => ['title' => $t('title', 120), 'q' => $t('q', 80), 'max_price' => is_numeric($p['max_price'] ?? null) ? (int) $p['max_price'] : null,
                    'min_price' => is_numeric($p['min_price'] ?? null) ? (int) $p['min_price'] : null, 'sort' => in_array($p['sort'] ?? '', ['newest', 'price_desc', 'reduced'], true) ? (string) $p['sort'] : 'newest',
                    'limit' => max(3, min(12, (int) ($p['limit'] ?? 6))), 'mine' => (bool) ($p['mine'] ?? false), 'sold' => (bool) ($p['sold'] ?? false)],
                'features' => ['title' => $t('title', 120), 'items' => array_values(array_map(fn ($it): array => ['title' => mb_substr(trim(strip_tags((string) ($it['title'] ?? ''))), 0, 80),
                    'body' => mb_substr(trim(strip_tags((string) ($it['body'] ?? ''))), 0, 300)], array_slice(array_filter((array) ($p['items'] ?? []), 'is_array'), 0, 6)))],
                'text' => ['title' => $t('title', 120), 'body' => $t('body', 6000)],
                'faq' => ['title' => $t('title', 120), 'items' => array_values(array_map(fn ($it): array => ['q' => mb_substr(trim(strip_tags((string) ($it['q'] ?? ''))), 0, 200),
                    'a' => mb_substr(trim(strip_tags((string) ($it['a'] ?? ''))), 0, 1200)], array_slice(array_filter((array) ($p['items'] ?? []), 'is_array'), 0, 20)))],
                'cta' => ['title' => $t('title', 120), 'body' => $t('body', 300), 'button' => $t('button', 40), 'link' => self::link($p['link'] ?? '/contact')],
                'contact' => ['title' => $t('title', 120), 'body' => $t('body', 300)],
                'testimonials' => ['title' => $t('title', 120), 'from_reviews' => (bool) ($p['from_reviews'] ?? false), 'items' => array_map(fn (array $it): array => ['quote' => $s2($it, 'quote', 600), 'name' => $s2($it, 'name', 80),
                    'detail' => $s2($it, 'detail', 80), 'rating' => max(0, min(5, (int) ($it['rating'] ?? 5)))], $items(12))],
                'team' => ['title' => $t('title', 120), 'items' => array_map(fn (array $it): array => ['name' => $s2($it, 'name', 80), 'role' => $s2($it, 'role', 80),
                    'photo' => self::image($it['photo'] ?? null), 'phone' => $s2($it, 'phone', 30), 'email' => filter_var($s2($it, 'email', 150), FILTER_VALIDATE_EMAIL) !== false ? $s2($it, 'email', 150) : ''], $items(24))],
                'stats' => ['title' => $t('title', 120), 'items' => array_map(fn (array $it): array => ['value' => $s2($it, 'value', 20), 'label' => $s2($it, 'label', 60)], $items(6))],
                'gallery' => ['title' => $t('title', 120), 'images' => array_values(array_filter(array_map(fn ($v): ?string => self::image($v), array_slice((array) ($p['images'] ?? []), 0, 24))))],
                'video' => ['title' => $t('title', 120), 'url' => self::video($p['url'] ?? null), 'caption' => $t('caption', 200)],
                // TP2: a full-width photo with a line over it, and a photo beside a heading and text.
                'banner' => ['title' => $t('title', 120), 'body' => $t('body', 300), 'button' => $t('button', 40), 'link' => self::link($p['link'] ?? '/contact'),
                    'image' => self::image($p['image'] ?? null)],
                'split' => ['title' => $t('title', 120), 'body' => $t('body', 2000), 'button' => $t('button', 40), 'link' => self::link($p['link'] ?? '/contact'),
                    'image' => self::image($p['image'] ?? null), 'side' => ($p['side'] ?? 'left') === 'right' ? 'right' : 'left'],
                // AG7: the agent's profile at the top of their page: photo, name, call/text/email, areas, numbers.
                'agent' => ['home_value' => (bool) ($p['home_value'] ?? true), 'search' => (bool) ($p['search'] ?? true)],
                // AG8: the opening of the "Join us" page: a photo, why agents join, the button to join, and the plans
                // new agents can pick (live from Commissions › Plans).
                'recruit' => ['headline' => $t('headline', 120), 'body' => $t('body', 600), 'button' => $t('button', 40), 'link' => self::link($p['link'] ?? '/join'),
                    'image' => self::image($p['image'] ?? null), 'points' => array_map(fn (array $it): array => ['text' => $s2($it, 'text', 120)], array_slice(array_values(array_filter((array) ($p['points'] ?? []), 'is_array')), 0, 5)),
                    'plans' => (bool) ($p['plans'] ?? true)],
                // Dec 2026: two to four columns side by side (heading, text, photo, button), and an article built
                // from the blog's blocks (headings, text, photos, lists, tips, quotes, questions, video).
                'columns' => ['title' => $t('title', 120), 'items' => array_map(fn (array $it): array => ['title' => $s2($it, 'title', 120), 'body' => $s2($it, 'body', 800),
                    'image' => self::image($it['image'] ?? null), 'button' => $s2($it, 'button', 40), 'link' => self::link($it['link'] ?? '')], array_slice($items(4), 0, 4))],
                'rich' => ['blocks' => BlogBlocks::clean($p['blocks'] ?? [])],
                'neighbourhoods' => ['title' => $t('title', 120), 'places' => array_values(array_filter(array_map(fn ($v): ?string => is_string($v) && preg_match('/^[a-z0-9-]{2,80}$/', $v) === 1 ? $v : null,
                    array_slice((array) ($p['places'] ?? []), 0, 12))))],
            };
            $out[] = ['type' => $type, 'id' => preg_match('/^[a-z0-9-]{1,40}$/', (string) ($s['id'] ?? '')) === 1 ? (string) $s['id'] : $type.'-'.$i, 'props' => $props,
                'hidden' => (bool) ($s['hidden'] ?? false)]
                + (is_string($s['layout'] ?? null) && isset(self::LAYOUTS[$type][$s['layout']]) ? ['layout' => $s['layout']] : [])
                + (($style = self::style($s['style'] ?? null)) !== [] ? ['style' => $style] : []);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $info
     * @return array<string, list<array<string, mixed>>>
     */
    public static function starterPages(array $info, ?string $template = null): array
    {
        // TP2: the full starter website lives in StarterSite; this keeps the path => sections view.
        $out = [];
        foreach (StarterSite::pages($info, $template) as $page) {
            $out[$page['path']] = $page['sections'];
        }

        return $out;
    }

    /**
     * Blank props for a new section of a type (the builder's "Add section").
     *
     * @return array<string, mixed>
     */
    public static function blank(string $type): array
    {
        return self::clean([['type' => $type, 'id' => $type.'-'.substr(bin2hex(random_bytes(3)), 0, 6), 'props' => match ($type) {
            'hero' => ['headline' => 'A headline', 'subhead' => '', 'search' => true],
            'listings' => ['title' => 'New on the market', 'limit' => 6],
            'features' => ['title' => 'Why choose us', 'items' => [['title' => 'A reason', 'body' => 'Say why it matters.']]],
            'text' => ['title' => 'A heading', 'body' => 'Write here.'],
            'faq' => ['title' => 'Questions and answers', 'items' => [['q' => 'A question people ask', 'a' => 'A short, direct answer.']]],
            'cta' => ['title' => 'Ready to talk?', 'body' => '', 'button' => 'Contact us', 'link' => '/contact'],
            'contact' => ['title' => 'Contact us', 'body' => ''],
            'testimonials' => ['title' => 'What clients say', 'items' => [['quote' => 'Their words here.', 'name' => 'Client name', 'detail' => 'Bought in 2026', 'rating' => 5]]],
            'team' => ['title' => 'Our team', 'items' => [['name' => 'Name', 'role' => 'Agent']]],
            'stats' => ['title' => '', 'items' => [['value' => '25+', 'label' => 'Years in the area']]],
            'gallery' => ['title' => '', 'images' => []],
            'banner' => ['title' => 'A line that says what you do best', 'body' => '', 'button' => 'Talk to an agent', 'link' => '/contact', 'image' => DemoPhotos::pick('exterior_luxury')],
            'split' => ['title' => 'A heading', 'body' => 'A few sentences about this.', 'button' => '', 'link' => '/contact', 'image' => DemoPhotos::pick('living'), 'side' => 'left'],
            'video' => ['title' => '', 'url' => null, 'caption' => ''],
            'neighbourhoods' => ['title' => 'Neighborhoods we know', 'places' => []],
            'agent' => ['home_value' => true, 'search' => true],
            'columns' => ['title' => '', 'items' => [['title' => 'First', 'body' => 'A few words.'], ['title' => 'Second', 'body' => 'A few words.'], ['title' => 'Third', 'body' => 'A few words.']]],
            'rich' => ['blocks' => [['type' => 'heading', 'level' => 2, 'text' => 'A heading'], ['type' => 'text', 'text' => 'Write here.']]],
            'recruit' => ['headline' => 'Grow your business with us', 'body' => '', 'button' => 'Join us', 'link' => '/join', 'image' => DemoPhotos::pick('neighbourhood', 1),
                'points' => [['text' => 'Start the same day your license checks out']], 'plans' => true],
            default => [],
        }]])[0] ?? [];
    }

    /**
     * A section's style choices, cleaned: only known choices are kept.
     *
     * @return array<string, string>
     */
    public static function style(mixed $style): array
    {
        $out = [];
        foreach (is_array($style) ? $style : [] as $k => $v) {
            if (is_string($k) && is_string($v) && isset(self::STYLES[$k][$v])) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /**
     * The wrapper classes for a section's layout and style choices (empty: no wrapper, the page as before).
     *
     * @param  array<string, mixed>  $block
     */
    public static function classes(array $block): string
    {
        $c = [];
        if (is_string($block['layout'] ?? null) && $block['layout'] !== '') {
            $c[] = 'lay-'.$block['type'].'-'.$block['layout'];
        }
        // In the fixed order of STYLES: MySQL may store the choices' keys in another order.
        $style = self::style($block['style'] ?? null);
        foreach (array_keys(self::STYLES) as $k) {
            if (isset($style[$k])) {
                $c[] = 'sty-'.$k.'-'.$style[$k];
            }
        }

        return implode(' ', $c);
    }

    /** Keys that are not words people read on the page (links, photos, filters), so never edited on the page. */
    private const NOT_TEXT = ['link', 'url', 'image', 'photo', 'images', 'email', 'phone', 'sort', 'side', 'q', 'places', 'rating', 'min_price', 'max_price', 'limit',
        'type', 'id', 'level', 'src', 'alt', 'ordered'];

    /**
     * The short texts of each section that can be edited on the page in the builder (Dec 2026): [path, text] pairs,
     * e.g. ["headline", "Find your home"] or ["items.1.title", "Local experts"]. Long texts stay in the side panel.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return array<string, list<array{0: string, 1: string}>>
     */
    public static function editableTexts(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $b) {
            $id = (string) ($b['id'] ?? '');
            $pairs = [];
            foreach ((array) ($b['props'] ?? []) as $key => $value) {
                if (in_array($key, self::NOT_TEXT, true)) {
                    continue;
                }
                if (is_string($value) && $value !== '' && mb_strlen($value) <= 600 && ! str_contains($value, "\n")) {
                    $pairs[] = [(string) $key, $value];
                } elseif (is_array($value) && array_is_list($value)) {
                    foreach (array_slice($value, 0, 30) as $n => $item) {
                        foreach (is_array($item) ? $item : [] as $k => $v) {
                            if (is_string($v) && $v !== '' && mb_strlen($v) <= 600 && ! str_contains($v, "\n") && ! in_array($k, self::NOT_TEXT, true)) {
                                $pairs[] = [$key.'.'.$n.'.'.$k, $v];
                            }
                        }
                    }
                }
            }
            if ($id !== '' && $pairs !== []) {
                $out[$id] = $pairs;
            }
        }

        return $out;
    }

    /** An image: a media-library id (26 characters) or an https link. */
    private static function image(mixed $v): ?string
    {
        if (is_string($v) && (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $v) === 1 || DemoPhotos::isRef($v))) {
            return $v;
        }

        return self::url($v);
    }

    /** YouTube and Vimeo only, stored as the video id link (played with privacy-enhanced embeds). */
    private static function video(mixed $v): ?string
    {
        if (! is_string($v)) {
            return null;
        }
        if (preg_match('#^https://(?:www\.)?(?:youtube\.com/watch\?v=|youtu\.be/|youtube\.com/shorts/)([A-Za-z0-9_-]{11})#', $v, $m) === 1) {
            return 'https://www.youtube.com/watch?v='.$m[1];
        }
        if (preg_match('#^https://(?:www\.)?vimeo\.com/(\d{5,12})#', $v, $m) === 1) {
            return 'https://vimeo.com/'.$m[1];
        }

        return null;
    }

    private static function url(mixed $v): ?string
    {
        return is_string($v) && preg_match('#^https://[^\s"<>]{1,490}$#', $v) === 1 ? $v : null;
    }

    private static function link(mixed $v): string
    {
        $v = is_string($v) ? trim($v) : '';

        return preg_match('#^/[A-Za-z0-9/_\-?=&%.]{0,190}$#', $v) === 1 || preg_match('#^https://[^\s"<>]{1,190}$#', $v) === 1 ? $v : '/contact';
    }
}
