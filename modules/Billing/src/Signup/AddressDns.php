<?php

declare(strict_types=1);

namespace Modules\Billing\Signup;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Whether a brokerage address already has its own DNS record somewhere else. Every brokerage address reaches RightAlly
 * through the platform domain's wildcard record; a name with a record of its own (an old site, another project) goes
 * elsewhere, so the website on it would not load. Compared with a made-up name under the same domain: different
 * answers mean the name has its own record. Asked once per name every ten minutes; no answer at all is not a problem.
 */
class AddressDns
{
    public function hasOwnRecord(string $host): bool
    {
        $domain = substr($host, (int) strpos($host, '.') + 1);
        if (! (bool) config('billing.signup_dns_check', true) || $domain === '' || ! str_contains($domain, '.')) {
            return false;
        }

        return (bool) Cache::remember('signup-dns:'.$host, 600, function () use ($host, $domain): bool {
            $own = $this->addresses($host);
            if ($own === []) {
                return false;
            }
            $wildcard = $this->addresses('ra-check-'.Str::lower(Str::random(12)).'.'.$domain);

            return $wildcard !== [] && array_intersect($own, $wildcard) === [];
        });
    }

    /** @return list<string> */
    protected function addresses(string $host): array
    {
        $records = @dns_get_record($host, DNS_A);
        $ips = is_array($records) ? array_map(fn (array $r): string => (string) ($r['ip'] ?? ''), $records) : [];
        sort($ips);

        return array_values(array_filter($ips));
    }
}
