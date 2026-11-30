<?php

declare(strict_types=1);

namespace Modules\Sites\Content;

use Illuminate\Support\Facades\Cache;
use Modules\Core\Tenancy\TenantContext;
use Modules\Roster\Brokerage\BrokerageLicences;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SitePage;
use Modules\Sites\Support\Designs;

/**
 * LV3: what a brokerage's public website shows, decided by its licences (owner's decision, November 2026), for the
 * request being served:
 * - full: the website as built;
 * - landing: no active licence yet, but one is being checked: the website shows as a landing page about the brokerage
 *   (Home, About, Contact; the brokerage's colours and details) in the landing design nearest to its own, and no home
 *   search, listings or market pages. The brokerage's own pages without listings (Join us, its blog) stay;
 * - closed: every licence is expired, inactive, suspended or not found: the "coming soon" page, everywhere.
 * Only for the public website (the back office never changes), and worked out once per request.
 */
final class LicenceView
{
    /** The landing design nearest to each full design. */
    public const NEAREST = ['aurum' => 'signature', 'ember' => 'signature', 'estate' => 'signature', 'heritage' => 'legacy', 'villa' => 'legacy',
        'hearth' => 'legacy', 'coastal' => 'shoreline', 'meadow' => 'shoreline', 'summit' => 'shoreline', 'mesa' => 'shoreline',
        'nordic' => 'studio', 'loft' => 'studio', 'metro' => 'studio', 'atrium' => 'studio', 'modern' => 'advisor'];

    private string $mode = BrokerageLicences::FULL;

    private ?string $design = null;

    private bool $serving = false;

    public function __construct(private readonly TenantContext $tenants) {}

    /** Called when the public website starts serving a request. */
    public function begin(): void
    {
        $this->serving = true;
        $this->design = null;
        $this->mode = class_exists(BrokerageLicences::class)
            ? (string) Cache::remember('sites:licence-mode:'.$this->tenants->id(), 300, fn (): string => app(BrokerageLicences::class)->siteMode())
            : BrokerageLicences::FULL;
    }

    public function reset(): void
    {
        $this->serving = false;
        $this->mode = BrokerageLicences::FULL;
        $this->design = null;
    }

    /** Forget the saved answer, after a licence changes. */
    public static function forget(int $tenantId): void
    {
        Cache::forget('sites:licence-mode:'.$tenantId);
    }

    public function closed(): bool
    {
        return $this->mode === BrokerageLicences::CLOSED;
    }

    /** The website is being shown as a landing page in place of its own design. */
    public function landing(): bool
    {
        return $this->design !== null;
    }

    /** When the brokerage's website is loaded: a full design shows as its nearest landing design. */
    public function apply(Site $site): void
    {
        if (! $this->serving || $site->kind !== 'brokerage') {
            return;
        }
        // LV3: the broker switched a full website to a landing page design (no licence yet): its own home page still
        // has home search, so the landing design's pages are shown. Switching back brings its own pages back.
        if (Designs::isLanding($site->template)) {
            $this->design = self::builtFull($site) ? (string) $site->template : null;

            return;
        }
        if ($this->mode === BrokerageLicences::LANDING) {
            $this->design = self::NEAREST[(string) $site->template] ?? (Designs::landing()[0] ?? null);
            $site->setAttribute('template', $this->design);
        }
    }

    /** Whether the website's own home page was built for a full website (it has home search or listings). */
    private static function builtFull(Site $site): bool
    {
        $home = SitePage::query()->where('site_id', $site->id)->where('path', '/')->value('sections');
        $sections = is_string($home) ? json_decode($home, true) : $home;

        return collect(is_array($sections) ? $sections : [])->contains(fn ($s): bool => is_array($s) && self::listingSection($s));
    }

    /** @param  array<string, mixed>  $s */
    private static function listingSection(array $s): bool
    {
        return in_array($s['type'] ?? '', ['listings', 'neighbourhoods', 'search', 'map', 'market'], true) || (bool) ($s['props']['search'] ?? false);
    }

    /**
     * The landing pages for this website (with its own name, area and details).
     *
     * @return list<array{path: string, title: string, in_menu: bool, meta: string, sections: list<array<string, mixed>>}>
     */
    public function landingPages(Site $site): array
    {
        return $this->design !== null ? StarterSite::landingPages((array) $site->info, $this->design) : [];
    }

    /**
     * The page at this path while shown as a landing page: a landing page, or the brokerage's own page when it has no
     * listings on it; null otherwise.
     */
    public function page(Site $site, string $path): ?SitePage
    {
        foreach ($this->landingPages($site) as $p) {
            if ($p['path'] === $path) {
                return (new SitePage)->forceFill(['site_id' => $site->id, 'path' => $p['path'], 'title' => $p['title'], 'meta_description' => $p['meta'],
                    'sections' => $p['sections'], 'status' => 'published', 'in_menu' => $p['in_menu']]);
            }
        }
        $own = SitePage::query()->where('site_id', $site->id)->where('path', $path)->where('status', 'published')->first();
        $listings = $own !== null && collect((array) $own->sections)->contains(fn (array $s): bool => self::listingSection($s));

        return $listings ? null : $own;
    }
}
