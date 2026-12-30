<?php

declare(strict_types=1);

namespace Modules\Sites\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Core\Agents\AgentCredentials;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Host;
use Modules\Core\Tenancy\TenantContext;
use Modules\Listings\Search\ListingSearch;
use Modules\Sites\Agents\AgentLeads;
use Modules\Sites\Agents\ClaimProof;
use Modules\Sites\Agents\FirmAgents;
use Modules\Sites\AgentSites;
use Modules\Sites\Content\MediaLibrary;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SitePage;
use Modules\Sites\Rendering\Chrome;
use Modules\Sites\Rendering\PageRenderer;
use Modules\Sites\Rendering\Seo;
use Modules\Sites\Rendering\SiteContext;
use Modules\Sites\Support\FormNotice;
use Modules\Sites\Visitors\SignIn;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The agent directory (/agents) and each agent's website at /agents/{slug} (specs/websites/09). Only live websites
 * of active agents are shown, and only when the brokerage has agent websites turned on.
 */
final class AgentSiteController
{
    public function __construct(private readonly TenantContext $tenants, private readonly SiteContext $context) {}

    public function directory(Request $request): Response
    {
        $brokerage = $this->brokerage();
        if (! $brokerage instanceof Site) {
            return $brokerage;
        }
        $q = mb_strtolower(trim((string) $request->query('q', '')));
        $language = trim((string) $request->query('language', ''));
        $all = array_map(fn (Site $s): array => AgentSites::profile($s) + ['slug' => (string) $s->slug, 'joined' => true], $this->live());
        // B3: the agents the state lists under the brokerage who haven't joined yet (unless the broker switched them off).
        foreach (app(FirmAgents::class)->all() as $f) {
            $all[] = ['name' => $f['name'], 'first_name' => $f['first_name'], 'tagline' => 'Real estate agent', 'bio' => '', 'phone' => '', 'email' => '',
                'areas' => ($brokerage->info['area'] ?? '') !== '' ? [(string) $brokerage->info['area']] : [],
                'languages' => [], 'specialties' => [], 'photo' => null, 'licence' => ['state' => $f['state'], 'number' => $f['number']], 'mls_ids' => [], 'slug' => $f['slug'], 'joined' => false, 'sample' => $f['sample'] ?? false];
        }
        $languages = array_values(array_unique(array_merge(...array_map(fn (array $a): array => $a['languages'], $all))));
        sort($languages);
        // Owner's request (Dec 2026): filter by area, and sort, as the leading brokerages' agent search does.
        $areas = array_values(array_unique(array_merge(...array_map(fn (array $a): array => $a['areas'], $all))));
        sort($areas);
        $area = trim((string) $request->query('area', ''));
        // Dec 2026: what the agents help with (first-time buyers, luxury, investors…), in the list's own order.
        $used = array_merge(...array_map(fn (array $a): array => $a['specialties'], $all));
        $helps = array_values(array_filter(AgentSites::SPECIALTIES, fn (string $l): bool => in_array($l, $used, true)));
        $help = in_array((string) $request->query('help', ''), $helps, true) ? (string) $request->query('help') : '';
        $sort = $request->query('sort') === 'za' ? 'za' : 'az';
        $agents = array_values(array_filter($all, fn (array $a): bool => ($q === '' || str_contains(mb_strtolower($a['name'].' '.implode(' ', $a['areas']).' '.implode(' ', $a['languages']).' '.implode(' ', $a['specialties'])), $q))
            && ($language === '' || in_array($language, $a['languages'], true)) && ($area === '' || in_array($area, $a['areas'], true))
            && ($help === '' || in_array($help, $a['specialties'], true))));
        // Agents with their own page and photo first, then by name.
        usort($agents, fn (array $x, array $y): int => ($y['joined'] <=> $x['joined']) ?: ($sort === 'za' ? strcmp($y['name'], $x['name']) : strcmp($x['name'], $y['name'])));
        $base = rtrim($request->getSchemeAndHttpHost(), '/');
        // QA 30 Dec (B253): example profiles are not counted as agents, and not listed for search engines.
        $samplesOnly = $all !== [] && collect($all)->every(fn (array $a): bool => (bool) ($a['sample'] ?? false));
        $real = collect($all)->reject(fn (array $a): bool => (bool) ($a['sample'] ?? false))->count();
        $list = ['@type' => 'ItemList', 'name' => 'Agents at '.$brokerage->displayName(), 'itemListElement' => array_map(fn (array $a, int $i): array => ['@type' => 'ListItem',
            'position' => $i + 1, 'item' => array_filter(['@type' => 'RealEstateAgent', 'name' => $a['name'], 'url' => $base.'/agents/'.$a['slug'], 'image' => $a['photo'],
                'parentOrganization' => ['@id' => $base.'/#organization']])], $agents, array_keys($agents))];

        return response()->view('sites::agents.directory', [
            'site' => $brokerage, 'current' => '/agents', 'agents' => $agents, 'languages' => $languages, 'q' => $q, 'language' => $language,
            'areas' => $areas, 'area' => $area, 'helps' => $helps, 'help' => $help, 'sort' => $sort, 'total' => $real, 'samples_only' => $samplesOnly, 'banner' => $this->banner($brokerage),
            'seo' => Seo::build($brokerage, $request->getSchemeAndHttpHost(), '/agents', 'Our agents | '.(string) ($brokerage->seo['title_suffix'] ?? $brokerage->displayName()),
                'Meet the real estate agents of '.$brokerage->displayName().': local experts for buying and selling'.(($brokerage->info['area'] ?? '') !== '' ? ' in '.$brokerage->info['area'] : '').'.',
                null, $q === '' && $language === '' && $help === '' && $agents !== [] && ! $samplesOnly, [['Agents', '/agents']], [], $samplesOnly ? [] : [$list]),
            'chrome' => Chrome::for($brokerage, $this->tenants->id()),
        ])->header('Cache-Control', 'public, max-age=60, s-maxage=300');
    }

