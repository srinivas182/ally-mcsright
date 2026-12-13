<?php

declare(strict_types=1);

namespace Modules\Sites\Http\Controllers;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Core\Tenancy\TenantContext;
use Modules\Sites\Agents\BusinessCard;
use Modules\Sites\AgentSites;
use Modules\Sites\Models\Site;
use Modules\Sites\Rendering\Chrome;
use Modules\Sites\Rendering\Seo;

/** Dec 2026 (owner's request): the agent's digital business card, and the contact file it saves to a phone. */
final class BusinessCardController
{
    public function __construct(private readonly TenantContext $tenants) {}

    public function show(Request $request, Site $agent): Response
    {
        $site = Site::query()->where('kind', 'brokerage')->firstOrFail();
        $p = AgentSites::profile($agent);
        $base = $request->getSchemeAndHttpHost().'/agents/'.$agent->slug;
        $qr = (new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd)))->writeString($base.'/card');
        // The QR code is drawn in the page's own colors, without the XML header, so it sits inline.
        $qr = (string) preg_replace('/^<\?xml[^>]*>\s*/', '', $qr);
        $chrome = Chrome::for($site, $this->tenants->id());

        return response()->view('sites::agents.card', [
            'site' => $site, 'p' => $p, 'slug' => (string) $agent->slug, 'ulid' => $agent->ulid, 'base' => $base, 'qr' => $qr,
            'onBrand' => self::onBrand((string) ($chrome['brand']['primary'] ?? '#1d4ed8')),
            'tel' => preg_replace('/[^0-9+]/', '', $p['phone']) ?? '',
            'seo' => Seo::build($site, $request->getSchemeAndHttpHost(), '/agents/'.$agent->slug.'/card', $p['name'].' | '.$site->displayName(),
                trim(($p['tagline'] !== '' ? $p['tagline'].'. ' : '').'Call, text or save '.$p['first_name'].'\'s contact, real estate agent with '.$site->displayName().'.'),
                $p['photo'], false, [['Agents', '/agents'], [$p['name'], '/agents/'.$agent->slug]]),
            'chrome' => $chrome,
            ...SiteController::form($request),
        ])->header('Cache-Control', $request->query('sent') === null && $request->query('error') === null ? 'public, max-age=60, s-maxage=300' : 'no-store');
    }

    /** Dark writing on a light brand color (gold, sand), white on a dark one, so the card stays readable. */
    public static function onBrand(string $hex): string
    {
        if (preg_match('/^#?([0-9a-f]{6})$/i', trim($hex), $m) !== 1) {
            return '#ffffff';
        }
        [$r, $g, $b] = array_map(fn (string $c): float => (($v = hexdec($c) / 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4), str_split($m[1], 2));
        $l = 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;

        return 1.05 / ($l + 0.05) >= ($l + 0.05) / 0.05 ? '#ffffff' : '#16181d';
    }

    /** "Save my contact": a vCard named after the agent, which the phone offers to add to its contacts. */
    public function file(Site $agent, string $base): Response
    {
        $site = Site::query()->where('kind', 'brokerage')->firstOrFail();

        return response(BusinessCard::vcard(AgentSites::profile($agent), $site->displayName(), $base.'/agents/'.$agent->slug, $base.'/agents/'.$agent->slug.'/card',
            BusinessCard::photoJpeg($agent)), 200, [
                'Content-Type' => 'text/vcard; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="'.BusinessCard::filename($agent).'"',
                'Cache-Control' => 'public, max-age=300',
                'X-Robots-Tag' => 'noindex',
            ]);
    }
}
