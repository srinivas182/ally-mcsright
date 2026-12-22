<?php

declare(strict_types=1);

namespace Modules\Sites\Support;

use Modules\Core\Tenancy\TenantContext;
use Modules\Sites\Models\Site;

/**
 * QA 22 Dec (Lakshmi B141): notices a state's real estate commission requires on every brokerage website.
 *
 * Texas (TREC rules 531.18 and 531.20): two links, labelled exactly as TREC words them, in a readily noticeable
 * place on the home page. RightAlly puts them in the footer of every page (brokerage and agent websites):
 *
 * - "Texas Real Estate Commission Information About Brokerage Services" goes to the brokerage's own completed IABS
 *   form (uploaded or linked in Settings › Website). Until the broker adds it, the link goes to TREC's IABS page and
 *   the office shows a warning, because only the broker can fill in the form.
 * - "Texas Real Estate Commission Consumer Protection Notice" goes to TREC's own notice, which TREC allows.
 */
final class StateNotices
{
    public const TREC_IABS = 'https://www.trec.texas.gov/forms/information-about-brokerage-services';

    public const TREC_CPN = 'https://www.trec.texas.gov/forms/consumer-protection-notice';

    /**
     * @return list<array{label: string, url: string}>
     */
    public static function for(Site $site): array
    {
        if (! self::texas($site)) {
            return [];
        }
        $own = (string) ($site->settings['iabs_url'] ?? '');

        return [
            ['label' => 'Texas Real Estate Commission Information About Brokerage Services', 'url' => str_starts_with($own, 'https://') || str_starts_with($own, '/') ? $own : self::TREC_IABS],
            ['label' => 'Texas Real Estate Commission Consumer Protection Notice', 'url' => self::TREC_CPN],
        ];
    }

    /** Texas brokerage: the tenant's home state, or the state on the website's details. */
    public static function texas(Site $site): bool
    {
        $state = strtoupper((string) (app(TenantContext::class)->current()->state_code ?? ''));
        if ($state === '') {
            $state = strtoupper((string) ($site->info['state'] ?? ''));
        }

        return $state === 'TX';
    }

    /** The office warning while a Texas website still points at TREC's blank IABS form. */
    public static function missing(?Site $site): ?string
    {
        if ($site === null || ! self::texas($site) || (string) ($site->settings['iabs_url'] ?? '') !== '') {
            return null;
        }

        return 'Texas law (TREC) asks every brokerage website to link to your own completed Information About Brokerage Services form. '
            .'Upload it here. Until you do, the link on your website goes to TREC\'s blank form.';
    }
}
