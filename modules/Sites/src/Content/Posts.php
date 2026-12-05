<?php

declare(strict_types=1);

namespace Modules\Sites\Content;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditLogger;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SitePost;
use Modules\Sites\SiteAccess;

/**
 * The website blog (specs/websites/08). Posts are Markdown; raw HTML is stripped and unsafe links dropped when they
 * are turned into HTML, and headings get ids for the table of contents.
 */
final class Posts
{
    /**
     * @param  array<string, mixed>  $in
     */
    public function save(Site $site, ?SitePost $post, array $in, User $by): SitePost
    {
        // Owners and staff write the brokerage's posts; an agent writes posts on their own website (Dec 2026, AgentPosts).
        if (! SiteAccess::manager($by) && ! ($site->kind === 'agent' && $site->user_id === $by->id)) {
            throw ValidationException::withMessages(['post' => 'Only owners and staff can write blog posts.']);
        }
        $title = mb_substr(trim(strip_tags((string) ($in['title'] ?? ''))), 0, 160);
        if ($title === '') {
            throw ValidationException::withMessages(['title' => 'Give the post a title.']);
        }
        $slug = Str::slug((string) ($in['slug'] ?? '') ?: $title);
        $slug = mb_substr($slug !== '' ? $slug : 'post', 0, 120);
        if (SitePost::query()->where('site_id', $site->id)->where('slug', $slug)->when($post !== null, fn ($q) => $q->whereKeyNot($post?->id))->exists()) {
            throw ValidationException::withMessages(['slug' => 'Another post already uses that address.']);
        }
        // Block editor (Dec 2026): blocks, when sent, are the post; its Markdown is built from them. Without blocks (the
        // AI writer, market updates, the API) the Markdown is the post, and the editor reads blocks from it when opened.
        $blocks = is_array($in['blocks'] ?? null) ? BlogBlocks::clean($in['blocks']) : null;
        $status = ($in['status'] ?? 'draft') === 'published' ? 'published' : 'draft';
        $when = null;
        if (is_string($in['published_at'] ?? null) && $in['published_at'] !== '') {
            try {
                $when = CarbonImmutable::parse($in['published_at']);
            } catch (\Throwable) {
                throw ValidationException::withMessages(['published_at' => 'Choose a valid date and time.']);
            }
        }
        $values = [
            'site_id' => $site->id, 'slug' => $slug, 'title' => $title,
            'excerpt' => mb_substr(trim(strip_tags((string) ($in['excerpt'] ?? ''))), 0, 300) ?: null,
            'body' => mb_substr($blocks !== null ? BlogBlocks::toMarkdown($blocks) : (string) ($in['body'] ?? ''), 0, 100_000),
            'blocks' => $blocks,
            'category' => mb_substr(trim(strip_tags((string) ($in['category'] ?? ''))), 0, 60) ?: null,
            'cover_media' => is_string($in['cover_media'] ?? null) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $in['cover_media']) === 1 ? $in['cover_media'] : null,
            'status' => $status,
            'published_at' => $status === 'published' ? ($when ?? $post->published_at ?? CarbonImmutable::now()) : $when,
            'seo_title' => mb_substr(trim(strip_tags((string) ($in['seo_title'] ?? ''))), 0, 70) ?: null,
            'meta_description' => mb_substr(trim(strip_tags((string) ($in['meta_description'] ?? ''))), 0, 300) ?: null,
            'noindex' => (bool) ($in['noindex'] ?? false),
        ];
        $post ??= new SitePost(['author_user_id' => $by->id]);
        $post->forceFill(['author_user_id' => $post->author_user_id ?? $by->id] + $values)->save();
        app(AuditLogger::class)->record('sites.post_saved', $post, metadata: ['status' => $status]);

