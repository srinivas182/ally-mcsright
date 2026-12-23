<?php

declare(strict_types=1);

namespace Modules\Sites\Http;

use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Modules\Core\Tenancy\TenantContext;
use Modules\Marketing\Content\Publisher;
use Modules\Sites\Content\LicenceView;
use Modules\Sites\Content\Redirects;
use Modules\Sites\Http\Controllers\AccessibilityController;
use Modules\Sites\Http\Controllers\AgentSiteController;
use Modules\Sites\Http\Controllers\AillyController;
use Modules\Sites\Http\Controllers\BlogController;
use Modules\Sites\Http\Controllers\CalculatorController;
use Modules\Sites\Http\Controllers\FunnelController;
use Modules\Sites\Http\Controllers\IdxController;
use Modules\Sites\Http\Controllers\PrivacyController;
use Modules\Sites\Http\Controllers\ReferAFriendController;
use Modules\Sites\Http\Controllers\ReferralController;
use Modules\Sites\Http\Controllers\SearchInviteController;
use Modules\Sites\Http\Controllers\ShareCardController;
use Modules\Sites\Http\Controllers\SiteController;
use Modules\Sites\Http\Controllers\ValuationController;
use Modules\Sites\Http\Controllers\VisitorController;
use Modules\Sites\Models\Site;
use Modules\Sites\Rendering\Chrome;
use Modules\Sites\Rendering\Seo;
use Modules\Sites\SiteSetup;
use Modules\Sites\Support\Designs;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The public website's own routes, kept apart from the back office's (no session, no CSRF, cacheable). */
final class SiteRouter
{
    private Router $router;