    /**
     * The home page's banner photo, so Our agents opens with the same picture as the landing page (the design's own
     * photo until the broker picks one).
     */
    private function banner(Site $brokerage): ?string
    {
        $home = SitePage::query()->where('site_id', $brokerage->id)->where('path', '/')->first(['id', 'sections']);
        $hero = collect($home !== null ? $home->sections : [])->firstWhere('type', 'hero');
        $image = is_array($hero) ? ($hero['props']['image'] ?? null) : null;
        $image = is_string($image) && $image !== '' ? $image : ($brokerage->brand['hero_image'] ?? null);

        return app(MediaLibrary::class)->url(is_string($image) ? $image : null, 'hero');
    }

    public function show(Request $request, string $slug, ?string $path = null): Response|RedirectResponse
    {
        $brokerage = $this->brokerage();
        if (! $brokerage instanceof Site) {
            return $brokerage;
        }
        $agent = Site::query()->where('kind', 'agent')->where('slug', $slug)->where('status', 'live')->first();
        if ($agent === null && ($path === null || trim($path, '/') === '') && ($firm = app(FirmAgents::class)->find($slug)) !== null) {
            return $this->unjoined($request, $brokerage, $firm);
        }
        // Owner's request (Dec 2026): an agent who left the brokerage: their old links go to Our agents, so the visitor can
        // choose another agent (not a dead end).
        if ($agent !== null && AgentSites::rules()['enabled'] && ! $this->active($agent)) {
            return redirect('/agents', 302)->header('Cache-Control', 'public, max-age=300');
        }
        if ($agent === null || ! $this->active($agent)) {
            return response()->view('sites::missing', ['site' => $brokerage], 404)->header('Cache-Control', 'public, max-age=60');
        }
        // Grace period over and still no seat (where agents pay): the page shows what they're missing, as for an agent
        // who hasn't joined, and enquiries go to the broker (SiteLeads).
        $owner = User::query()->find($agent->user_id);
        if ($owner instanceof User && app()->bound('core.agent_has_seat') && ! (app('core.agent_has_seat'))($owner)) {
            $licence = DB::connection(Connections::cell())->table('roster_credentials')->where('user_id', $owner->id)->where('kind', 'licence')->orderByDesc('id')->first(['state_code', 'number']);

            return $this->unjoined($request, $brokerage, ['slug' => (string) $agent->slug, 'name' => $owner->name, 'first_name' => (string) $owner->first_name,
                'number' => (string) ($licence->number ?? ''), 'state' => (string) ($licence->state_code ?? '')], true, app(AgentCredentials::class)->mlsIds($owner->id));
        }
        $this->context->enterAgent($agent, '/agents/'.$agent->slug);
        $page = SitePage::query()->where('site_id', $agent->id)->where('path', '/'.trim((string) $path, '/'))->where('status', 'published')->first();
        if ($page === null) {
            return response()->view('sites::missing', ['site' => $brokerage], 404)->header('Cache-Control', 'public, max-age=60');
        }

        $response = app(PageRenderer::class)->render($request, $brokerage, $agent, $page, $page->sections, true)
            ->header('Cache-Control', 'public, max-age=60, s-maxage='.config('sites.cache_seconds').', stale-while-revalidate='.config('sites.stale_seconds'));

        return self::keepInside($response, $this->context->prefix());
    }

