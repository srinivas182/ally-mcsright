<?php

declare(strict_types=1);

namespace Modules\Crm\Leads;

/**
 * Dec 2026: which page of the website a lead came from, in plain words ("Jane Doe's page", "a home on Jane Doe's
 * page", "the home value page"), for the lead's timeline and the AI reply, so the agent (and the draft) can say so.
 */
final class PageOrigin
{
    public static function label(?string $landing): ?string
    {
        if ($landing === null || trim($landing) === '') {
            return null;
        }
        $path = '/'.trim((string) (parse_url($landing, PHP_URL_PATH) ?: ''), '/');
        $name = fn (string $slug): string => ucwords(str_replace('-', ' ', $slug));

        return match (true) {
            preg_match('#^/agents/([a-z0-9-]+)/homes/#', $path, $m) === 1 => 'a home on '.$name($m[1]).'\'s page',
            preg_match('#^/agents/([a-z0-9-]+)/home-value#', $path, $m) === 1 => 'the home value page on '.$name($m[1]).'\'s page',
            preg_match('#^/agents/([a-z0-9-]+)/refer-a-friend#', $path, $m) === 1 => $name($m[1]).'\'s refer-a-friend page',
            preg_match('#^/agents/([a-z0-9-]+)/card$#', $path, $m) === 1 => $name($m[1]).'\'s business card',
            preg_match('#^/agents/([a-z0-9-]+)#', $path, $m) === 1 => $name($m[1]).'\'s page',
            str_starts_with($path, '/homes/') => 'a home for sale on the website',
            $path === '/homes' => 'the home search',
            str_starts_with($path, '/home-value') => 'the home value page',
            str_starts_with($path, '/go/') => 'a funnel page', // Story 13: not "the go home value bellaire page"
            str_starts_with($path, '/blog') => 'the blog',
            str_starts_with($path, '/market') => 'a market report',
            str_starts_with($path, '/l/') => 'the online enquiry form', // QA 28 Dec: never the form's private link code
            $path === '/' => 'the home page',
            preg_match('#/[A-Za-z0-9_-]{20,}#', $path) === 1 => 'a page on the website', // a link code is not a page name
            default => 'the '.trim(str_replace(['/', '-'], [' ', ' '], $path)).' page',
        };
    }
}