    public function __construct(Dispatcher $events, Container $container)
    {
        $this->router = new Router($events, $container);
        $r = $this->router;
        $r->get('robots.txt', [SiteController::class, 'robots']);
        $r->get('sitemap.xml', [SiteController::class, 'sitemap']);
        $r->get('llms.txt', [SiteController::class, 'llms']);
        // MK4: this website's IndexNow key, so a new AI-written post can be announced to search engines at once.
        $r->get('indexnow-key.txt', fn (Request $request) => response(Publisher::indexNowKey($request->getHost()), 200, ['Content-Type' => 'text/plain']));
        $r->post('_lead', [SiteController::class, 'lead']);
        $r->post('_refer', [ReferAFriendController::class, 'send']); // Dec 2026: refer a friend to an agent
        $r->post('_claim/start', [AgentSiteController::class, 'claimStart']); // Dec 2026: Claim this page
        $r->post('_claim/verify', [AgentSiteController::class, 'claimVerify']);
        $r->get('_preview/{page}', [SiteController::class, 'preview'])->where('page', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}');
        $r->get('homes', [IdxController::class, 'search']);
        $r->get('homes/compare', [IdxController::class, 'compare']);
        $r->get('home-value', [ValuationController::class, 'show']);
        $r->get('privacy', [PrivacyController::class, 'show']);
        $r->post('_privacy', [PrivacyController::class, 'store']); // TR1: privacy requests
        $r->get('privacy/confirm/{token}', [PrivacyController::class, 'confirm'])->where('token', '[A-Za-z0-9]{48}');
        $r->get('accessibility', [AccessibilityController::class, 'show']); // AX1
        $r->post('_valuation', [ValuationController::class, 'submit']);
        $r->get('go/{slug}', [FunnelController::class, 'show'])->where('slug', '[a-z0-9-]{1,80}');
        $r->post('_funnel/{slug}', [FunnelController::class, 'submit'])->where('slug', '[a-z0-9-]{1,80}');
        $r->post('_t', [VisitorController::class, 'track']);
        $r->post('_auth/start', [VisitorController::class, 'start']);
        $r->post('_auth/verify', [VisitorController::class, 'verify']);
        $r->get('_invite/{token}', [SearchInviteController::class, 'open'])->where('token', '[A-Za-z0-9=_\-]{40,2000}'); // Dec 2026: "Invite to my home search"
        $r->post('_auth/invite', [SearchInviteController::class, 'accept']);
        $r->get('_me', [VisitorController::class, 'show']);
        $r->post('_me/favourites', [VisitorController::class, 'favourite']);
        $r->post('_me/searches', [VisitorController::class, 'saveSearch']);
        $r->post('_me/searches/text', [VisitorController::class, 'textSearch']); // IDX10
        $r->get('_search', [IdxController::class, 'results']);
        $r->post('_map', [IdxController::class, 'openMap']);
        $r->post('_ailly/start', [AillyController::class, 'start']);
        $r->post('_ailly/message', [AillyController::class, 'message']);
        $r->post('_ailly/contact', [AillyController::class, 'contact']);
        $r->post('_ailly/slots', [AillyController::class, 'slots']);
        $r->post('_ailly/poll', [AillyController::class, 'poll']);
        $r->post('_ailly/feedback', [AillyController::class, 'feedback']);
        $r->get('homes/{listing}/{slug?}', [IdxController::class, 'listing'])->where(['listing' => '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}', 'slug' => '[a-z0-9-]{0,140}']);
        $r->get('og.jpg', ShareCardController::class); // OG1: the share picture of pages without their own
        $r->get('blog', [BlogController::class, 'index']);
        $r->get('blog/feed.xml', [BlogController::class, 'feed']);
        $r->get('blog/category/{category}', [BlogController::class, 'category'])->where('category', '[a-z0-9-]{1,60}');
        $r->get('blog/{slug}', [BlogController::class, 'show'])->where('slug', '[a-z0-9-]{1,120}');
        $r->get('_preview/post/{post}', [BlogController::class, 'preview'])->where('post', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}');
        $r->get('calculators', [CalculatorController::class, 'index']);
        $r->get('calculators/{kind}', [CalculatorController::class, 'show'])->where('kind', '[a-z-]{3,30}');
        $r->get('_ref', [ReferralController::class, 'me']); // AG2: remember the agent, and "Your agent" on every page
        $r->get('r/{slug}', [ReferralController::class, 'go'])->where('slug', '[a-z0-9-]{1,80}');
        $r->get('agents', [AgentSiteController::class, 'directory']);
        // Owner's request (Dec 2026): home search, home pages, home value and area pages inside an agent's website, so the
        // visitor keeps the agent's header and menu and every enquiry is theirs.
        $agentSlug = ['slug' => '[a-z0-9-]{1,80}'];
        $r->get('agents/{slug}/homes', [AgentSiteController::class, 'homes'])->where($agentSlug);
        $r->get('agents/{slug}/homes/compare', [IdxController::class, 'compare'])->where($agentSlug); // B148: "See saved homes" on an agent's page
        $r->get('agents/{slug}/homes/{listing}/{words?}', [AgentSiteController::class, 'home'])->where($agentSlug + ['listing' => '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}', 'words' => '[a-z0-9-]{0,140}']);
        $r->get('agents/{slug}/home-value', [AgentSiteController::class, 'homeValue'])->where($agentSlug);
        $r->get('agents/{slug}/market/{place}', [AgentSiteController::class, 'market'])->where($agentSlug + ['place' => '[a-z0-9-]{2,140}']);
        $r->get('agents/{slug}/refer-a-friend', [AgentSiteController::class, 'referFriend'])->where($agentSlug);
        $r->get('agents/{slug}/claim', [AgentSiteController::class, 'claim'])->where($agentSlug);
        $r->get('agents/{slug}/card', [AgentSiteController::class, 'card'])->where($agentSlug); // the agent's digital business card
        $r->get('agents/{slug}/card.vcf', [AgentSiteController::class, 'cardFile'])->where($agentSlug);
        $r->get('agents/{slug}/blog', [AgentSiteController::class, 'blog'])->where($agentSlug);
        $r->get('agents/{slug}/blog/category/{category}', [AgentSiteController::class, 'blogCategory'])->where($agentSlug + ['category' => '[a-z0-9-]{1,60}']);
        $r->get('agents/{slug}/blog/{post}', [AgentSiteController::class, 'blogPost'])->where($agentSlug + ['post' => '[a-z0-9-]{1,120}']);
        $r->get('agents/{slug}/{path?}', [AgentSiteController::class, 'show'])->where(['slug' => '[a-z0-9-]{1,80}', 'path' => '[a-z0-9/\-]{0,130}']);
        $r->get('market', [IdxController::class, 'markets']);
        $r->get('market/{place}', [IdxController::class, 'market'])->where('place', '[a-z0-9-]{2,140}');
        app(SiteExtensions::class)->apply($r); // other modules' pages, e.g. /careers
        $r->get('{path?}', [SiteController::class, 'page'])->where('path', '[A-Za-z0-9/_\-]*');
    }

