@extends('sites::layout')


@section('content')
<div hidden data-track="search"></div>
<main id="main" class="idx {{ $chrome['mapbox'] ? 'idx-has-map' : '' }}" data-search data-mapbox="{{ $chrome['mapbox'] ? '1' : '' }}" data-bounds="{{ $query['bounds'] ?? '' }}" data-poly="{{ $query['poly'] ?? '' }}">
    <form class="filters" action="/homes" method="get" role="search" data-filters>
        <label class="sr-only" for="f-q">City, ZIP, address, or describe the home</label>
        <input id="f-q" class="f-q" name="q" value="{{ $query['q'] ?? '' }}" placeholder="Try: 3 bed homes under $500k in Austin" enterkeyhint="search">
        {{-- QA 22 Dec (Lakshmi B150): a price from the calculator ($332,000) is one of the choices, shown and kept. --}}
        <label class="sr-only" for="f-min">Minimum price</label>
        <select id="f-min" name="min_price">
            <option value="">Min price</option>
            @foreach (collect([100000, 200000, 300000, 400000, 500000, 750000, 1000000, 1500000, 2000000, 3000000])->push(is_numeric($query['min_price'] ?? null) ? (int) $query['min_price'] : null)->filter()->unique()->sort()->values() as $v)<option value="{{ $v }}" @selected(($query['min_price'] ?? '') == $v)>{{ $v % 1000 === 0 ? '$'.($v >= 1000000 ? ($v / 1000000).'M' : ($v / 1000).'k') : '$'.number_format($v) }}</option>@endforeach
        </select>
        <label class="sr-only" for="f-max">Maximum price</label>
        <select id="f-max" name="max_price">
            <option value="">Max price</option>
            @foreach (collect([200000, 300000, 400000, 500000, 750000, 1000000, 1500000, 2000000, 3000000, 5000000, 10000000])->push(is_numeric($query['max_price'] ?? null) ? (int) $query['max_price'] : null)->filter()->unique()->sort()->values() as $v)<option value="{{ $v }}" @selected(($query['max_price'] ?? '') == $v)>{{ $v % 1000 === 0 ? '$'.($v >= 1000000 ? ($v / 1000000).'M' : ($v / 1000).'k') : '$'.number_format($v) }}</option>@endforeach
        </select>
        <label class="sr-only" for="f-beds">Bedrooms</label>
        <select id="f-beds" name="beds">
            <option value="">Beds</option>
            @foreach ([1, 2, 3, 4, 5] as $v)<option value="{{ $v }}" @selected(($query['beds'] ?? '') == $v)>{{ $v }}+ bd</option>@endforeach
        </select>
        <label class="sr-only" for="f-baths">Bathrooms</label>
        <select id="f-baths" name="baths">
            <option value="">Baths</option>
            @foreach ([1, 2, 3, 4] as $v)<option value="{{ $v }}" @selected(($query['baths'] ?? '') == $v)>{{ $v }}+ ba</option>@endforeach
        </select>
        @php($featureChoices = \Modules\Listings\Media\PhotoTags::searchable())
        @if ($featureChoices !== [])
            <label class="sr-only" for="f-has">Has</label>
            <select id="f-has" name="features">
                <option value="">Has…</option>
                @foreach ($featureChoices as $k => $label)<option value="{{ $k }}" @selected(($query['features'] ?? '') === $k)>{{ $label }}</option>@endforeach
            </select>
        @endif
        <label class="sr-only" for="f-sort">Sort</label>
        <select id="f-sort" name="sort">
            @foreach (['newest' => 'Newest', 'price_asc' => 'Price: low to high', 'price_desc' => 'Price: high to low', 'sqft_desc' => 'Largest', 'reduced' => 'Recently reduced'] as $k => $label)
                <option value="{{ $k }}" @selected(($query['sort'] ?? 'newest') === $k)>{{ $label }}</option>
            @endforeach
        </select>
        @if (! empty($query['bounds']))<input type="hidden" name="bounds" value="{{ $query['bounds'] }}">@endif
        @if (! empty($query['poly']))<input type="hidden" name="poly" value="{{ $query['poly'] }}">@endif
        <button class="btn btn-primary" type="submit">Search</button>
    </form>

    <div class="idx-split">
        <section class="idx-list" aria-labelledby="idx-heading">
            <div class="idx-head">
                <h1 id="idx-heading" data-heading>{{ $heading }}</h1>
                <button type="button" class="btn btn-ghost" data-save-search>Save search</button>
                @if ($chrome['mapbox'])<button type="button" class="btn btn-ghost map-toggle" data-map-toggle aria-pressed="false">Map</button>@endif
            </div>
            {{-- IDX10: after saving a search, an optional text when a new home matches (written consent, shown word for word). --}}
            <form class="text-alerts" data-text-alerts hidden>
                <p><strong>Want a text when a new home matches?</strong></p>
                <label>Mobile number <input type="tel" name="phone" autocomplete="tel" inputmode="tel" required maxlength="20"></label>
                <label class="check"><input type="checkbox" name="agree" value="1" required> <span>{{ \Modules\Crm\Searches\SavedSearches::TEXT_CONSENT }}</span></label>
                <button type="submit" class="btn btn-primary">Text me new homes</button>
                <p class="small" role="status" data-text-status></p>
            </form>
            @if ($heard)
                <p class="heard" role="status" data-heard lang="{{ $heard['language'] }}">
                    {{ $heard['language'] === 'es' ? 'Buscamos' : 'We searched for' }}: <strong>{{ $heard['understood'] === [] ? ($heard['language'] === 'es' ? 'todas las casas' : 'all homes') : implode(' · ', $heard['understood']) }}</strong>.
                    @if ($heard['not_filtered'] !== [])
                        {{ $heard['language'] === 'es' ? 'Aún no podemos filtrar por' : 'We can’t filter by' }} {{ implode(', ', $heard['not_filtered']) }}{{ $heard['language'] === 'es' ? ';' : ' yet;' }}
                        <a href="/contact">{{ $heard['language'] === 'es' ? 'pídale a un agente que lo busque' : 'ask an agent to find it for you' }}</a>.
                    @endif
                </p>
            @endif
            @if ($stale)<p class="notice" role="status" data-stale>Listing updates are running a little late right now. Prices and status may have changed; <a href="/contact">ask us</a> for the latest on any home.</p>@endif
            @if ($found['total'] === 0)
                <p class="lead-muted" data-empty>No homes match yet. Try a wider area or fewer filters, or <a href="/contact">ask an agent</a> to look for you.</p>
            @endif
            <ul class="cards cards-tight" data-cards aria-live="polite">@include('sites::idx.cards', ['listings' => $found['results']])</ul>
            <div data-pagination>@include('sites::idx.pagination', ['pages' => $pages])</div>
        </section>
        @if ($chrome['mapbox'])
            <section class="idx-map" aria-label="Map of homes">
                <div class="map" data-map></div>
                <div class="map-placeholder" data-map-placeholder>
                    <p data-map-note>See these homes on a map.</p>
                    <button type="button" class="btn" data-map-open>Show the map</button>
                </div>
                <div class="map-tools" data-map-tools hidden>
                    <label class="map-chip"><input type="checkbox" data-follow checked> Search as I move the map</label>
                    <button type="button" class="map-chip" data-draw>Draw an area</button>
                    <button type="button" class="map-chip" data-clear-area @if (empty($query['poly']) && empty($query['bounds'])) hidden @endif>Clear area</button>
                </div>
            </section>
        @endif
    </div>
</main>
@endsection

@push('scripts')
    <script src="/site-assets/search.js?v=4" defer></script>
@endpush
