<?php

declare(strict_types=1);

namespace Modules\Sites\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Ads\Studio\BrandKits;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Support\Connections;
use Modules\Core\Support\Phone;
use Modules\Core\Tenancy\TenantContext;
use Modules\Roster\Brokerage\BrokerageLicences;
use Modules\Sites\AgentSites;
use Modules\Sites\Content\MediaLibrary;
use Modules\Sites\Content\Menus;
use Modules\Sites\Content\Redirects;
use Modules\Sites\Content\StarterSite;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SitePage;
use Modules\Sites\PoweredBy;
use Modules\Sites\SiteAccess;
use Modules\Sites\SiteSetup;
use Modules\Sites\Support\DesignCards;
use Modules\Sites\Support\StateNotices;
use Modules\Sites\Tools\HomeCalculators;

/** Settings → Website: create the brokerage site from a template, edit details, SEO and AI visibility, publish, domains. */
final class WebsiteSettingsController
{
    public function index(Request $request, SiteSetup $sites, PoweredBy $powered, TenantContext $tenants): Response
    {
        self::manager($request);
        $site = $sites->brokerageSite();

        return Inertia::render('settings/website', [
            'site' => $site === null ? null : [
                'ulid' => $site->ulid, 'template' => $site->template, 'status' => $site->status, 'published_at' => $site->published_at?->toIso8601String(),
                'info' => $site->info, 'brand' => $site->brand, 'seo' => $site->seo ?? [], 'ai_crawlers' => $site->ai_crawlers,
                'signup_after' => (int) ($site->settings['signup_after'] ?? config('sites.signup_after', 3)),
                'pages' => $site->pages()->orderBy('position')->get()->map(fn (SitePage $p): array => ['ulid' => $p->ulid, 'path' => $p->path, 'title' => $p->title, 'layout' => $p->layout,
                    'meta_description' => $p->meta_description, 'noindex' => $p->noindex, 'in_menu' => $p->in_menu])->values(),
            ],
            'hosts' => $sites->hosts(),
            'live_host' => $sites->liveHost(),
            // UX1: why Publish cannot work yet, shown beside the button (it used to fail without a word).
            'publish_blocked' => $site !== null && $site->status !== 'live' && class_exists(BrokerageLicences::class) && ! app(BrokerageLicences::class)->mayPublish()
                ? 'Your website can go live once one of your licenses is active. Renew it with the state, or add an active license.' : null,
            // LV3: while a licence is being checked, the website shows as a landing page without listings.
            'licence_landing' => class_exists(BrokerageLicences::class) && app(BrokerageLicences::class)->siteMode() === BrokerageLicences::LANDING,
            // LV3: listing designs need an active licence; without one only landing page designs can be chosen.
            'listing_designs' => ! class_exists(BrokerageLicences::class) || app(BrokerageLicences::class)->siteMode() === BrokerageLicences::FULL,
            // TP2: the standard pages this website doesn't have yet.
            'starter_missing' => $site !== null ? array_values(array_diff(array_column(StarterSite::pages((array) $site->info), 'path'),
                SitePage::query()->where('site_id', $site->id)->pluck('path')->all())) : [],
            'cname_target' => (string) config('sites.cname_target'),
            'templates' => DesignCards::all(),
            'powered_by' => $powered->forTenant($tenants->id()),
            'agent_rules' => AgentSites::rules(),
            'calculators' => HomeCalculators::defaults($site),
            'agent_sites' => Site::query()->where('kind', 'agent')->orderBy('slug')->limit(500)->get()->map(fn (Site $s): array => ['ulid' => $s->ulid,
                'name' => (string) ($s->info['name'] ?? $s->slug), 'slug' => (string) $s->slug, 'status' => $s->status])->values(),
            'menus' => $site === null ? null : ['main' => $site->menus['main'] ?? Menus::defaults($site), 'footer' => $site->menus['footer'] ?? [], 'custom' => ! empty($site->menus['main'])],
            // QA 22 Dec (B141): Texas websites link to the brokerage's own completed IABS form.
            'iabs' => $site === null || ! StateNotices::texas($site) ? null : ['url' => (string) ($site->settings['iabs_url'] ?? ''), 'missing' => StateNotices::missing($site)],
            'redirects' => $site === null ? [] : DB::connection(Connections::cell())->table('site_redirects')->where('site_id', $site->id)->orderBy('from_path')->limit(500)->get()
                ->map(fn ($r): array => ['id' => (int) $r->id, 'from' => (string) $r->from_path, 'to' => (string) $r->to_url, 'code' => (int) $r->code, 'hits' => (int) $r->hits])->values(),
        ]);
    }

