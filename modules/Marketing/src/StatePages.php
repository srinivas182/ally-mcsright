<?php

declare(strict_types=1);

namespace Modules\Marketing;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Support\Connections;
use Modules\Marketing\Content\Topics;

/**
 * Owner's request (19 Dec 2026): a page on rightally.app for each state HQ has opened (an HQ content desk that is not
 * off), at /tx, /fl…: what RightAlly does in that state (the contract assistant only where it works), and links to the
 * state's city and county pages and its newest articles. Nobody writes it: it appears when HQ opens the state's desk
 * and fills in as the desk publishes. A page HQ writes itself at the same address takes its place.
 */
final class StatePages
{
    /** @return list<string> state codes HQ has opened, e.g. ["FL", "TX"] */
    public static function open(): array
    {
        return Cache::remember('marketing:open-states', 300, fn (): array => array_values(array_unique(array_map('strval',
            DB::connection(Connections::control())->table('content_desks')->where('tenant_id', 0)->where('mode', '!=', 'off')->orderBy('state')->pluck('state')->all()))));
    }

    /** The state code for an address: "tx" (the page) or "texas" (sent on to /tx); null when it is not an open state. */
    public static function stateFor(string $slug): ?string
    {
        foreach (self::open() as $code) {
            if ($slug === strtolower($code) || $slug === Str::slug(Topics::STATES[$code] ?? '')) {
                return $code;
            }
        }

        return null;
    }

    /**
     * The page: [title, description, blocks].
     *
     * @return array{0: string, 1: string, 2: list<array<string, mixed>>}
     */
    public static function page(string $code): array
    {
        $name = Topics::STATES[$code] ?? $code;
        $contracts = in_array($code, Highlights::CONTRACT_STATES, true);
        $what = [
            ['title' => 'Find agents ready to move', 'text' => "Every agent in your {$name} market with their MLS sales, who is likely to move and why, where your MLS allows agent data.", 'href' => '/features/recruiting'],
            $contracts
                ? ['title' => 'Contracts from a conversation', 'text' => match ($code) {
                    'TX' => 'TREC forms are built in and kept on TREC\'s newest edition. Agents answer plain questions; Ally fills the contract and addenda; you approve.',
                    default => "Upload your association's {$name} contract forms once; agents answer plain questions, Ally fills them, and you approve before signing.",
                }, 'href' => '/features/contract-assistant']
                : ['title' => 'Forms and e-signatures', 'text' => "Your {$name} forms with boxes placed for you, signed online, with broker review before anything goes to a client.", 'href' => '/for-brokers'],
            ['title' => 'Ally on every page', 'text' => 'Type or speak: Ally finds the page, starts the task and drafts the message, for brokers and agents.', 'href' => '/features/ai-assistant'],
            ['title' => 'A website that writes local articles', 'text' => "Articles for buyers and sellers about your own {$name} cities, which you approve before they go live.", 'href' => '/features/ai-assistant'],
        ];
        $blocks = [
            ['type' => 'hero', 'heading' => "Run your {$name} brokerage in one place", 'text' => "Website and leads, CRM, deals and e-sign, commissions, accounting, recruiting and AI help for {$name} brokerages and agents, on one bill.",
                'cta_label' => 'Choose a package', 'cta_href' => '/pricing', 'second_label' => 'Talk to us', 'second_href' => '#talk'],
            ['type' => 'answer', 'question' => "What does RightAlly do for a {$name} brokerage?", 'answer' => "RightAlly puts a {$name} brokerage's website, CRM, deals and e-signatures, commissions and accounting in one system, with an AI assistant on every page."
                .($contracts ? " In {$name}, agents can write purchase contracts by answering plain questions, and the broker approves each one before the client signs." : '')
                .' RightAlly moves your people, agents and deals over for you.'],
            ['type' => 'features', 'heading' => "What you get in {$name}", 'items' => $what],
        ];
        $local = self::local($code);
        if ($local !== []) {
            $blocks[] = ['type' => 'features', 'heading' => "Around {$name}", 'items' => $local];
        }
        $articles = self::articles($code);
        if ($articles !== []) {
            $blocks[] = ['type' => 'features', 'heading' => "Reading for {$name} brokers and agents", 'items' => $articles];
        }
        $blocks[] = ['type' => 'pricing', 'heading' => 'Public prices', 'note' => '', 'audience' => 'brokerage'];
        $blocks[] = ['type' => 'cta', 'heading' => 'Ready when you are', 'text' => 'Sign up online in a few minutes. Your brokerage is created the moment your first payment goes through.', 'label' => 'Start now', 'href' => '/start'];

        return [mb_substr("RightAlly in {$name}: one system for your brokerage", 0, 60),
            mb_substr("Brokerage software for {$name}: website, CRM, deals, e-sign, commissions, recruiting and AI help in one place, set up for you.", 0, 160),
            Blocks::clean($blocks)];
    }

    /** @return list<array{title: string, text: string, href: string}> the state's live city and county pages */
    private static function local(string $code): array
    {
        $prefix = strtolower($code).'/';

        return array_values(DB::connection(Connections::control())->table('marketing_pages')->where('locale', 'en')->where('status', 'live')->where('slug', 'like', $prefix.'%')
            ->orderBy('title')->limit(24)->get(['slug', 'title', 'description'])
            ->map(fn (object $p): array => ['title' => mb_substr((string) $p->title, 0, 80), 'text' => mb_substr((string) $p->description, 0, 400), 'href' => '/'.$p->slug])->all());
    }

    /** @return list<array{title: string, text: string, href: string}> the state's newest live articles from HQ's desk */
    private static function articles(string $code): array
    {
        $slugs = DB::connection(Connections::control())->table('content_drafts')->where('tenant_id', 0)->where('state', $code)->where('status', 'published')
            ->where('kind', 'article')->orderByDesc('id')->limit(30)->pluck('slug')->all();
        if ($slugs === []) {
            return [];
        }

        return array_values(DB::connection(Connections::control())->table('marketing_posts')->where('locale', 'en')->whereIn('slug', $slugs)->where('status', 'live')
            ->where('published_at', '<=', now())->orderByDesc('published_at')->limit(9)->get(['slug', 'title', 'description'])
            ->map(fn (object $p): array => ['title' => mb_substr((string) $p->title, 0, 80), 'text' => mb_substr((string) $p->description, 0, 400), 'href' => '/blog/'.$p->slug])->all());
    }
}
