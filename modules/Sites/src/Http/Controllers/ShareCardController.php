<?php

declare(strict_types=1);

namespace Modules\Sites\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Core\Support\TitleCase;
use Modules\Core\Tenancy\TenantContext;
use Modules\Sites\Content\ShareCard;
use Modules\Sites\Models\Site;

/** OG1: a page's share picture on a brokerage's website (its title on a card in the website's colours). */
final class ShareCardController
{
    public function __invoke(Request $request, TenantContext $tenants): Response
    {
        $title = (string) $request->query('t', '');
        $site = Site::query()->where('kind', 'brokerage')->first();
        abort_if($site === null || ! ShareCard::valid($tenants->id(), $title, (string) $request->query('s', '')), 404);
        $info = (array) $site->info;
        $brand = (array) $site->brand;
        $area = trim((string) ($info['area'] ?? '')) ?: trim((string) ($info['city'] ?? ''));
        $jpeg = ShareCard::jpeg(['name' => $site->displayName(), 'title' => TitleCase::apply(ShareCard::clean($title)),
            'topic' => 'Real estate'.($area !== '' ? ' in '.$area : ''), 'area' => trim((string) ($info['phone'] ?? '')) ?: $site->displayName(),
            'primary' => (string) ($brand['primary'] ?? ''), 'accent' => (string) ($brand['accent'] ?? '')], $tenants->id());
        if ($jpeg === null) {
            // QA1: the card could not be drawn (no Chrome, or it failed): a plain picture, never a missing one.
            return response((string) file_get_contents(public_path('og/website.jpg')), 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'public, max-age=600']);
        }

        return response($jpeg, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'public, max-age=86400, s-maxage=604800']);
    }
}
