<?php

declare(strict_types=1);

namespace Modules\Sites\Visitors;

use Carbon\CarbonImmutable;
use Modules\Sites\Models\SiteEvent;
use Modules\Sites\Models\SiteVisitor;

/**
 * Dec 2026: the website's part of "May sell soon" (Crm\Leads\LikelyToSell): known people who checked their home's
 * value in the last 90 days, or have looked at many homes for sale in the last 30 (often a move: buying the next home
 * means selling this one). Only visitors linked to a contact, and only browsing they allowed (Global Privacy Control
 * visitors are never tracked).
 */
final class SellerSignals
{
    /** Homes looked at in 30 days before browsing counts. */
    public const BROWSING = 5;

    /**
     * @param  list<int>|null  $contactIds  null: any of this brokerage's contacts
     * @return array<int, list<string>> contact id => reasons
     */
    public static function for(?array $contactIds, ?CarbonImmutable $since = null): array
    {
        if ($contactIds === []) {
            return [];
        }
        $now = CarbonImmutable::now();
        $visitors = SiteVisitor::query()->whereNotNull('contact_id')->whereNull('merged_into')
            ->when($contactIds !== null, fn ($q) => $q->whereIn('contact_id', $contactIds))->pluck('contact_id', 'id');
        if ($visitors->isEmpty()) {
            return [];
        }
        $out = [];
        $valuations = SiteEvent::query()->whereIn('visitor_id', $visitors->keys())->where('type', 'valuation')
            ->where('created_at', '>=', $since ?? $now->subDays(90))->selectRaw('visitor_id, max(created_at) as last')->groupBy('visitor_id')->get();
        foreach ($valuations as $v) {
            $out[(int) $visitors[$v->visitor_id]][] = 'Checked their home\'s value on '.CarbonImmutable::parse((string) $v->getAttribute('last'))->format('M j');
        }
        $browsing = SiteEvent::query()->whereIn('visitor_id', $visitors->keys())->where('type', 'listing')
            ->where('created_at', '>=', $since ?? $now->subDays(30))->selectRaw('visitor_id, count(*) as n')->groupBy('visitor_id')->havingRaw('count(*) >= ?', [self::BROWSING])->get();
        foreach ($browsing as $b) {
            $out[(int) $visitors[$b->visitor_id]][] = 'Looked at '.(int) $b->getAttribute('n').' homes for sale lately (a move often means selling too)';
        }

        return $out;
    }
}