    public function dispatch(Request $request): Response
    {
        // DM2: once the brokerage's own domain is connected, its free address sends visitors (and search engines) there,
        // so the website is found at one address. Until then, and if the domain stops working, the free address serves it.
        if ($request->isMethod('GET') && ! str_starts_with(ltrim($request->path(), '/'), '_') && ($own = self::ownDomain($request)) !== null) {
            return redirect()->away('https://'.$own.$request->getRequestUri(), 301)->header('Cache-Control', 'public, max-age=300');
        }
        // LV3: no active licence and none being checked: "coming soon" on every page (a brokerage may not advertise).
        if ($request->isMethod('GET') && app(LicenceView::class)->closed() && preg_match('#^(_|robots\.txt$|indexnow-key\.txt$|favicon)#', ltrim($request->path(), '/')) !== 1
            && ($closed = Site::query()->where('kind', 'brokerage')->first()) !== null) {
            return response()->view('sites::coming-soon', ['site' => $closed], 200)->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
        }
        // LP1: a landing page website has no home search, property pages or market reports: those addresses go home.
        if ($request->isMethod('GET') && preg_match('#^(homes|market)(/|$)#', ltrim($request->path(), '/')) === 1
            && Designs::isLanding(Site::query()->where('kind', 'brokerage')->first()?->template)) {
            return redirect('/', 302)->header('Cache-Control', 'no-store');
        }
        try {
            $response = $this->router->dispatch($request);
        } catch (NotFoundHttpException|MethodNotAllowedHttpException) {
            $response = response()->view('sites::missing', ['site' => null], 404)->header('Cache-Control', 'public, max-age=60');
        }
        // A moved address: send it on to its new page (only when nothing else answered it).
        if ($response->getStatusCode() === 404 && $request->isMethod('GET')) {
            $site = Site::query()->where('kind', 'brokerage')->first();
            $path = '/'.ltrim($request->path(), '/').($request->getQueryString() !== null ? '?'.$request->getQueryString() : '');
            $to = $site !== null ? (app(Redirects::class)->find($site, $path) ?? app(Redirects::class)->find($site, '/'.ltrim($request->path(), '/'))) : null;
            if ($to !== null) {
                return redirect(str_starts_with($to['to'], '/') ? $request->getSchemeAndHttpHost().$to['to'] : $to['to'], $to['code'])->header('Cache-Control', 'public, max-age=3600');
            }
        }

        // DM1: a back-office address (/backoffice, /login, an old /settings/… link): on to the back office.
        if ($response->getStatusCode() === 404 && $request->isMethod('GET') && app(TenantContext::class)->check()
            && ($office = BackOfficeLinks::target($request, app(TenantContext::class)->current())) !== null) {
            return redirect()->away($office)->header('Cache-Control', 'no-store');
        }
        // QA 22 Dec (Lakshmi B149): on a live website, "Page not found" keeps the header, menu and search.
        if ($response->getStatusCode() === 404 && $request->isMethod('GET') && str_contains((string) $response->getContent(), 'has moved or no longer exists')
            && ($live = Site::query()->where('kind', 'brokerage')->where('status', 'live')->first()) !== null) {
            $branded = rescue(fn () => response()->view('sites::not-found', ['site' => $live, 'current' => '', 'chrome' => Chrome::for($live, (int) app(TenantContext::class)->id()),
                'seo' => Seo::build($live, $request->getSchemeAndHttpHost(), '/'.ltrim($request->path(), '/'), 'Page not found | '.$live->displayName(), 'This page has moved or no longer exists.', null, false, [], [])], 404)
                ->header('Cache-Control', 'public, max-age=60')->header('X-Robots-Tag', 'noindex'), null, false);
            // A view answer renders when it is created; if anything in it fails, the plain page above stays.
            if ($branded !== null) {
                return $branded;
            }
        }

        return $response;
    }

    /** The brokerage's connected custom domain when this request came in on its free address; null otherwise. */
    private static function ownDomain(Request $request): ?string
    {
        if (! app(TenantContext::class)->check()) {
            return null;
        }
        $sites = app(SiteSetup::class);
        $hosts = $sites->hosts();
        $free = collect($hosts)->firstWhere('kind', 'platform')['host'] ?? null;
        $live = $sites->liveHost();

        return $free !== null && $live !== null && $live !== $free && strtolower($request->getHost()) === $free ? $live : null;
    }
}