        return $post;
    }

    /**
     * Safe HTML for a post, its table of contents and reading time.
     *
     * @return array{html: string, toc: list<array{id: string, text: string, level: int}>, words: int, minutes: int, faq: list<array{q: string, a: string}>}
     */
    public static function render(string $markdown): array
    {
        $html = Str::markdown($markdown, ['html_input' => 'strip', 'allow_unsafe_links' => false, 'max_nesting_level' => 20]);
        $toc = [];
        $used = [];
        $html = (string) preg_replace_callback('#<h([23])>(.*?)</h\1>#s', function (array $m) use (&$toc, &$used): string {
            $text = trim(html_entity_decode(strip_tags($m[2])));
            $id = Str::slug($text) ?: 'section';
            $base = $id;
            for ($n = 2; isset($used[$id]); $n++) {
                $id = $base.'-'.$n;
            }
            $used[$id] = true;
            $toc[] = ['id' => $id, 'text' => $text, 'level' => (int) $m[1]];

            return '<h'.$m[1].' id="'.$id.'">'.$m[2].'</h'.$m[1].'>';
        }, $html);
        // Block editor (Dec 2026): a YouTube link on its own line becomes the video; a photo with a caption becomes a
        // figure; a "Tip:" quote becomes a tip box.
        $html = (string) preg_replace_callback('#<p><a href="(https://www\.youtube\.com/watch\?v=([A-Za-z0-9_-]{6,20}))">([^<]*)</a></p>#', fn (array $m): string => '<figure class="post-video"><iframe src="https://www.youtube-nocookie.com/embed/'.$m[2].'?rel=0" title="'.e(html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5)).'" loading="lazy" allow="accelerometer; encrypted-media; picture-in-picture" allowfullscreen></iframe></figure>', $html);
        $html = (string) preg_replace('#<p><img src="([^"]+)" alt="([^"]*)" title="([^"]*)" ?/?></p>#', '<figure class="post-figure"><img src="$1" alt="$2" /><figcaption>$3</figcaption></figure>', $html);
        $html = str_replace("<blockquote>\n<p><strong>Tip:</strong>", "<blockquote class=\"post-tip\">\n<p><strong>Tip:</strong>", $html);
        // Links leaving the site open safely; images load lazily.
        $html = (string) preg_replace('#<a href="(https?://[^"]+)"#', '<a href="$1" rel="noopener" target="_blank"', $html);
        $html = str_replace('<img ', '<img loading="lazy" decoding="async" ', $html);
        $words = str_word_count(strip_tags($html));
        [$html, $faq] = self::questions($html);

        return ['html' => $html, 'toc' => $toc, 'words' => $words, 'minutes' => max(1, (int) round($words / 230)), 'faq' => $faq];
    }

    /**
     * CT1: a "Questions" section (each answer a paragraph that starts with the question in bold, as the AI blog writer
     * writes it) becomes an accordion that stays readable without scripts, and its questions are returned for FAQPage
     * structured data, so AI answer engines can quote them.
     *
     * @return array{0: string, 1: list<array{q: string, a: string}>}
     */
    public static function questions(string $html): array
    {
        $faq = [];
        $html = (string) preg_replace_callback('#(<h2 id="[^"]*">\s*(?:questions|frequently asked questions|faqs?|preguntas(?: frecuentes)?)\s*</h2>)(.*?)(?=<h2 |<hr|$)#is',
            function (array $m) use (&$faq): string {
                $body = (string) preg_replace_callback('#<p><strong>(.+?)</strong>\s*(.+?)</p>#s', function (array $q) use (&$faq): string {
                    $question = trim(html_entity_decode(strip_tags($q[1]), ENT_QUOTES | ENT_HTML5));
                    $answer = trim(html_entity_decode(strip_tags($q[2]), ENT_QUOTES | ENT_HTML5));
                    if ($question === '' || $answer === '') {
                        return $q[0];
                    }
                    $faq[] = ['q' => mb_substr($question, 0, 300), 'a' => mb_substr($answer, 0, 2000)];

                    return '<details class="faq-item" open><summary>'.$q[1].'</summary><p>'.$q[2].'</p></details>';
                }, $m[2]);

                return $m[1].'<div class="faq-list">'.$body.'</div>';
            }, $html, 1);

        return [$html, $faq];
    }
}
