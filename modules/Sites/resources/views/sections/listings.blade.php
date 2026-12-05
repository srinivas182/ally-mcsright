@if (($p['sold'] ?? false))
{{-- Owner's request (Dec 2026): "Homes I've sold" on an agent's website, as the MLS rules allow. --}}
<section class="section" id="{{ $block['id'] }}">
    <div class="wrap">
        @if ($p['title'] !== '')<h2 class="section-title">{{ $p['title'] }}</h2>@endif
        @if (! empty($block['listings']))
            <ul class="cards">@include('sites::idx.cards', ['listings' => $block['listings']])</ul>
        @else
            <div class="sold-empty">
                <p>{{ $block['agent_first'] ?? 'Our agent' }}'s recent sales will show here as they close.</p>
                <p><a class="btn btn-primary" href="#contact">Ask about homes sold near you</a></p>
            </div>
        @endif
    </div>
</section>
@elseif (! empty($block['listings']))
<section class="section" id="{{ $block['id'] }}">
    <div class="wrap">
        <div class="section-head">
            @if ($p['title'] !== '')<h2 class="section-title">{{ $p['title'] }}</h2>@endif
            <a class="link-more" href="/homes{{ ($p['q'] ?? '') !== '' ? '?q='.urlencode($p['q']) : '' }}">See all homes</a>
        </div>
        <ul class="cards">@include('sites::idx.cards', ['listings' => $block['listings']])</ul>
    </div>
</section>
@endif
