<?php

declare(strict_types=1);

namespace Modules\Sites\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Host;
use Modules\Core\Tenancy\TenantContext;
use Modules\Sites\Agents\AgentLeads;
use Modules\Sites\Agents\FirmAgents;
use Modules\Sites\AgentSites;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SitePage;
use Modules\Sites\Rendering\Chrome;
use Modules\Sites\Rendering\PageRenderer;
use Modules\Sites\Rendering\Seo;
use Modules\Sites\Rendering\SiteContext;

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
            $all[] = ['name' => $f['name'], 'first_name' => $f['first_name'], 'tagline' => 'Real estate agent', 'bio' => '', 'phone' => '', 'email' => '', 'areas' => [],
                'languages' => [], 'photo' => null, 'licence' => ['state' => $f['state'], 'number' => $f['number']], 'mls_ids' => [], 'slug' => $f['slug'], 'joined' => false];
        }
        $languages = array_values(array_unique(array_merge(...array_map(fn (array $a): array => $a['languages'], $all))));
        sort($languages);
        $agents = array_values(array_filter($all, fn (array $a): bool => ($q === '' || str_contains(mb_strtolower($a['name'].' '.implode(' ', $a['areas'])), $q))
            && ($language === '' || in_array($language, $a['languages'], true))));
        $base = rtrim($request->getSchemeAndHttpHost(), '/');
        $list = ['@type' => 'ItemList', 'name' => 'Agents at '.$brokerage->displayName(), 'itemListElement' => array_map(fn (array $a, int $i): array => ['@type' => 'ListItem',
            'position' => $i + 1, 'item' => array_filter(['@type' => 'RealEstateAgent', 'name' => $a['name'], 'url' => $base.'/agents/'.$a['slug'], 'image' => $a['photo'],
                'parentOrganization' => ['@id' => $base.'/#organization']])], $agents, array_keys($agents))];

        return response()->view('sites::agents.directory', [
            'site' => $brokerage, 'current' => '/agents', 'agents' => $agents, 'languages' => $languages, 'q' => $q, 'language' => $language,
            'seo' => Seo::build($brokerage, $request->getSchemeAndHttpHost(), '/agents', 'Our agents | '.(string) ($brokerage->seo['title_suffix'] ?? $brokerage->displayName()),
                'Meet the real estate agents of '.$brokerage->displayName().': local experts for buying and selling'.(($brokerage->info['area'] ?? '') !== '' ? ' in '.$brokerage->info['area'] : '').'.',
                null, $q === '' && $language === '' && $agents !== [], [['Agents', '/agents']], [], [$list]),
            'chrome' => Chrome::for($brokerage, $this->tenants->id()),
        ])->header('Cache-Control', 'public, max-age=60, s-maxage=300');
    }

    public function show(Request $request, string $slug, ?string $path = null): Response
    {
        $brokerage = $this->brokerage();
        if (! $brokerage instanceof Site) {
            return $brokerage;
        }
        $agent = Site::query()->where('kind', 'agent')->where('slug', $slug)->where('status', 'live')->first();
        if ($agent === null && ($path === null || trim($path, '/') === '') && ($firm = app(FirmAgents::class)->find($slug)) !== null) {
            return $this->unjoined($request, $brokerage, $firm);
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
                'number' => (string) ($licence->number ?? ''), 'state' => (string) ($licence->state_code ?? '')], true);
        }
        $this->context->enterAgent($agent, '/agents/'.$agent->slug);
        $page = SitePage::query()->where('site_id', $agent->id)->where('path', '/'.trim((string) $path, '/'))->where('status', 'published')->first();
        if ($page === null) {
            return response()->view('sites::missing', ['site' => $brokerage], 404)->header('Cache-Control', 'public, max-age=60');
        }

        return app(PageRenderer::class)->render($request, $brokerage, $agent, $page, $page->sections, true)
            ->header('Cache-Control', 'public, max-age=60, s-maxage='.config('sites.cache_seconds').', stale-while-revalidate='.config('sites.stale_seconds'));
    }

    /**
     * B3: a professional page for an agent the state lists under the brokerage who hasn't joined RightAlly yet, built
     * from the public record and the brokerage's details. Enquiries go to the broker. "Are you {name}?" leads the agent
     * to join, showing how many people asked about them.
     *
     * Grace period (Dec 2026): also the page of a joined agent whose grace period ended without a seat ($lapsed).
     *
     * @param  array{slug: string, name: string, first_name: string, number: string, state: string}  $firm
     */
    private function unjoined(Request $request, Site $brokerage, array $firm, bool $lapsed = false): Response
    {
        $base = rtrim($request->getSchemeAndHttpHost(), '/');
        $path = '/agents/'.$firm['slug'];
        $claim = $request->query('claim') === '1';
        $person = ['@type' => 'RealEstateAgent', 'name' => $firm['name'], 'url' => $base.$path, 'parentOrganization' => ['@id' => $base.'/#organization']];

        return response()->view('sites::agents.unjoined', [
            'site' => $brokerage, 'current' => $path, 'agent' => $firm, 'claim' => $claim, 'lapsed' => $lapsed,
            // Joined but without a seat: "make this page yours" is choosing a plan in their back office.
            'claimUrl' => $lapsed ? 'https://'.Host::platformHostFor((string) $this->tenants->current()->slug).'/plans' : '/join-us',
            'asked' => $claim ? AgentLeads::since($path, now()->subDays(30)) : 0,
            'area' => (string) ($brokerage->info['area'] ?? ''), 'brokerageName' => $brokerage->displayName(),
            'phone' => (string) ($brokerage->info['phone'] ?? ''),
            'seo' => Seo::build($brokerage, $request->getSchemeAndHttpHost(), $path, $firm['name'].', Real Estate Agent | '.$brokerage->displayName(),
                $firm['name'].' is a licensed real estate agent with '.$brokerage->displayName().(($brokerage->info['area'] ?? '') !== '' ? ' in '.$brokerage->info['area'] : '').'. Buying or selling? Get in touch.',
                null, ! $claim, [['Agents', '/agents'], [$firm['name'], $path]], [], [$person]),
            'chrome' => Chrome::for($brokerage, $this->tenants->id()),
        ] + SiteController::form($request))->header('Cache-Control', $claim ? 'no-store' : 'public, max-age=60, s-maxage=300');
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
