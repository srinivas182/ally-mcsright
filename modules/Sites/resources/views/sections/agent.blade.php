{{--
    AG7: the top of an agent's page, built to be shared from a phone (Instagram, Facebook, a text): their photo, name
    and brokerage, one line on what they do, the areas they know, and Call, Text and Email in reach of a thumb. On a
    phone the three stay docked at the bottom of the screen. Numbers that are not there yet are left out, never
    shown as zero; the brokerage's name and the license are always shown.
--}}
@php
    $a = $block['agent'];
    $first = $a['first_name'] !== '' ? $a['first_name'] : $a['name'];
    // Owner's request (Dec 2026): what the agent hasn't filled in falls back to the office's phone, email and social media.
    $office = $block['office'] ?? ['phone' => '', 'email' => '', 'social' => []];
    $ownTel = preg_replace('/[^0-9+]/', '', (string) $a['phone']);
    $tel = $ownTel !== '' ? $ownTel : preg_replace('/[^0-9+]/', '', (string) $office['phone']);
    $email = $a['email'] !== '' ? $a['email'] : (string) $office['email'];
    $ownSocial = ($a['social'] ?? []) !== [];
    $social = $ownSocial ? $a['social'] : $office['social'];
    $initials = mb_strtoupper(collect(explode(' ', $a['name']))->filter()->map(fn ($w) => mb_substr($w, 0, 1))->take(2)->implode(''));
    $tagline = $a['tagline'] !== '' ? $a['tagline']
        : ($a['areas'] !== [] ? 'Helping people buy and sell homes in '.collect($a['areas'])->take(3)->join(', ', ' and ').'.' : 'Helping people buy and sell homes, from the first look to the keys.');
    // Dec 2026: the last 12 months from the MLS ($1.2M, $850K), left out until there's a sale to show.
    $year = $a['year'] ?? null;
    $money = fn (int $d): string => $d >= 1_000_000 ? '$'.rtrim(rtrim(number_format($d / 1_000_000, 1), '0'), '.').'M' : '$'.number_format((int) round($d / 1000)).'K';
    $facts = array_values(array_filter([
        $year !== null && $year['sold'] > 0 ? ['value' => (string) $year['sold'], 'label' => ($year['sold'] === 1 ? 'home sold' : 'homes sold').' in the last 12 months'] : null,
        $year !== null && $year['volume'] !== null && $year['volume'] > 0 ? ['value' => $money($year['volume']), 'label' => 'in sales, last 12 months'] : null,
        $a['active'] > 0 ? ['value' => (string) $a['active'], 'label' => $a['active'] === 1 ? 'home for sale now' : 'homes for sale now'] : null,
        $a['rating'] !== null && $a['reviews'] > 0 ? ['value' => number_format($a['rating'], 1).'★', 'label' => 'from '.$a['reviews'].' client '.($a['reviews'] === 1 ? 'review' : 'reviews')] : null,
        $a['languages'] !== [] && $a['languages'] !== ['English'] ? ['value' => implode(', ', array_slice($a['languages'], 0, 3)), 'label' => 'spoken'] : null,
    ]));
    $phoneIcon = '<svg aria-hidden="true" viewBox="0 0 24 24" width="20" height="20"><path fill="currentColor" d="M6.6 10.8a15.1 15.1 0 0 0 6.6 6.6l2.2-2.2a1 1 0 0 1 1-.25 11.4 11.4 0 0 0 3.6.57 1 1 0 0 1 1 1V20a1 1 0 0 1-1 1A17 17 0 0 1 3 4a1 1 0 0 1 1-1h3.5a1 1 0 0 1 1 1c0 1.25.2 2.45.57 3.6a1 1 0 0 1-.25 1z"/></svg>';
    $textIcon = '<svg aria-hidden="true" viewBox="0 0 24 24" width="20" height="20"><path fill="currentColor" d="M4 4h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H8l-4 4V6a2 2 0 0 1 2-2zm3 6v2h2v-2H7zm4 0v2h2v-2h-2zm4 0v2h2v-2h-2z"/></svg>';
    // No photo yet: a photo of their area with their initials, rather than an empty frame.
    $place = $a['photo'] ? null : \Modules\Sites\Content\DemoPhotos::url(\Modules\Sites\Content\StarterSite::cityPhoto((array) $site->info), 'card');
    $mailIcon = '<svg aria-hidden="true" viewBox="0 0 24 24" width="20" height="20"><path fill="currentColor" d="M4 4h16a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2zm8 7 8-5H4l8 5zm0 2L4 8v10h16V8l-8 5z"/></svg>';