    /** Home search inside the agent's website (owner's request, Dec 2026). */
    public function homes(Request $request, string $slug): SymfonyResponse
    {
        return $this->inside($request, $slug, '/homes', fn (): SymfonyResponse => app(IdxController::class)->search($request));
    }

    /** A home's page inside the agent's website. */
    public function home(Request $request, string $slug, string $listing, ?string $words = null): SymfonyResponse
    {
        return $this->inside($request, $slug, '/homes/'.$listing.($words !== null ? '/'.$words : ''), fn (): SymfonyResponse => app(IdxController::class)->listing($request, $listing, $words));
    }

    /** "What is my home worth?" inside the agent's website: the request is theirs. */
    public function homeValue(Request $request, string $slug): SymfonyResponse
    {
        return $this->inside($request, $slug, '/home-value', fn (): SymfonyResponse => app(ValuationController::class)->show($request));
    }

    /** An area page (homes for sale and prices in a city or ZIP) inside the agent's website. */
    public function market(Request $request, string $slug, string $place): SymfonyResponse
    {
        return $this->inside($request, $slug, '/market/'.$place, fn (): SymfonyResponse => app()->call([app(IdxController::class), 'market'], ['request' => $request, 'place' => $place]));
    }

    /** Dec 2026: "Refer a friend to {agent}", inside the agent's website (only agents with a seat). */
    public function referFriend(Request $request, string $slug): SymfonyResponse
    {
        return $this->inside($request, $slug, '/agents/'.$slug, fn (Site $agent): SymfonyResponse => app(ReferAFriendController::class)->show($request, $agent));
    }

    /** Dec 2026 (owner's request): the agent's digital business card, made for a phone. */
    public function card(Request $request, string $slug): SymfonyResponse
    {
        return $this->inside($request, $slug, '/agents/'.$slug, fn (Site $agent): SymfonyResponse => app(BusinessCardController::class)->show($request, $agent));
    }

    /** "Save my contact" on the card: the agent's details as a contact file. */
    public function cardFile(Request $request, string $slug): SymfonyResponse
    {
        return $this->inside($request, $slug, '/agents/'.$slug, fn (Site $agent): SymfonyResponse => app(BusinessCardController::class)->file($agent, $request->getSchemeAndHttpHost()));
    }

    /** Dec 2026: the agent's blog on their website. */
    public function blog(Request $request, string $slug): SymfonyResponse
    {
        return $this->inside($request, $slug, '/blog', fn (Site $agent): SymfonyResponse => app(BlogController::class)->agentListing($request, $agent), true);
    }

    public function blogCategory(Request $request, string $slug, string $category): SymfonyResponse
    {
        return $this->inside($request, $slug, '/blog', fn (Site $agent): SymfonyResponse => app(BlogController::class)->agentListing($request, $agent, $category), true);
    }

    public function blogPost(Request $request, string $slug, string $post): SymfonyResponse
    {
        return $this->inside($request, $slug, '/blog', fn (Site $agent): SymfonyResponse => app(BlogController::class)->agentShow($request, $agent, $post), true);
    }