    public function store(Request $request, SiteSetup $sites): RedirectResponse
    {
        $user = self::manager($request);
        $data = $request->validate(['template' => ['required', 'string', Rule::in(array_keys((array) config('sites.templates')))],
            'info' => ['nullable', 'array'], 'info.tagline' => ['nullable', 'string', 'max:200'], 'info.phone' => ['nullable', 'string', 'max:30', Phone::rule()], 'info.email' => ['nullable', 'email', 'max:150'],
            'info.city' => ['nullable', 'string', 'max:80'], 'info.state' => ['nullable', 'string', 'size:2'], 'info.area' => ['nullable', 'string', 'max:120']]);
        $sites->create($data['template'], $data['info'] ?? [], $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Your website is ready. Review it, then publish when you are happy.']);

        return back();
    }

    public function update(Request $request, SiteSetup $sites): RedirectResponse
    {
        $user = self::manager($request);
        $site = self::site($sites);
        $data = $request->validate(['template' => ['nullable', 'string'], 'ai_crawlers' => ['nullable', 'boolean'],
            'info' => ['nullable', 'array'], 'info.name' => ['nullable', 'string', 'max:120'], 'info.tagline' => ['nullable', 'string', 'max:200'], 'info.about' => ['nullable', 'string', 'max:3000'],
            'info.email' => ['nullable', 'email', 'max:150'], 'info.phone' => ['nullable', 'string', 'max:30', Phone::rule()], 'info.social' => ['nullable', 'array'], 'info.social.*' => ['nullable', 'string', 'max:290'],
            'info.privacy' => ['nullable', 'string', 'max:20000'],
            'brand' => ['nullable', 'array'], 'brand.primary' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'], 'brand.accent' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'brand.logo_url' => ['nullable', 'url:https', 'max:490'], 'brand.hero_image' => ['nullable', 'url:https', 'max:490'], 'brand.office' => ['nullable', 'in:full,accent,off'],
            'settings' => ['nullable', 'array'], 'settings.signup_after' => ['nullable', 'integer', 'min:0', 'max:20'],
            'seo' => ['nullable', 'array'], 'seo.title_suffix' => ['nullable', 'string', 'max:60'], 'seo.description' => ['nullable', 'string', 'max:300']]);
        $sites->update($site, $data, $user);
        // QA 16 Dec (Deeksha B022, B024): one set of brand colours for the website and the brand kit.
        if (isset($data['brand']) && class_exists(BrandKits::class)) {
            app(BrandKits::class)->useWebsiteColors(array_map('strval', array_intersect_key((array) $data['brand'], ['primary' => 1, 'accent' => 1])));
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Website saved.']);

        return back();
    }

    /**
     * UX2 (owner's design, Dec 2026): Brand and colors › Back office look. The main colour (shared with the website
     * and the brand kit), how far it goes, the menu style, the letters and the text size, for everyone in the
     * brokerage. Owners and website managers only.
     */
    public function look(Request $request, SiteSetup $sites): RedirectResponse
    {
        $user = self::manager($request);
        $data = $request->validate(['primary' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'], 'office' => ['nullable', 'in:full,accent,off'],
            'menu' => ['nullable', 'in:'.implode(',', SiteSetup::LOOK['menu'])], 'letters' => ['nullable', 'in:'.implode(',', SiteSetup::LOOK['letters'])],
            'text' => ['nullable', 'in:'.implode(',', SiteSetup::LOOK['text'])]]);
        $sites->look(self::site($sites), array_filter($data, fn ($v): bool => is_string($v)), $user);
        if (is_string($data['primary'] ?? null) && class_exists(BrandKits::class)) {
            app(BrandKits::class)->useWebsiteColors(['primary' => $data['primary']]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved. Everyone in your brokerage now sees the new look.']);

        return back();
    }

    public function publish(Request $request, SiteSetup $sites): RedirectResponse
    {
        $user = self::manager($request);
        $live = $request->validate(['live' => ['required', 'boolean']])['live'];
        $sites->publish(self::site($sites), (bool) $live, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => $live ? 'Your website is live.' : 'Your website is offline and shows a coming-soon page.']);

        return back();
    }

    /** TP2: adds the standard pages (and starter blog posts) a website made before them is missing. */
    public function starterPages(Request $request, SiteSetup $sites): RedirectResponse
    {
        $user = self::manager($request);
        $added = $sites->addStarterPages(self::site($sites), $user);
        $titles = array_column(StarterSite::pages((array) self::site($sites)->info), 'title', 'path');
        Inertia::flash('toast', ['type' => 'success', 'message' => $added === [] ? 'Your website already has every standard page.'
            : 'Added '.count($added).' '.(count($added) === 1 ? 'page' : 'pages').': '.implode(', ', array_map(fn (string $path): string => $titles[$path] ?? $path, $added)).'. Edit them any time.']);

        return back();
    }

    public function page(Request $request, SiteSetup $sites, SitePage $page): RedirectResponse
    {
        self::manager($request);
        abort_unless($page->site_id === self::site($sites)->id, 404);
        $data = $request->validate(['title' => ['required', 'string', 'max:120'], 'meta_description' => ['nullable', 'string', 'max:300'],
            'noindex' => ['required', 'boolean'], 'in_menu' => ['required', 'boolean']]);
        $before = $page->only(['title', 'meta_description', 'noindex', 'in_menu']);
        $page->fill(['title' => trim(strip_tags($data['title'])), 'meta_description' => isset($data['meta_description']) ? trim(strip_tags($data['meta_description'])) : null,
            'noindex' => $page->path === '/' ? false : (bool) $data['noindex'], 'in_menu' => (bool) $data['in_menu']])->save();
        $changes = [];
        foreach ($before as $field => $old) {
            if ($page->getAttribute($field) !== $old) {
                $changes[$field] = ['old' => $old, 'new' => $page->getAttribute($field)];
            }
        }
        app(AuditLogger::class)->record('sites.page_updated', $page, changes: $changes);

        return back();
    }

    public function preview(Request $request, SiteSetup $sites, SitePage $page): JsonResponse
    {
        self::manager($request);
        abort_unless($page->site_id === self::site($sites)->id, 404);

        return response()->json(['url' => $sites->previewUrl($page)]);
    }

    public function domain(Request $request, SiteSetup $sites): RedirectResponse
    {
        $user = self::manager($request);
        self::site($sites);
        $sites->addDomain((string) $request->validate(['host' => ['required', 'string', 'max:253']])['host'], $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Domain added. Add the DNS record shown; we check it every few minutes and your website moves to it once it is connected.']);

        return back();
    }

    /** DM2: check a domain now. */
    public function checkDomain(Request $request, SiteSetup $sites, string $domain): RedirectResponse
    {
        $user = self::manager($request);
        $d = $sites->checkDomain($domain, $user);
        Inertia::flash('toast', $d->check_message === null ? ['type' => 'success', 'message' => "{$d->host} is connected. Your website now opens there."]
            : ['type' => 'info', 'message' => $d->check_message]);

        return back();
    }

    /** DM2: stop using a domain (the website stays on its free address). */
    public function removeDomain(Request $request, SiteSetup $sites, string $domain): RedirectResponse
    {
        $user = self::manager($request);
        $sites->removeDomain($domain, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Domain removed. Your website is on its free address.']);

        return back();
    }

    public function agentRules(Request $request, AgentSites $agents): RedirectResponse
    {
        $user = self::manager($request);
        $agents->saveRules($request->validate(['enabled' => ['required', 'boolean'], 'template' => ['required', 'boolean'], 'colours' => ['required', 'boolean'],
            'sections' => ['required', 'boolean'], 'domain' => ['required', 'boolean'], 'referrals' => ['sometimes', 'boolean'], 'approval' => ['sometimes', 'boolean'],
            'unjoined' => ['sometimes', 'boolean'], 'post_approval' => ['sometimes', 'boolean']]), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Brand kit saved.']);

        return back();
    }

    /**
     * QA 22 Dec (Lakshmi B141): the brokerage's completed TREC Information About Brokerage Services form, as a PDF
     * kept on the website, or a link to where the broker already keeps it. Empty clears it (back to TREC's page).
     */
    public function iabs(Request $request, SiteSetup $sites): RedirectResponse
    {
        $user = self::manager($request);
        $site = self::site($sites);
        $data = $request->validate(['file' => ['nullable', 'file', 'mimes:pdf', 'max:5120'], 'url' => ['nullable', 'url:https', 'max:490']],
            ['file.mimes' => 'Upload the IABS form as a PDF.', 'file.max' => 'The PDF must be under 5 MB.', 'url.url' => 'Use a link that starts with https://.']);
        $url = (string) ($data['url'] ?? '');
        if ($request->file('file') !== null) {
            $path = 'sites/'.$site->tenant_id.'/iabs-'.Str::lower((string) Str::ulid()).'.pdf';
            Storage::disk(MediaLibrary::disk())->put($path, (string) $request->file('file')->get(), ['visibility' => 'public', 'ContentType' => 'application/pdf']);
            $url = MediaLibrary::publicUrl($path);
        }
        $site->forceFill(['settings' => ['iabs_url' => $url] + ($site->settings ?? [])])->save();
        app(AuditLogger::class)->record('sites.iabs_saved', $site, metadata: ['uploaded' => $request->file('file') !== null, 'cleared' => $url === ''], severity: 'notice');
        Inertia::flash('toast', ['type' => 'success', 'message' => $url === '' ? 'IABS link removed. Your website links to TREC\'s page until you add yours.'
            : 'IABS form saved. Your website now links to it in the footer of every page.']);

        return back();
    }

    /** AW1: the brokerage's own figures for the website calculators and listing payment estimates. */
    public function calculators(Request $request, SiteSetup $sites): RedirectResponse
    {
        $user = self::manager($request);
        $data = $request->validate(['rate' => ['required', 'numeric', 'min:0', 'max:20'], 'down_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'tax_rate' => ['required', 'numeric', 'min:0', 'max:5'], 'insurance' => ['required', 'integer', 'min:0', 'max:5000']]);
        $site = self::site($sites);
        $site->forceFill(['settings' => ['calculators' => array_map(fn ($v): float => (float) $v, $data)] + ($site->settings ?? [])])->save();
        app(AuditLogger::class)->record('sites.calculators_saved', $site, metadata: $data, severity: 'info');
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Calculator figures saved.']);

        return back();
    }

    /** Owners and staff can take an agent's website offline (or back online). */
    public function agentPublish(Request $request, AgentSites $agents, string $agent): RedirectResponse
    {
        $user = self::manager($request);
        $site = Site::query()->where('ulid', $agent)->where('kind', 'agent')->firstOrFail();
        $agents->publish($site, (bool) $request->validate(['live' => ['required', 'boolean']])['live'], $user);

        return back();
    }

    public function menus(Request $request, SiteSetup $sites, Menus $menus): RedirectResponse
    {
        self::manager($request);
        $data = $request->validate(['main' => ['nullable', 'array', 'max:10'], 'footer' => ['nullable', 'array', 'max:10'], 'main.*.label' => ['required', 'string', 'max:40'],
            'main.*.url' => ['required', 'string', 'max:200'], 'footer.*.label' => ['required', 'string', 'max:40'], 'footer.*.url' => ['required', 'string', 'max:200']]);
        $menus->save(self::site($sites), $data);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Menus saved.']);

        return back();
    }

    public function redirect(Request $request, SiteSetup $sites, Redirects $redirects): RedirectResponse
    {
        self::manager($request);
        $data = $request->validate(['from' => ['required', 'string', 'max:300'], 'to' => ['required', 'string', 'max:500'], 'code' => ['nullable', 'in:301,302']]);
        $redirects->save(self::site($sites), $data['from'], $data['to'], (int) ($data['code'] ?? 301));

        return back();
    }

    public function importRedirects(Request $request, SiteSetup $sites, Redirects $redirects): RedirectResponse
    {
        self::manager($request);
        $r = $redirects->import(self::site($sites), (string) $request->validate(['lines' => ['required', 'string', 'max:200000']])['lines']);
        Inertia::flash('toast', ['type' => $r['failed'] === [] ? 'success' : 'warning', 'message' => $r['saved'].' redirects added'
            .($r['failed'] !== [] ? '; '.count($r['failed']).' lines skipped (e.g. "'.$r['failed'][0].'")' : '').'.']);

        return back();
    }

    public function deleteRedirect(Request $request, SiteSetup $sites, int $redirect): RedirectResponse
    {
        self::manager($request);
        DB::connection(Connections::cell())->table('site_redirects')->where('site_id', self::site($sites)->id)->where('id', $redirect)->delete();

        return back();
    }

    private static function site(SiteSetup $sites): Site
    {
        return $sites->brokerageSite() ?? abort(404);
    }

    private static function manager(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && SiteAccess::manager($user), 403);

        return $user;
    }
}
