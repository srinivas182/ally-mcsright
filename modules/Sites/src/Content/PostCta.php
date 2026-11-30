<?php

declare(strict_types=1);

namespace Modules\Sites\Content;

use Modules\Sites\Models\Site;
use Modules\Sites\Models\SitePost;

/**
 * CT1: what a blog post asks the reader to do, matched to what the post is about.
 *
 * - a buying post offers matching homes and an agent's help, with "Buy" already chosen on the form;
 * - a selling post offers today's home value and an agent's help, with "Sell" already chosen;
 * - anything else asks the reader to talk to a local agent.
 *
 * Every offer ends at the website's own contact form, so each answer becomes a lead in the CRM, named after the post.
 * A short offer also sits part-way down long posts, where most readers stop scrolling.
 */
final class PostCta
{
    private const SELL = '/\b(sell|selling|seller|sellers|list your|listing your|before you list|home value|home is worth|what.{0,20}worth|staging)\b/i';

    private const BUY = '/\b(buy|buying|buyer|buyers|first home|first-time|mortgage|pre-?approv\w*|down payment|closing costs|homestead|relocat\w*|moving to)\b/i';

    /** buy, sell or general: the category decides first, then the title, then the opening of the post. */
    public static function intent(SitePost $post): string
    {
        $category = mb_strtolower((string) $post->category);
        if (str_contains($category, 'sell')) {
            return 'sell';
        }
        if (str_contains($category, 'buy')) {
            return 'buy';
        }
        foreach ([(string) $post->title, mb_substr((string) $post->body, 0, 800)] as $text) {
            $sell = preg_match(self::SELL, $text) === 1;
            $buy = preg_match(self::BUY, $text) === 1;
            if ($sell !== $buy) {
                return $sell ? 'sell' : 'buy';
            }
        }

        return 'general';
    }

    /**
     * The offers for one post.
     *
     * @return array{intent: string, heading: string, text: string, button: string, link: array{label: string, href: string}|null,
     *     mid: array{title: string, text: string, label: string, href: string}}
     */
    public static function for(Site $site, SitePost $post): array
    {
        $name = $site->displayName();
        $info = (array) $site->info;
        $area = trim((string) ($info['area'] ?? '')) ?: trim((string) ($info['city'] ?? ''));

        return match (self::intent($post)) {
            'buy' => ['intent' => 'buy', 'heading' => 'Ready to start looking?',
                'text' => 'Tell us what you want. A local agent from '.$name.' will send you homes that match and answer your questions. No pressure.',
                'button' => 'Send me homes', 'link' => ['label' => 'Browse homes for sale', 'href' => '/homes'],
                'mid' => ['title' => $area !== '' ? 'Looking for a home in '.$area.'?' : 'Looking for a home?', 'text' => 'See the homes for sale today, updated every day.',
                    'label' => 'See homes for sale', 'href' => '/homes']],
            'sell' => ['intent' => 'sell', 'heading' => 'Thinking of selling?',
                'text' => 'Find out what your home could sell for, then talk it through with a local agent from '.$name.'. No pressure.',
                'button' => 'Ask an agent', 'link' => ['label' => 'What\'s my home worth?', 'href' => '/home-value'],
                'mid' => ['title' => 'What is your home worth today?', 'text' => 'Get an estimate in about a minute, then ask an agent to check it.',
                    'label' => 'Get my home value', 'href' => '/home-value']],
            default => ['intent' => '', 'heading' => 'Questions about buying or selling?',
                'text' => 'Ask a local agent from '.$name.'. No pressure, just answers.', 'button' => 'Send', 'link' => null,
                'mid' => ['title' => 'Have a question about your move?', 'text' => 'A local agent from '.$name.' can answer it.',
                    'label' => 'Ask an agent', 'href' => '#contact']],
        };
    }

    /**
     * Puts the short offer before the post's third main heading (or before its questions), so it is never the first
     * thing a reader sees and never sits after the end. Short posts get none.
     *
     * @param  array{title: string, text: string, label: string, href: string}  $mid
     */
    public static function insertMid(string $html, array $mid): string
    {
        if (preg_match_all('#<h2 #', $html, $m, PREG_OFFSET_CAPTURE) < 3) {
            return $html;
        }
        $at = (int) $m[0][2][1];
        $box = '<aside class="post-cta" aria-label="'.e($mid['title']).'"><div><p class="post-cta-title">'.e($mid['title']).'</p><p>'.e($mid['text']).'</p></div>'
            .'<a class="btn btn-primary" href="'.e($mid['href']).'">'.e($mid['label']).'</a></aside>';

        return substr($html, 0, $at).$box.substr($html, $at);
    }
}
