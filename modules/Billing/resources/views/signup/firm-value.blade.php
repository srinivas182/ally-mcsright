{{--
    B3: what the brokerage's own agents could bring in. The agents the state's records list under the brokerage, at
    the typical RightAlly seat (the middle seat price on the pricing page) and the share HQ sets, against the package
    price (the chosen package, or the lowest one before choosing). An estimate, said so. Params: $firmValue, $packages,
    $chosen (package ulid or null).
--}}
@if (! empty($firmValue))
    @php
        $usd = fn (int $c) => '$'.number_format(intdiv($c, 100));
        $pkg = collect($packages ?? [])->firstWhere('ulid', $chosen ?? null) ?? collect($packages ?? [])->sortBy('monthly_cents')->first();
        $price = $pkg !== null ? (int) $pkg->monthly_cents : null;
        $net = $price !== null ? $firmValue['share_cents'] - $price : null;
    @endphp
    <div class="card firm-value" role="status">
        <p><strong>{{ number_format($firmValue['agents']) }} active {{ $firmValue['agents'] === 1 ? 'agent is' : 'agents are' }} licensed under your brokerage</strong> in the {{ $firmValue['state'] }} state records.</p>
        <p>Each agent who joins pays RightAlly for their own seat (typically {{ $usd($firmValue['median_cents']) }} a month), and RightAlly pays your brokerage {{ $firmValue['percent'] }}% of it.
            If all of them join, that is about <strong>{{ $usd($firmValue['share_cents']) }} a month to you</strong>.</p>
        @if ($price !== null)
            <p>
                @if ($net >= 0)
                    That covers your {{ $usd($price) }} a month {{ $pkg->name }} package{{ $net > 0 ? ', with about '.$usd($net).' a month left over' : '' }}: <strong>RightAlly costs you nothing</strong>{{ $net > 0 ? ' and earns you money' : '' }}.
                @else
                    That covers about {{ $usd($firmValue['share_cents']) }} of your {{ $usd($price) }} a month {{ $pkg->name }} package.
                @endif
            </p>
        @endif
        <p class="muted small">An estimate from the state's public records and today's seat prices (from {{ $usd($firmValue['low_cents']) }} to {{ $usd($firmValue['high_cents']) }} a month across all seat levels). You owe nothing for agents who don't join: they keep a page on your website, but can't use the back office until they choose a seat. Your share is paid once their payments come in.</p>
    </div>
@endif
