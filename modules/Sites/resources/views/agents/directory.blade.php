{{--
    The brokerage's agents (Our agents). Owner's request, Dec 2026: as professional as the leading brokerages' agent
    search, in the website's own design: a branded header with one search box, filters (area, language, sort), and a
    card per agent that opens their profile page.
--}}
@extends('sites::layout')

@php
    $initials = fn (string $name): string => mb_strtoupper(mb_substr($name, 0, 1).mb_substr((string) collect(explode(' ', $name))->filter()->last(), 0, 1));
    $area0 = (string) ($site->info['area'] ?? '');
    $filtered = $q !== '' || $language !== '' || $area !== '' || $help !== '';
@endphp

@section('content')
<main id="main">
    {{-- The landing page's own banner and search box, so the shape and colours match the design exactly. --}}
    <section class="hero dir-hero" aria-labelledby="dir-title" @if ($banner) style="--hero: url('{{ $banner }}'); --hero-sm: url('{{ $banner }}')" @endif>
        <div class="wrap hero-inner">
            <h1 id="dir-title">Our agents</h1>
            @if ($samples_only ?? false)
            <p class="lead">Our agents' pages are coming soon. Until then, the example profiles below show how they will look, and messages go to the office.</p>
            @else
            <p class="lead">{{ $total }} {{ $total === 1 ? 'agent' : 'agents' }} at {{ $site->displayName() }}{{ $area0 !== '' ? ' in '.$area0 : '' }}. Find the one who knows your neighborhood.</p>
            @endif
            <form class="hero-search" action="/agents" method="get" role="search">
                <label class="sr-only" for="a-q">Search agents by name, area or language</label>
                <input id="a-q" name="q" value="{{ $q }}" placeholder="Agent name, area or language" autocomplete="off" enterkeyhint="search">
                @if ($language !== '')<input type="hidden" name="language" value="{{ $language }}">@endif
                @if ($area !== '')<input type="hidden" name="area" value="{{ $area }}">@endif
                @if ($help !== '')<input type="hidden" name="help" value="{{ $help }}">@endif
                @if ($sort !== 'az')<input type="hidden" name="sort" value="{{ $sort }}">@endif
                <button class="btn btn-primary search-go" type="submit" aria-label="Find an agent"><svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.6-3.6"/></svg></button>
            </form>
        </div>
    </section>

    {{-- One bar of filters under the banner, applied as soon as one is chosen. --}}
    <div class="dir-bar">
        <form class="wrap dir-filters" action="/agents" method="get" aria-label="Filter agents">
            @if ($q !== '')<input type="hidden" name="q" value="{{ $q }}">@endif
            @if ($areas !== [])
                <label><span class="sr-only">Area</span>
                    <select name="area" data-autosubmit>
                        <option value="">All areas</option>
                        @foreach ($areas as $a)<option value="{{ $a }}" @selected($area === $a)>{{ $a }}</option>@endforeach
                    </select>
                </label>
            @endif
            @if ($helps !== [])
                <label><span class="sr-only">Helps with</span>
                    <select name="help" data-autosubmit>
                        <option value="">Helps with anything</option>
                        @foreach ($helps as $h)<option value="{{ $h }}" @selected($help === $h)>{{ $h }}</option>@endforeach
                    </select>
                </label>
            @endif
            @if ($languages !== [])
                <label><span class="sr-only">Language</span>
                    <select name="language" data-autosubmit>
                        <option value="">Any language</option>
                        @foreach ($languages as $l)<option value="{{ $l }}" @selected($language === $l)>{{ $l }}</option>@endforeach
                    </select>
                </label>
            @endif
            <label><span class="sr-only">Sort</span>
                <select name="sort" data-autosubmit>
                    <option value="az" @selected($sort === 'az')>Sort: Name, A to Z</option>
                    <option value="za" @selected($sort === 'za')>Sort: Name, Z to A</option>
                </select>
            </label>
            <button class="btn dir-apply" type="submit">Apply</button>
            <p class="dir-count" role="status"><span><strong>{{ count($agents) }}</strong> {{ ($samples_only ?? false) ? (count($agents) === 1 ? 'example profile' : 'example profiles') : (count($agents) === 1 ? 'agent' : 'agents') }}@if ($q !== '') for &ldquo;{{ $q }}&rdquo;@endif</span>
                @if ($filtered)<a href="/agents">Clear filters</a>@endif</p>
        </form>
    </div>

    <section class="section dir-results" aria-label="Agents">
        <div class="wrap">
            @if ($agents === [])
                <div class="dir-empty">
                    {{-- QA 16 Dec (Dinakar FB-7): nothing was searched, so say why the list is empty. --}}
                    @if ($total === 0)
                        <p class="dir-empty-title">Our agents' pages are coming soon.</p>
                        <p><a href="/contact">Tell us what you need</a> and we'll match you with the right agent.</p>
                    @else
                        <p class="dir-empty-title">No agents match that search.</p>
                        <p><a href="/agents">See all our agents</a>, or <a href="/contact">tell us what you need</a> and we'll match you with the right one.</p>
                    @endif
                </div>
            @endif

            <ul class="dir-grid">
                @foreach ($agents as $a)
                    <li>
                        <a href="/agents/{{ $a['slug'] }}" class="dir-card">
                            <span class="dir-photo">
                                @if ($a['photo'])<img src="{{ $a['photo'] }}" alt="" loading="lazy" decoding="async" width="400" height="500">
                                @else<span class="dir-mono" aria-hidden="true">{{ $initials($a['name']) }}</span>@endif
                            </span>
                            <span class="dir-body">
                                <span class="dir-name">{{ $a['name'] }}</span>
                                <span class="dir-role">{{ $a['tagline'] !== '' ? $a['tagline'] : 'Real estate agent' }}</span>
                                @if ($a['areas'] !== [])<span class="dir-meta"><svg viewBox="0 0 24 24" aria-hidden="true" width="15" height="15"><path d="M12 21s-6-5.6-6-11a6 6 0 1 1 12 0c0 5.4-6 11-6 11Z" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="12" cy="10" r="2" fill="currentColor"/></svg>{{ implode(', ', array_slice($a['areas'], 0, 3)) }}</span>@endif
                                @if (($a['specialties'] ?? []) !== [])<span class="dir-meta">Helps with {{ implode(', ', array_slice($a['specialties'], 0, 3)).(count($a['specialties']) > 3 ? ' +'.(count($a['specialties']) - 3).' more' : '') }}</span>@endif
                                @if ($a['languages'] !== [] && $a['languages'] !== ['English'])<span class="dir-meta">Speaks {{ implode(', ', $a['languages']) }}</span>@endif
                                @if ($a['sample'] ?? false)<span class="dir-meta dir-note">Example profile</span>
                                @elseif (! ($a['joined'] ?? true) && ! empty($a['licence']))<span class="dir-meta">{{ $a['licence']['state'] }} license {{ $a['licence']['number'] }}</span>@endif
                                <span class="dir-more">View profile</span>
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    </section>
</main>
@endsection

@push('scripts')
<script nonce="{{ Vite::cspNonce() }}">
    // Filters apply as soon as one is chosen (the Apply button stays for keyboards and without scripts).
    document.querySelectorAll('[data-autosubmit]').forEach(function (s) { s.form.classList.add('js'); s.addEventListener('change', function () { s.form.submit(); }); });
</script>
@endpush
