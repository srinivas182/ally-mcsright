{{--
    B3: what the brokerage's own agents could bring in. The agents the state's records list under the brokerage, at
    the typical RightAlly seat (the middle seat price on the pricing page) and the share HQ sets, against the package
    price (the chosen package, or the lowest one before choosing). An estimate, said so. Shown only when the share covers
    at least half the package. Params: $firmValue, $packages,
    $chosen (package ulid or null).
--}}
@if (! empty($firmValue))
    @php
        $usd = fn (int $c) => '$'.number_format((int) round($c / 100));
        $pkg = collect($packages ?? [])->firstWhere('ulid', $chosen ?? null) ?? collect($packages ?? [])->sortBy('monthly_cents')->first();
        $price = $pkg !== null ? (int) $pkg->monthly_cents : null;
        $net = $price !== null ? $firmValue['share_cents'] - $price : null;
    @endphp
    {{-- Dec 2026: hidden when a few agents' share would cover less than half the package (FirmValue::MIN_COVER). --}}
    @if (\Modules\Billing\Signup\FirmValue::worthShowing($firmValue, $price))
    {{-- Owner's request (Dec 2026): the value at a glance: agents under the firm, what they bring in, against the package. --}}
    <section class="card firm-value" role="status" aria-labelledby="fv-title">
        <h3 class="fv-title" id="fv-title">Your agents can pay for RightAlly</h3>
        <div class="fv-tiles">
            <div class="fv-tile">
                <p class="fv-num">{{ number_format($firmValue['agents']) }}</p>
                <p class="fv-label">active {{ $firmValue['agents'] === 1 ? 'agent' : 'agents' }} licensed under your brokerage in the {{ $firmValue['state'] }} state records</p>
            </div>
            <div class="fv-tile">
                <p class="fv-num">{{ $usd($firmValue['share_cents']) }}<span>/mo</span></p>
                <p class="fv-label">to you if they all join: {{ $firmValue['percent'] }}% of each agent's seat (typically {{ $usd($firmValue['median_cents']) }} a month), paid by RightAlly</p>
            </div>
            @if ($price !== null)
                <div class="fv-tile">
                    <p class="fv-num">{{ $usd($price) }}<span>/mo</span></p>
                    <p class="fv-label">your {{ $pkg->name }} package</p>
                </div>
            @endif
        </div>
        @if ($price !== null)
            @if ($net >= 0)
                <p class="fv-result fv-good"><strong>RightAlly costs you nothing{{ $net > 0 ? ', and earns you about '.$usd($net).' a month' : '' }}.</strong> Your agents' seats cover your package.</p>
            @else
                <p class="fv-result">Your agents' seats cover <strong>{{ $usd($firmValue['share_cents']) }}</strong> of your {{ $usd($price) }} a month package. You pay about {{ $usd(-$net) }} a month.</p>
            @endif
        @endif
        <p class="muted small">An estimate from the state's public records and today's seat prices: depending on the seats your agents choose, your share is {{ $usd($firmValue['low_cents']) }} to {{ $usd($firmValue['high_cents']) }} a month. You owe nothing for agents who don't join: they keep a page on your website, and their enquiries come to you, but they can't use the back office until they choose a seat. Your share is paid once their payments come in.</p>
    </section>
    @endif
@endif