    /**
     * Shows a brokerage page (home search, a home, home value, an area) inside a live agent's website: their header,
     * menu and Call button stay, and the page's links stay inside their website. Anyone else (no such agent, not live,
     * no seat) is sent to the brokerage's own page.
     *
     * @param  \Closure(Site): SymfonyResponse  $render
     */
    private function inside(Request $request, string $slug, string $path, \Closure $render, bool $blog = false): SymfonyResponse
    {
        $agent = Site::query()->where('kind', 'agent')->where('slug', $slug)->where('status', 'live')->first();
        $owner = $agent !== null ? User::query()->find($agent->user_id) : null;
        if ($agent === null || ! $this->active($agent) || ! $owner instanceof User
            || (app()->bound('core.agent_has_seat') && ! (app('core.agent_has_seat'))($owner))) {
            $query = $request->getQueryString();

            return redirect($path.($query !== null ? '?'.$query : ''), 302)->header('Cache-Control', 'public, max-age=60');
        }
        $this->context->enterAgent($agent, '/agents/'.$agent->slug);

        return self::keepInside($render($agent), $this->context->prefix(), $blog);
    }

    /**
     * Keeps a visitor inside the agent's website: links (and redirects) to home search, home pages, home value and area
     * pages get the agent's address in front. Full addresses (canonical links, other websites) are left alone, so search
     * engines still see the brokerage's page as the original.
     *
     * @template T of SymfonyResponse
     *
     * @param  T  $response
     * @return T
     */
    public static function keepInside(SymfonyResponse $response, string $prefix, bool $blog = false): SymfonyResponse
    {
        if ($prefix === '') {
            return $response;
        }
        if ($response instanceof RedirectResponse) {
            $to = $response->getTargetUrl();
            $path = (string) parse_url($to, PHP_URL_PATH);
            if (preg_match('#^/(homes|home-value|market/)#', $path) === 1) {
                $response->setTargetUrl(str_replace($path, $prefix.$path, $to));
            }

            return $response;
        }
        $content = $response->getContent();
        if (is_string($content) && str_contains((string) $response->headers->get('Content-Type', 'text/html'), 'html')) {
            // On the agent's blog its own links (posts, categories) stay inside too; the brokerage's feed stays the brokerage's.
            $paths = $blog ? 'homes|home-value|market/|blog(?!/feed\.xml)' : 'homes|home-value|market/';
            $response->setContent((string) preg_replace('#((?:href|action)=")(/(?:'.$paths.')[^"]*)#', '$1'.$prefix.'$2', $content));
        }

        return $response;
    }

