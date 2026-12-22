<?php

declare(strict_types=1);

namespace Modules\Sites\Rendering;

use Carbon\CarbonImmutable;
use Modules\Crm\Consent;
use Modules\Listings\Idx\FooterDisclosures;
use Modules\Sites\Agents\FirmAgents;
use Modules\Sites\AgentSites;
use Modules\Sites\Ailly\AillySettings;
use Modules\Sites\Content\DemoView;
use Modules\Sites\Content\LicenceView;
use Modules\Sites\Content\Menus;
use Modules\Sites\Http\Controllers\AgentSiteController;
use Modules\Sites\Maps;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SitePage;
use Modules\Sites\Models\SitePost;
use Modules\Sites\PoweredBy;
use Modules\Sites\Support\Designs;
use Modules\Sites\Support\StateNotices;

/** What every website page shares: the menu (with "Homes for sale" after Home), the credit, the map token. */
final class Chrome
{
    /**
     * @param  array<int, mixed>  $disclaimers  MLS disclaimers of the listings on the page (empty and repeated ones dropped)
     * @return array{agent: array{name: string, phone: string, email: string, photo: string|null, licence: array{state: string|null, number: string}|null, home: string, ulid: string}|null, template: string, brand: array<string, mixed>, menu: list<array{path: string, title: string}>, footer: list<array{path: string, title: string}>, powered: array{text: string, url: string}|null, year: int, mapbox: string|null, ailly: array{name: string, photo: string|null, nudge: bool}|null, disclaimers: list<string>, mls: array{boards: list<array{name: string, logo: string|null, disclaimer: string}>, sample: bool}, signup_after: int, consent: string, landing: bool, notices: list<array{label: string, url: string}>}
     */
    public static function for(Site $site, int $tenantId, array $disclaimers = []): array
    {
        $menu = [];
        $context = app(SiteContext::class);
        $agentSite = $context->agent();
        $custom = $site->menus['main'] ?? null;
        if ($agentSite !== null) {
            foreach (SitePage::query()->where('site_id', $agentSite->id)->where('status', 'published')->where(fn ($q) => $q->where('in_menu', true)->orWhere('path', '/'))
                ->orderBy('position')->get(['path', 'title']) as $p) {
                $menu[] = ['path' => $context->url($p->path), 'title' => $p->path === '/' ? 'Home' : $p->title];
            }
            // Owner's request (Dec 2026): Home, then home search and home value (inside the agent's website), then the
            // pages the agent added (About, Neighborhoods, Sold, Reviews…), with Contact last.
            array_splice($menu, 1, 0, [['path' => '/homes', 'title' => 'Homes for sale'], ['path' => '/home-value', 'title' => 'Home value']]);
        } elseif (is_array($custom) && $custom !== []) {
            foreach ($custom as $m) {
                $menu[] = ['path' => (string) $m['url'], 'title' => (string) $m['label']];
            }
            // QA (Usha B003): pages ticked "In menu" (or added later, like the standard pages) that the saved menu
            // doesn't list yet follow it, so the live menu matches the builder's page list and preview.
            if (! Designs::isLanding($site->template)) {
                foreach (SitePage::query()->where('site_id', $site->id)->where('status', 'published')->where('in_menu', true)->orderBy('position')->get(['path', 'title']) as $p) {
                    if (! in_array($p->path, array_column($menu, 'path'), true) && count($menu) < Menus::MAX + 4) {
                        $menu[] = ['path' => (string) $p->path, 'title' => (string) $p->title];
                    }
                }
            }
        } elseif (Designs::isLanding($site->template)) {
            // LP1: a landing page website has no home search: its own pages, then the blog when it has posts.
            $demo = app(DemoView::class);
            $licence = app(LicenceView::class);
            $own = $demo->landing() ? collect($demo->landingPages())->where('in_menu', true)->map(fn (array $p): object => (object) $p)
                : ($licence->landing() ? collect($licence->landingPages($site))->where('in_menu', true)->map(fn (array $p): object => (object) $p) : SitePage::query()->where('site_id', $site->id)->where('status', 'published')->where('in_menu', true)->orderBy('position')->get(['path', 'title']));
            foreach ($own as $p) {
                $menu[] = ['path' => (string) $p->path, 'title' => (string) $p->title];
            }
            if (SitePost::query()->where('site_id', $site->id)->live()->exists()) {
                $menu[] = ['path' => '/blog', 'title' => 'Blog'];
            }
        } else {
            $pages = SitePage::query()->where('site_id', $site->id)->where('status', 'published')->where('in_menu', true)->orderBy('position')->get(['path', 'title']);
            $hasPosts = SitePost::query()->where('site_id', $site->id)->live()->exists();
            foreach ($pages as $p) {
                if ($p->path === '/blog' && ! $hasPosts) {
                    continue; // QA 17 Dec (Dinakar FB-9): no Blog in the menu until there is a post to read
                }
                $menu[] = ['path' => $p->path, 'title' => $p->title];
                if ($p->path === '/') {
                    $menu[] = ['path' => '/homes', 'title' => 'Homes for sale'];
                }
            }
            if (! in_array('/homes', array_column($menu, 'path'), true)) {
                array_unshift($menu, ['path' => '/homes', 'title' => 'Homes for sale']);
            }
            // "Home value" sits after "Homes for sale", unless the site has a Sell page in the menu (TP2), which leads to it.
            if (! in_array('/sell', array_column($menu, 'path'), true)) {
                $at = array_search('/homes', array_column($menu, 'path'), true);
                array_splice($menu, (int) $at + 1, 0, [['path' => '/home-value', 'title' => 'Home value']]);
            }
            if ($hasPosts && ! in_array('/blog', array_column($menu, 'path'), true)) {
                $menu[] = ['path' => '/blog', 'title' => 'Blog'];
            }
        }
        // Owner's request (Dec 2026): "Our agents" in every design's menu (unless a saved menu says otherwise), when the
        // brokerage has agents to show: before About, Join us or Contact.
        if ($agentSite === null && ! (is_array($custom) && $custom !== []) && ! in_array('/agents', array_column($menu, 'path'), true) && self::hasAgents()) {
            $at = count($menu);
            foreach (['/about', '/join-us', '/contact', '/blog'] as $before) {
                $i = array_search($before, array_column($menu, 'path'), true);
                if ($i !== false) {
                    $at = min($at, (int) $i);
                }
            }
            array_splice($menu, $at, 0, [['path' => '/agents', 'title' => 'Our agents']]);
        }
        $footer = [];
        foreach ((array) ($site->menus['footer'] ?? []) as $m) {
            $footer[] = ['path' => (string) $m['url'], 'title' => (string) $m['label']];
        }

        $landing = $agentSite === null && Designs::isLanding($site->template);
        $rules = AgentSites::rules();
        $agent = null;
        if ($agentSite !== null) {
            $p = AgentSites::profile($agentSite);
            $agent = ['name' => $p['name'], 'phone' => $p['phone'], 'email' => $p['email'], 'photo' => $p['photo'], 'licence' => $p['licence'], 'home' => $context->url('/'),
                'ulid' => $agentSite->ulid, 'slug' => (string) $agentSite->slug, 'base' => $context->prefix(), 'brokerage' => $site->displayName()];
        }

        return ['agent' => $agent, 'template' => $agentSite !== null && $rules['template'] ? $agentSite->template : $site->template,
            'brand' => $agentSite !== null && $rules['colours'] ? $agentSite->brand : $site->brand, 'menu' => $menu, 'footer' => $footer !== [] ? $footer : ($landing ? [...$menu, ['path' => '/home-value', 'title' => 'Home value']] : [...$menu, ['path' => '/market', 'title' => 'Market reports']]), 'landing' => $landing, 'powered' => app(PoweredBy::class)->forTenant($tenantId), 'year' => CarbonImmutable::now()->year,
            'mapbox' => app(Maps::class)->token(), 'ailly' => self::ailly(), 'disclaimers' => array_values(array_unique(array_filter($disclaimers, fn ($d): bool => is_string($d) && $d !== ''))),
            'mls' => FooterDisclosures::for($tenantId), // SU2: locked MLS disclosure in every design's footer
            'notices' => StateNotices::for($site), // B141: TREC links on every Texas brokerage website
            'signup_after' => max(0, min(20, (int) ($site->settings['signup_after'] ?? config('sites.signup_after', 3)))), 'consent' => Consent::DEFAULT_SMS_WORDING];
    }

    /**
     * The assistant when the brokerage has switched it on: its name and photo on this website (an agent's own, or the
     * brokerage's; null photo = the built-in illustration).
     *
     * @return array{name: string, photo: string|null, nudge: bool}|null
     */
    private static function ailly(): ?array
    {
        $brokerage = Site::query()->where('kind', 'brokerage')->where('status', 'live')->first();
        $settings = AillySettings::for($brokerage);

        return $settings['enabled'] ? AillySettings::persona(app(SiteContext::class)->agent() ?? $brokerage, $brokerage) + ['nudge' => $settings['nudge']] : null;
    }

    /** Whether the brokerage's agent directory has anyone in it: live agent websites, or agents the state lists under it. */
    private static function hasAgents(): bool
    {
        if (app(DemoView::class)->active()) {
            return true; // design previews show the sample agents
        }
        if (! AgentSites::rules()['enabled']) {
            return false;
        }

        return app(AgentSiteController::class)->live() !== [] || app(FirmAgents::class)->all() !== [];
    }
}