@endphp
<section class="agent-hero" id="{{ $block['id'] }}" aria-labelledby="{{ $block['id'] }}-name">
    <div class="wrap agent-hero-grid">
        <figure @class(['agent-portrait', 'agent-portrait-place' => ! $a['photo']])>
            @if ($a['photo'])
                <img src="{{ $a['photo'] }}" alt="{{ $a['name'] }}" width="640" height="800" fetchpriority="high">
            @else
                @if ($place)<img class="agent-place" src="{{ $place }}" alt="" width="640" height="800" fetchpriority="high">@endif
                <span class="agent-monogram" aria-hidden="true">{{ $initials }}</span>
            @endif
        </figure>
        <div class="agent-intro">
            <p class="agent-role">Real estate agent with <strong>{{ $a['brokerage'] }}</strong></p>
            <h1 class="agent-name" id="{{ $block['id'] }}-name">{{ $a['name'] }}</h1>
            <p class="agent-tagline">{{ $tagline }}</p>
            @if ($a['areas'] !== [])
                <ul class="agent-areas" aria-label="Areas {{ $first }} knows">
                    @foreach (array_slice($a['areas'], 0, 6) as $area)<li>{{ $area }}</li>@endforeach
                </ul>
            @endif
            @if (($a['specialties'] ?? []) !== [])
                <p class="agent-help-title">{{ $first }} helps with</p>
                <ul class="agent-help" aria-label="What {{ $first }} helps with">
                    @foreach ($a['specialties'] as $sp)<li>{{ $sp }}</li>@endforeach
                </ul>
            @endif
            <div class="agent-actions">
                @if ($tel !== '')
                    <a class="btn btn-primary agent-act" href="tel:{{ $tel }}">{!! $phoneIcon !!}<span>{{ $ownTel !== '' ? 'Call '.$first : 'Call the office' }}</span></a>
                    @if ($ownTel !== '')<a class="btn btn-ghost agent-act" href="sms:{{ $tel }}">{!! $textIcon !!}<span>Text</span></a>@endif
                @endif
                @if ($email !== '')
                    <a class="btn {{ $tel === '' ? 'btn-primary' : 'btn-ghost' }} agent-act" href="mailto:{{ $email }}">{!! $mailIcon !!}<span>{{ $a['email'] !== '' ? 'Email' : 'Email the office' }}</span></a>
                @endif
            </div>
            @include('sites::partials.social-row', ['links' => $social, 'label' => $ownSocial ? 'Follow '.$first : 'Follow '.$a['brokerage'],
                'who' => $ownSocial ? $a['name'] : $a['brokerage'], 'me' => $ownSocial])
            @if ($p['home_value'] || $p['search'])
                <p class="agent-more">
                    @if ($p['home_value'])<a href="/home-value">What is my home worth?</a>@endif
                    @if ($p['search'])<a href="/homes">Search homes for sale</a>@endif
                </p>
            @endif
            @if (($a['slug'] ?? '') !== '')<p class="agent-refer"><a href="/agents/{{ $a['slug'] }}/refer-a-friend">Know someone moving? Refer a friend to {{ $first }}</a> <a href="/agents/{{ $a['slug'] }}/card.vcf" download>Save {{ $first }}'s contact</a></p>@endif
            @if ($facts !== [])
                <dl class="agent-facts">
                    @foreach ($facts as $f)<div><dt>{{ $f['label'] }}</dt><dd>{{ $f['value'] }}</dd></div>@endforeach
                </dl>
            @endif
            @if ($a['licence'] !== null)
                <p class="agent-licence">{{ trim(($a['licence']['state'] ?? '').' real estate license') }} {{ $a['licence']['number'] }}</p>
            @endif
        </div>
    </div>
    @php($video = $a['video'] ?? null)
    @if ($video)
        {{-- Dec 2026: the agent's intro video, a light placeholder until pressed (privacy-enhanced player). --}}
        @php($yt = preg_match('#youtube\.com/watch\?v=([A-Za-z0-9_-]{11})#', $video, $m) === 1 ? $m[1] : null)
        @php($vimeo = $yt === null && preg_match('#vimeo\.com/(\d+)#', $video, $v) === 1 ? $v[1] : null)
        <div class="wrap narrow agent-video">
            <h2 class="agent-video-title">Meet {{ $first }}</h2>
            <div class="video" data-video="{{ $yt ? 'https://www.youtube-nocookie.com/embed/'.$yt.'?autoplay=1&rel=0' : 'https://player.vimeo.com/video/'.$vimeo.'?autoplay=1&dnt=1' }}"
                 @if ($yt) style="--poster: url('https://i.ytimg.com/vi/{{ $yt }}/hqdefault.jpg')" @endif>
                <button type="button" class="video-play" aria-label="Play {{ $first }}'s intro video">▶</button>
            </div>
        </div>
    @endif
    @if (($a['recent'] ?? []) !== [])
        {{-- Dec 2026: the three most recent sales, as the MLS allows (no price where it may not be shown). --}}
        <div class="wrap agent-sold" aria-labelledby="{{ $block['id'] }}-sold">
            <div class="agent-sold-head">
                <h2 id="{{ $block['id'] }}-sold">Recently sold by {{ $first }}</h2>
                @if ($a['sold_page'] ?? false)<a href="/sold">See all</a>@endif
            </div>
            <ul class="agent-sold-list">
                @foreach ($a['recent'] as $h)
                    <li>
                        <a href="{{ $h['url'] }}">
                            <span class="agent-sold-photo">@if ($h['photo'])<img src="{{ $h['photo'] }}" alt="" loading="lazy" width="400" height="300">@endif<span class="agent-sold-badge">Sold</span></span>
                            <span class="agent-sold-price">{{ $h['price'] !== null ? '$'.number_format((int) $h['price']) : 'Sold' }}</span>
                            <span class="agent-sold-where">{{ $h['address'] ?? $h['city'] }}@if (($h['address'] ?? null) !== null && $h['city']), {{ $h['city'] }}@endif</span>
                            @if ($h['close_date'])<span class="agent-sold-when">{{ \Carbon\CarbonImmutable::parse($h['close_date'])->format('M Y') }}</span>@endif
                        </a>
                    </li>
                @endforeach
            </ul>
            @php($credit = $a['recent'][0]['attribution'] ?? null)
            @if ($credit)<p class="fine">Sold information from the MLS. {{ $credit }}.</p>@endif
        </div>
    @endif
    @if ($tel !== '' || $email !== '')
        <nav class="agent-dock" aria-label="Contact {{ $first }}">
            @if ($tel !== '')
                <a href="tel:{{ $tel }}" class="agent-dock-main">{!! $phoneIcon !!}<span>Call</span></a>
                @if ($ownTel !== '')<a href="sms:{{ $tel }}">{!! $textIcon !!}<span>Text</span></a>@endif
            @endif
            @if ($email !== '')<a href="mailto:{{ $email }}" @class(['agent-dock-main' => $tel === ''])>{!! $mailIcon !!}<span>Email</span></a>@endif
            {{-- QA 16 Dec (Lakshmi F9): "Save contact" in the phone bar too, not only further down the page. --}}
            @if (($a['slug'] ?? '') !== '')<a href="/agents/{{ $a['slug'] }}/card.vcf" download><svg aria-hidden="true" viewBox="0 0 24 24" width="20" height="20"><path fill="currentColor" d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zm0 2c-3.3 0-8 1.7-8 5v1h11.1a6 6 0 0 1-.1-1 6 6 0 0 1 1.1-3.5A12 12 0 0 0 12 14zm6 0v3h-3v2h3v3h2v-3h3v-2h-3v-3z"/></svg><span>Save</span></a>@endif
        </nav>
    @endif
</section>