    /**
     * B3: a professional page for an agent the state lists under the brokerage who hasn't joined RightAlly yet, built
     * from the public record and the brokerage's details. Enquiries go to the broker. "Are you {name}?" leads the agent
     * to join, showing how many people asked about them.
     *
     * Grace period (Dec 2026): also the page of a joined agent whose grace period ended without a seat ($lapsed).
     *
     * @param  array{slug: string, name: string, first_name: string, number: string, state: string, sample?: bool}  $firm
     * @param  list<string>  $mlsIds
     */
    private function unjoined(Request $request, Site $brokerage, array $firm, bool $lapsed = false, array $mlsIds = []): Response
    {
        // Their homes for sale, at the bottom of the page: by their MLS ID once known; otherwise listings under their name
        // at this brokerage's office.
        $office = (string) (collect(explode(' ', $brokerage->displayName()))->first(fn (string $w): bool => mb_strlen($w) >= 4) ?? '');
        $listings = app(ListingSearch::class)->search($this->tenants->id(), $mlsIds !== [] ? ['agent_mls_id' => $mlsIds[0], 'per_page' => 12]
            : ['agent_name' => $firm['name'], 'office_name' => $office !== '' ? $office : null, 'per_page' => 12])['results'];
        $base = rtrim($request->getSchemeAndHttpHost(), '/');
        $path = '/agents/'.$firm['slug'];
        $claim = $request->query('claim') === '1';
        // Dec 2026: proved by license number and an emailed code (Claim this page): "Join" opens the join form filled in.
        $proof = $claim && ! $lapsed && is_string($request->query('v')) ? ClaimProof::read((string) $request->query('v'), $firm['slug']) : null;
        $person = ['@type' => 'RealEstateAgent', 'name' => $firm['name'], 'url' => $base.$path, 'parentOrganization' => ['@id' => $base.'/#organization']];

        return response()->view('sites::agents.unjoined', [
            'site' => $brokerage, 'current' => $path, 'agent' => $firm, 'claim' => $claim, 'lapsed' => $lapsed, 'listings' => $listings,
            // Joined but without a seat: "make this page yours" is choosing a plan in their back office.
            'claimUrl' => $lapsed ? 'https://'.Host::platformHostFor((string) $this->tenants->current()->slug).'/plans'
                : ($proof !== null ? 'https://'.Host::platformHostFor((string) $this->tenants->current()->slug).'/join?claim='.urlencode((string) $request->query('v')) : '/join-us'),
            'asked' => $claim ? AgentLeads::since($path, now()->subDays(30)) : 0,
            'area' => (string) ($brokerage->info['area'] ?? ''), 'brokerageName' => $brokerage->displayName(),
            'phone' => (string) ($brokerage->info['phone'] ?? ''),
            'seo' => Seo::build($brokerage, $request->getSchemeAndHttpHost(), $path, $firm['name'].', Real Estate Agent | '.$brokerage->displayName(),
                (($firm['sample'] ?? false) ? 'An example agent profile at ' : $firm['name'].' is a licensed real estate agent with ').$brokerage->displayName().(($brokerage->info['area'] ?? '') !== '' ? ' in '.$brokerage->info['area'] : '').'. Buying or selling? Get in touch.',
                null, ! $claim, [['Agents', '/agents'], [$firm['name'], $path]], [], [$person]),
            'chrome' => Chrome::for($brokerage, $this->tenants->id()),
        ] + SiteController::form($request))->header('Cache-Control', $claim ? 'no-store' : 'public, max-age=60, s-maxage=300');
    }

    /**
     * Dec 2026: "Are you {name}? Claim this page". An agent who hasn't joined proves it is them with the license number on
     * the state's record and a code emailed to them; then they see what they're missing and join with the form filled in.
     * A joined agent without a plan just signs in and chooses one.
     */
    public function claim(Request $request, string $slug): Response
    {
        [$brokerage, $firm, $lapsed] = $this->claimTarget($slug);
        $email = null;
        if (is_string($request->query('e'))) {
            try {
                $email = Crypt::decryptString((string) $request->query('e'));
            } catch (\Throwable) {
                $email = null;
            }
        }

        return response()->view('sites::agents.claim', ['site' => $brokerage, 'current' => '/agents/'.$slug.'/claim', 'agent' => $firm, 'lapsed' => $lapsed,
            'email' => $email, 'e' => $request->query('e'), 'plansUrl' => 'https://'.Host::platformHostFor((string) $this->tenants->current()->slug).'/plans',
            'seo' => Seo::build($brokerage, $request->getSchemeAndHttpHost(), '/agents/'.$slug.'/claim', 'Claim your page | '.$brokerage->displayName(), 'Claim your agent page.', null, false),
            'chrome' => Chrome::for($brokerage, $this->tenants->id())] + SiteController::form($request))->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
    }

    /** Step 1: the license number must match the state's record; then a code goes to the email they give. */
    public function claimStart(Request $request, SignIn $signIn): RedirectResponse
    {
        $slug = (string) $request->input('slug', '');
        abort_unless(preg_match('/^[a-z0-9-]{1,80}$/', $slug) === 1, 404);
        [$brokerage, $firm, $lapsed] = $this->claimTarget($slug);
        $back = $request->getSchemeAndHttpHost().'/agents/'.$slug.'/claim';
        if ($lapsed || trim((string) $request->input('website', '')) !== '' || ! RateLimiter::attempt('site-claim:'.$request->ip(), 10, fn (): bool => true, 3600)) {
            return redirect($back, 303);
        }
        $digits = fn (string $v): string => (string) preg_replace('/\D/', '', $v);
        $typed = $digits((string) $request->input('licence', ''));
        if ($firm['number'] === '' || $typed === '' || ltrim($typed, '0') !== ltrim($digits($firm['number']), '0')) {
            return FormNotice::back($back, "That license number doesn't match {$firm['name']}'s license on the state's record.", '', $request->all());
        }
        $email = mb_strtolower(trim((string) $request->input('email', '')));
        if (! $signIn->start($brokerage, $email, (string) $request->ip())) {
            return FormNotice::back($back, 'Enter your email address. If you asked for several codes, wait 15 minutes.', '', $request->all());
        }

        return redirect($back.'?e='.urlencode(Crypt::encryptString($email)), 303);
    }

