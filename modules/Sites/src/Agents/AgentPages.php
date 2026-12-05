<?php

declare(strict_types=1);

namespace Modules\Sites\Agents;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditLogger;
use Modules\Sites\AgentSites;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SitePage;
use Modules\Sites\Sections;
use Modules\Sites\SiteAccess;

/**
 * Ready-made pages an agent adds to their website with one tick (owner's request, Dec 2026): About me, My
 * neighborhoods, Homes I've sold, Reviews and Contact. Each fills itself in from the agent's profile, their MLS sales
 * and their reviews, in the brokerage's design, and joins the agent's menu. Taking one off hides it (kept, so ticking
 * it again brings back any changes made to it).
 */
final class AgentPages
{
    /** type => [path, menu title, what the agent sees, one line on what it shows, menu order] */
    public const TYPES = [
        'about' => ['/about', 'About', 'About me', 'Your story, license, languages and the areas you serve.', 10],
        'neighborhoods' => ['/neighborhoods', 'Neighborhoods', 'My neighborhoods', 'Your areas as photo tiles, each opening its homes for sale.', 20],
        'sold' => ['/sold', 'Sold', "Homes I've sold", 'Your closed sales from the MLS, as your MLS allows on websites.', 30],
        'reviews' => ['/reviews', 'Reviews', 'Reviews', 'Your Google and client reviews.', 40],
        'blog' => ['/blog', 'Blog', 'My blog', 'Your posts, written in My blog. Turns on by itself with your first live post.', 50],
        'contact' => ['/contact', 'Contact', 'Contact and booking', 'Your contact form, phone and email.', 90],
    ];

    /**
     * What the agent sees in Settings › My website: each page and whether it's on their website.
     *
     * @return list<array{type: string, label: string, hint: string, path: string, on: bool}>
     */
    public static function state(Site $site): array
    {
        $live = SitePage::query()->where('site_id', $site->id)->where('status', 'published')->where('in_menu', true)->pluck('path')->all();
        $out = [];
        foreach (self::TYPES as $type => [$path, , $label, $hint]) {
            $out[] = ['type' => $type, 'label' => $label, 'hint' => $hint, 'path' => $path, 'on' => in_array($path, $live, true)];
        }

        return $out;
    }

    public function set(Site $site, string $type, bool $on, User $by): SitePage
    {
        if ($site->kind !== 'agent' || ($site->user_id !== $by->id && ! SiteAccess::manager($by))) {
            throw ValidationException::withMessages(['site' => 'You can only change your own website.']);
        }
        if (! isset(self::TYPES[$type])) {
            throw ValidationException::withMessages(['type' => 'Choose a page from the list.']);
        }
        if (! AgentSites::rules()['enabled']) {
            throw ValidationException::withMessages(['site' => 'Your brokerage has turned off agent websites.']);
        }
        [$path, $title, , , $position] = self::TYPES[$type];
        $page = SitePage::query()->where('site_id', $site->id)->where('path', $path)->first();
        if ($page === null) {
            $first = (string) strtok((string) ($site->info['name'] ?? 'Agent'), ' ');
            $page = SitePage::query()->create(['site_id' => $site->id, 'path' => $path, 'title' => $title, 'position' => $position, 'status' => 'draft',
                'in_menu' => false, 'updated_by' => $by->id, 'sections' => Sections::clean(self::sections($type, $first))]);
        }
        $page->forceFill($on ? ['status' => 'published', 'in_menu' => true, 'published_at' => $page->published_at ?? CarbonImmutable::now()]
            : ['status' => 'draft', 'in_menu' => false])->save();
        app(AuditLogger::class)->record($on ? 'sites.agent_page_added' : 'sites.agent_page_hidden', $site, metadata: ['page' => $type]);

        return $page;
    }

    /**
     * The sections each page starts with. Empty bodies and places are filled in when the page is shown (the agent's
     * bio, their areas, their sales and reviews), so the page stays current as their profile changes.
     *
     * @return list<array{type: string, id: string, props: array<string, mixed>}>
     */
    public static function sections(string $type, string $first): array
    {
        $contact = ['type' => 'contact', 'id' => 'contact', 'props' => ['title' => 'Talk to '.$first, 'body' => 'Send a message and '.$first.' will get back to you shortly.']];

        return match ($type) {
            'about' => [
                ['type' => 'text', 'id' => 'about', 'props' => ['title' => 'About '.$first, 'body' => '']],
                ['type' => 'features', 'id' => 'help', 'props' => ['title' => 'How '.$first.' can help', 'items' => [
                    ['title' => 'Buying a home', 'body' => 'Homes that fit what you want, tours that fit your week, and an offer that stands out.'],
                    ['title' => 'Selling a home', 'body' => 'A price based on what is actually selling nearby, and marketing that brings serious buyers.'],
                    ['title' => 'Moving to the area', 'body' => 'Straight answers about neighborhoods, schools and commutes before you decide.'],
                ]]],
                $contact,
            ],
            'neighborhoods' => [['type' => 'neighbourhoods', 'id' => 'areas', 'props' => ['title' => 'Neighborhoods '.$first.' knows', 'places' => []]], $contact],
            'sold' => [['type' => 'listings', 'id' => 'sold', 'props' => ['title' => 'Homes '.$first.' has sold', 'sold' => true, 'limit' => 12]], $contact],
            'reviews' => [['type' => 'testimonials', 'id' => 'reviews', 'props' => ['title' => 'What '.$first."'s clients say", 'from_reviews' => true, 'items' => []]], $contact],
            default => [$contact],
        };
    }
}