    /** Step 2: the emailed code. Then the claim view, with a proof the join form trusts for 24 hours. */
    public function claimVerify(Request $request, SignIn $signIn): RedirectResponse
    {
        $slug = (string) $request->input('slug', '');
        abort_unless(preg_match('/^[a-z0-9-]{1,80}$/', $slug) === 1, 404);
        [, $firm] = $this->claimTarget($slug);
        try {
            $email = Crypt::decryptString((string) $request->input('e', ''));
        } catch (\Throwable) {
            return redirect($request->getSchemeAndHttpHost().'/agents/'.$slug.'/claim', 303);
        }
        if (! $signIn->verify($email, (string) $request->input('code', ''))) {
            return FormNotice::back($request->getSchemeAndHttpHost().'/agents/'.$slug.'/claim?e='.urlencode((string) $request->input('e')), 'That code is not right or has expired. Ask for a new one.');
        }
        $proof = ClaimProof::make($firm, $email);

        return redirect($request->getSchemeAndHttpHost().'/agents/'.$slug.'?claim=1&v='.urlencode($proof), 303);
    }

    /**
     * The page being claimed: an agent the state lists who hasn't joined, or a joined agent without a seat.
     *
     * @return array{0: Site, 1: array{slug: string, name: string, first_name: string, number: string, state: string}, 2: bool}
     */
    private function claimTarget(string $slug): array
    {
        $brokerage = Site::query()->where('kind', 'brokerage')->where('status', 'live')->first() ?? abort(404);
        $agent = Site::query()->where('kind', 'agent')->where('slug', $slug)->where('status', 'live')->first();
        if ($agent === null) {
            $firm = app(FirmAgents::class)->find($slug) ?? abort(404);
            abort_if((bool) ($firm['sample'] ?? false), 404);

            return [$brokerage, $firm, false];
        }
        $owner = User::query()->find($agent->user_id);
        abort_unless($owner instanceof User && app()->bound('core.agent_has_seat') && ! (app('core.agent_has_seat'))($owner), 404);

        return [$brokerage, ['slug' => $slug, 'name' => $owner->name, 'first_name' => (string) $owner->first_name, 'number' => '', 'state' => ''], true];
    }

    /**
     * Live agent websites of active agents (when the brokerage allows agent websites).
     *
     * @return list<Site>
     */
    public function live(): array
    {
        if (! AgentSites::rules()['enabled']) {
            return [];
        }
        $sites = Site::query()->where('kind', 'agent')->where('status', 'live')->orderBy('slug')->limit(500)->get();
        $active = User::query()->whereIn('id', $sites->pluck('user_id')->filter())->get()->filter(fn (User $u): bool => $u->isActive())->keyBy('id');

        return array_values($sites->filter(fn (Site $s): bool => $s->user_id !== null && $active->has($s->user_id))->all());
    }

    private function active(Site $agent): bool
    {
        $user = $agent->user_id !== null ? User::query()->find($agent->user_id) : null;

        return AgentSites::rules()['enabled'] && $user instanceof User && $user->isActive();
    }

    private function brokerage(): Site|Response
    {
        $site = Site::query()->where('kind', 'brokerage')->first();
        if ($site === null) {
            return response()->view('sites::missing', ['site' => null], 404);
        }
        if ($site->status !== 'live') {
            return response()->view('sites::coming-soon', ['site' => $site], 200)->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
        }

        return $site;
    }
}
