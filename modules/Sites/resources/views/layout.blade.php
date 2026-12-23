<!DOCTYPE html>
<html lang="en" @if (($chrome['agent']['base'] ?? '') !== '') data-base="{{ $chrome['agent']['base'] }}" @endif class="theme-{{ $chrome['template'] }} {{ (string) config('sites.templates.'.$chrome['template'].'.layout', 'hdr-solid hero-full cards-classic shape-soft btn-solid title-left') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>{{ $seo['title'] }}</title>
    <meta name="description" content="{{ $seo['description'] }}">
    <meta name="robots" content="{{ $seo['robots'] }}">
    <link rel="canonical" href="{{ $seo['canonical'] }}">
    <meta property="og:type" content="{{ $seo['og_type'] ?? 'website' }}">
    <meta property="og:site_name" content="{{ $site->displayName() }}">
    <meta property="og:title" content="{{ $seo['title'] }}">
    <meta property="og:description" content="{{ $seo['description'] }}">
    <meta property="og:url" content="{{ $seo['canonical'] }}">
    @if ($seo['image'])<meta property="og:image" content="{{ $seo['image'] }}"><meta name="twitter:image" content="{{ $seo['image'] }}">@endif
    <meta name="twitter:card" content="summary_large_image">
    @php($design = (array) config('sites.templates.'.$chrome['template'], config('sites.templates.modern')))
    <meta name="theme-color" content="{{ $design['theme'] ?? '#ffffff' }}">
    <link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?{{ $design['css'] ?? 'family=Inter:wght@400;500;600;700' }}&display=swap">
    <link rel="stylesheet" href="/site-assets/site.css?v=46">
    @stack('head')
    <style>:root{--brand: {{ $chrome['brand']['primary'] ?? '#1d4ed8' }};--accent: {{ $chrome['brand']['accent'] ?? '#0f172a' }};}</style>
    <script type="application/ld+json">{!! $seo['jsonld'] !!}</script>
</head>
<body data-signup-after="{{ $chrome['signup_after'] }}">
<a class="skip" href="#main">Skip to content</a>
@if (($chrome['agent']['base'] ?? '') !== '')
    {{-- Owner's request (Dec 2026): on an agent's website, the way back to the brokerage and its other agents. --}}
    <nav class="agent-strip" aria-label="{{ $chrome['agent']['brokerage'] }}"><div class="wrap"><span>{{ $chrome['agent']['name'] }} is part of <a href="/">{{ $chrome['agent']['brokerage'] }}</a></span><a href="/agents">Meet our other agents</a></div></nav>
@endif
<header class="site-header" data-header>
    <div class="wrap header-row">
        @if ($chrome['agent'])
            <a class="brand brand-agent" href="{{ $chrome['agent']['home'] }}" aria-label="{{ $chrome['agent']['name'] }} home">
                @if ($chrome['agent']['photo'])<img class="agent-avatar" src="{{ $chrome['agent']['photo'] }}" alt="" width="40" height="40">@endif
                <span>{{ $chrome['agent']['name'] }}<small>{{ $site->displayName() }}</small></span>
            </a>
        @else
            <a class="brand" href="/" aria-label="{{ $site->displayName() }} home">
                {{-- QA 17 Dec (Lakshmi B056): over a dark photo the light logo shows, or the logo gets a light backing. --}}
                @if (! empty($site->brand['logo_url']))<img class="logo-main" src="{{ $site->brand['logo_url'] }}" alt="{{ $site->displayName() }}" height="40">@if (! empty($site->brand['logo_dark_url']))<img class="logo-on-dark" src="{{ $site->brand['logo_dark_url'] }}" alt="" aria-hidden="true" height="40">@endif @else<span>{{ $site->displayName() }}</span>@endif
            </a>
        @endif
        @if (! ($landing ?? false))
        <button type="button" class="nav-toggle" aria-expanded="false" aria-controls="site-nav" data-nav-toggle><span aria-hidden="true"></span>Menu</button>
        <nav aria-label="Main" id="site-nav">
            <ul class="nav">
                @foreach ($chrome['menu'] as $item)
                    <li><a href="{{ $item['path'] }}" @if ($item['path'] === $current || ($item['path'] !== '/' && str_starts_with($current, $item['path'].'/'))) aria-current="page" @endif>{{ $item['title'] }}</a></li>
                @endforeach
            </ul>
        </nav>
        @endif
        {{-- FT1: the phone number (or "Contact us" until there is one) and, on full websites, visitor sign-in, on the right. --}}
        @php($callPhone = \Modules\Core\Support\Phone::format(($chrome['agent']['phone'] ?? '') !== '' ? $chrome['agent']['phone'] : (string) ($site->info['phone'] ?? '')))
        <div class="header-actions">
            @if (! empty($callPhone))
                <a class="btn btn-ghost header-call" href="tel:{{ preg_replace('/[^0-9+]/', '', $callPhone) }}" aria-label="Call {{ $callPhone }}"><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24"><path fill="currentColor" d="M6.6 10.8a15.1 15.1 0 0 0 6.6 6.6l2.2-2.2a1 1 0 0 1 1-.25 11.4 11.4 0 0 0 3.6.57 1 1 0 0 1 1 1V20a1 1 0 0 1-1 1A17 17 0 0 1 3 4a1 1 0 0 1 1-1h3.5a1 1 0 0 1 1 1c0 1.25.2 2.45.57 3.6a1 1 0 0 1-.25 1z"/></svg><span>{{ $callPhone }}</span></a>
            @else
                <a class="btn btn-ghost header-call" href="/contact">Contact us</a>
            @endif
            @unless (($chrome['landing'] ?? false) || ($landing ?? false))<button type="button" class="btn btn-ghost header-account" data-account>Sign in</button>@endunless
        </div>
    </div>
</header>
@yield('content')
<footer class="site-footer">
    {{-- FT1: who they are and how to reach them, the pages, then the legal notices and the small print. --}}
    @php($footerPhone = \Modules\Core\Support\Phone::format((string) ($site->info['phone'] ?? '')))
    <div class="wrap footer-top">
        <div class="footer-brand">
            @if ($chrome['agent'])
                <p class="footer-name">{{ $chrome['agent']['name'] }}</p>
                @if ($chrome['agent']['licence'])<p class="footer-meta">{{ $chrome['agent']['licence']['state'] ? $chrome['agent']['licence']['state'].' ' : '' }}license {{ $chrome['agent']['licence']['number'] }}</p>@endif
                <p class="brokered">Brokered by {{ $site->displayName() }}</p>
            @else
                @if (! empty($site->brand['logo_url']))<img class="footer-logo" src="{{ $site->brand['logo_url'] }}" alt="{{ $site->displayName() }}" height="44" loading="lazy">@else<p class="footer-name">{{ $site->displayName() }}</p>@endif
            @endif
            <p class="footer-about">{{ mb_strimwidth((string) (($site->info['tagline'] ?? '') ?: 'Local real estate professionals helping people buy and sell homes'.(! empty($site->info['area']) ? ' in '.$site->info['area'] : '').'.'), 0, 180, '…') }}</p>
            @include('sites::partials.social-row', ['links' => \Modules\Sites\Content\SocialLinks::clean($site->info['social'] ?? []), 'label' => 'Follow us',
                'who' => $site->displayName(), 'me' => true])
        </div>
        <nav class="footer-col" aria-label="Footer">
            <p class="footer-head">Explore</p>
            <ul class="footer-links">
                @foreach ($chrome['footer'] as $item)@if (! in_array($item['path'], ['/market', '/home-value', '/blog'], true))<li><a href="{{ $item['path'] }}">{{ $item['title'] }}</a></li>@endif @endforeach
            </ul>
        </nav>
        <div class="footer-col">
            <p class="footer-head">Resources</p>
            <ul class="footer-links">
                <li><a href="/home-value">What's my home worth?</a></li>
                @unless ($chrome['landing'] ?? false)<li><a href="/market">Market reports</a></li><li><a href="/calculators">Mortgage calculator</a></li>@endunless
                @if (in_array('/blog', array_column($chrome['menu'], 'path'), true))<li><a href="/blog">Blog</a></li>@endif
                <li><a href="/backoffice" rel="nofollow">Agent login</a></li>
            </ul>
        </div>
        <div class="footer-col footer-contact">
            <p class="footer-head">Contact</p>
            @if ($chrome['agent'] && $chrome['agent']['phone'])<p><a href="tel:{{ preg_replace('/[^0-9+]/', '', $chrome['agent']['phone']) }}">{{ \Modules\Core\Support\Phone::format($chrome['agent']['phone']) }}</a></p>
            @elseif ($footerPhone !== '')<p><a href="tel:{{ preg_replace('/[^0-9+]/', '', $footerPhone) }}">{{ $footerPhone }}</a></p>@endif
            @if ($chrome['agent'] && $chrome['agent']['email'])<p><a href="mailto:{{ $chrome['agent']['email'] }}">{{ $chrome['agent']['email'] }}</a></p>
            @elseif (! empty($site->info['email']))<p><a href="mailto:{{ $site->info['email'] }}">{{ $site->info['email'] }}</a></p>@endif
            @if (! empty($site->info['street']))<p>{{ $site->info['street'] }}<br>{{ $site->info['city'] ?? '' }}, {{ $site->info['state'] ?? '' }} {{ $site->info['zip'] ?? '' }}</p>@endif
            @if (! empty($site->info['licence']))<p class="footer-meta">License {{ $site->info['licence'] }}</p>@endif
            <p><a class="btn btn-primary footer-cta" href="/contact">Talk to an agent</a></p>
        </div>
    </div>
    <div class="wrap footer-legal">
            <p class="eho"><svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24"><path fill="currentColor" d="M12 2 1 11h3v11h16V11h3L12 2zm-5 12h10v2H7v-2zm0 4h10v2H7v-2z"/></svg> Equal Housing Opportunity</p>
            {{-- SU2: the MLS disclosure, set by RightAlly from each live board's display rules; not editable by the brokerage. --}}
            @php($mlsText = array_column($chrome['mls']['boards'] ?? [], 'disclaimer'))
            @unless ($chrome['landing'] ?? false)
            <section class="mls-disclosure" aria-label="MLS information">
                @forelse ($chrome['mls']['boards'] ?? [] as $b)
                    <div class="mls-board">
                        @if ($b['logo'])<img src="{{ $b['logo'] }}" alt="{{ $b['name'] }}" loading="lazy" height="28">@endif
                        <p class="disclaimer">{{ $b['disclaimer'] }}</p>
                    </div>
                @empty
                    {{-- Before a board is live: the shape of the board's disclosure, so the brokerage sees where it goes. Read-only. --}}
                    <div class="mls-board mls-board-sample">
                        <span class="mls-badge" aria-hidden="true">MLS</span>
                        <p class="disclaimer"><strong>Sample MLS disclaimer.</strong> Listing information is provided by your MLS board for consumers' personal, non-commercial use and may not be used for any purpose other than to identify prospective properties consumers may be interested in purchasing. Information is deemed reliable but not guaranteed. Once this website's MLS listings are connected, the board's logo and required wording replace this sample.</p>
                    </div>
                @endforelse
            </section>
            @endunless
            @foreach ($chrome['disclaimers'] as $d)@if (! in_array($d, $mlsText, true))<p class="disclaimer">{{ $d }}</p>@endif @endforeach
        <p class="privacy">We keep a note of the homes you view here so our agents can help you better. No third-party trackers; your browser's Global Privacy Control is honored.</p>
    </div>
    <div class="wrap footer-bottom">
        <p>&copy; {{ $chrome['year'] }} {{ $site->displayName() }}. All rights reserved.</p>
        @if (! empty($chrome['notices']))<p class="footer-notices">@foreach ($chrome['notices'] as $n)<a href="{{ $n['url'] }}" rel="noopener" target="_blank">{{ $n['label'] }}</a>@endforeach</p>@endif
        <p class="footer-bottom-links"><a href="/privacy">Privacy policy</a><a href="/accessibility">Accessibility</a>@if ($chrome['powered'])<a class="powered" href="{{ $chrome['powered']['url'] }}" rel="noopener" target="_blank">{{ $chrome['powered']['text'] }}</a>@endif</p>
    </div>
</footer>
<dialog class="auth" data-auth aria-labelledby="auth-title">
    <form method="dialog" class="auth-close"><button aria-label="Close">×</button></form>
    <h2 id="auth-title" data-auth-title>Save homes and get price alerts</h2>
    <p class="lead-muted" data-auth-lead>Create a free account to save homes, compare them, and hear first when prices change.</p>
    {{-- VS1: new visitors give their name (and, if they like, a mobile number); returning visitors only their email. --}}
    <form data-auth-start>
        <label data-auth-new>Name <input name="name" autocomplete="name" required></label>
        <label>Email <input type="email" name="email" autocomplete="email" required></label>
        <label data-auth-new>Mobile phone (optional) <input type="tel" name="phone" autocomplete="tel"></label>
        <label class="consent" data-auth-new><input type="checkbox" name="sms_consent" value="1"> <span>{{ $chrome['consent'] }}</span></label>
        <button class="btn btn-primary" type="submit">Email me a code</button>
        <p class="auth-switch"><span data-auth-switch-text>Already have an account?</span> <button type="button" class="link" data-auth-switch>Sign in with your email</button></p>
    </form>
    <form data-auth-verify hidden>
        <label>6-digit code <input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" required></label>
        <button class="btn btn-primary" type="submit">Sign in</button>
    </form>
    <div data-auth-me hidden>
        <p data-auth-hello></p>
        <p><a class="btn btn-primary" data-auth-saved href="/homes/compare">See saved homes</a></p>
        <p><button type="button" class="btn btn-ghost" data-auth-out>Sign out on this device</button></p>
    </div>
    <p class="form-error" role="alert" data-auth-error hidden></p>
</dialog>
<div class="compare-tray" data-compare-tray hidden><span data-compare-count></span> <a class="btn btn-primary" data-compare-go href="/homes/compare">Compare</a> <button type="button" class="btn btn-ghost" data-compare-clear>Clear</button></div>
<script nonce="{{ Vite::cspNonce() }}">
document.addEventListener('click',function(e){var b=e.target.closest('.video-play');if(!b)return;var v=b.parentNode,f=document.createElement('iframe');
f.src=v.getAttribute('data-video');f.title=b.getAttribute('aria-label');f.allow='autoplay; encrypted-media; picture-in-picture; fullscreen';f.loading='lazy';v.replaceChildren(f);});
(function(){var t=document.querySelector('[data-nav-toggle]');if(t){t.addEventListener('click',function(){var o=t.getAttribute('aria-expanded')!=='true';t.setAttribute('aria-expanded',String(o));document.documentElement.classList.toggle('nav-open',o);});
document.addEventListener('keydown',function(e){if(e.key==='Escape'&&t.getAttribute('aria-expanded')==='true'){t.click();t.focus();}});}})();
(function(){var d=document.documentElement,r=document.querySelector('.header-row'),n=document.getElementById('site-nav');if(!r||!n)return;
function over(){return r.scrollWidth>r.clientWidth+1||n.scrollWidth>n.clientWidth+1;}
function fit(){d.classList.remove('nav-snug','nav-tight');if(window.innerWidth<=720||!over())return;d.classList.add('nav-snug');if(over())d.classList.add('nav-tight');}
fit();window.addEventListener('resize',fit,{passive:true});if(document.fonts)document.fonts.ready.then(fit);})();
(function(){var h=document.querySelector('[data-header]');function s(){h&&h.classList.toggle('scrolled',window.scrollY>24)}s();window.addEventListener('scroll',s,{passive:true});
try{var k='ra_first_touch',st=window.localStorage,v=JSON.parse(st.getItem(k)||'null');if(!v){v={r:document.referrer,l:location.href};st.setItem(k,JSON.stringify(v));}
document.querySelectorAll('form[data-lead]').forEach(function(f){f.first_referrer.value=v.r;f.landing_url.value=v.l;});}catch(e){}})();
</script>
{{-- AG2: on an agent's page the visit is remembered for 30 days; on every other page, the agent the visitor came with. --}}
<aside class="your-agent" data-your-agent aria-label="Your agent" hidden>
    <img class="your-agent-photo" data-ya-photo alt="" width="44" height="44" hidden>
    <span class="your-agent-initials" data-ya-initials aria-hidden="true"></span>
    <span class="your-agent-who"><small>Your agent</small><a data-ya-name href="/">Your agent</a></span>
    <a class="your-agent-icon your-agent-text" data-ya-text href="#" aria-label="Text" title="Text"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24"><path fill="currentColor" d="M4 4h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H8l-4 4V6a2 2 0 0 1 2-2zm3 6v2h2v-2H7zm4 0v2h2v-2h-2zm4 0v2h2v-2h-2z"/></svg></a>
    <a class="your-agent-icon your-agent-call" data-ya-call href="#" aria-label="Call" title="Call"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24"><path fill="currentColor" d="M6.6 10.8a15.1 15.1 0 0 0 6.6 6.6l2.2-2.2a1 1 0 0 1 1-.25 11.4 11.4 0 0 0 3.6.57 1 1 0 0 1 1 1V20a1 1 0 0 1-1 1A17 17 0 0 1 3 4a1 1 0 0 1 1-1h3.5a1 1 0 0 1 1 1c0 1.25.2 2.45.57 3.6a1 1 0 0 1-.25 1z"/></svg></a>
</aside>
<script nonce="{{ Vite::cspNonce() }}">
(function(){var slug=@json($chrome['agent']['slug'] ?? null),rem=slug||@json($rememberAgent ?? null),bar=document.querySelector('[data-your-agent]');
fetch('/_ref'+(rem?'?remember='+encodeURIComponent(rem):''),{credentials:'same-origin',headers:{Accept:'application/json'},cache:'no-store'})
.then(function(r){return r.status===200?r.json():null;}).then(function(a){if(!a||slug||!bar)return;var own=!!rem;
var tel=(a.phone||'').replace(/[^0-9+]/g,''),n=bar.querySelector('[data-ya-name]'),ph=bar.querySelector('[data-ya-photo]'),c=bar.querySelector('[data-ya-call]'),t=bar.querySelector('[data-ya-text]');
n.textContent=a.name;n.href=a.url;var ini=bar.querySelector('[data-ya-initials]');ini.textContent=a.name.split(' ').map(function(w){return w.charAt(0);}).slice(0,2).join('').toUpperCase();
if(a.photo){ph.onload=function(){ph.hidden=false;ini.hidden=true;};ph.onerror=function(){ph.remove();};ph.src=a.photo;}
if(tel){c.href='tel:'+tel;t.href='sms:'+tel;c.setAttribute('aria-label','Call '+a.first_name);c.title='Call '+a.first_name;t.setAttribute('aria-label','Text '+a.first_name);t.title='Text '+a.first_name;}else{c.remove();t.href=a.email?'mailto:'+a.email:a.url;t.setAttribute('aria-label',a.email?'Email '+a.first_name:'Contact '+a.first_name);}
bar.hidden=own; // AG3: a page that already shows the agent needs no bar
var hc=document.querySelector('.header-call');if(hc&&tel){hc.href='tel:'+tel;var s=hc.querySelector('span');if(s)s.textContent=a.phone;}}).catch(function(){});})();
</script>
<script src="/site-assets/visitor.js?v=4" defer></script>
@if (! empty($chrome['ailly']))
@php($ally = $chrome['ailly'])
<div class="ailly" data-ailly="{{ $ally['name'] }}" data-consent="{{ $chrome['consent'] }}"@if ($ally['nudge']) data-nudge @endif>
    <template data-ailly-avatar>@if ($ally['photo'])<img class="ailly-avatar" src="{{ $ally['photo'] }}" alt="" width="32" height="32">@else<svg class="ailly-avatar" viewBox="0 0 64 64" aria-hidden="true" focusable="false"><circle cx="32" cy="32" r="32" fill="var(--brand)"/><path d="M16 31 32 18l16 13" fill="none" stroke="#fff" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/><path d="M21 29v15h22V29" fill="none" stroke="#fff" stroke-width="4" stroke-linejoin="round"/><rect x="26" y="33" width="12" height="7" rx="3.5" fill="#fff"/><circle cx="29.5" cy="36.5" r="1.3" fill="var(--brand)"/><circle cx="34.5" cy="36.5" r="1.3" fill="var(--brand)"/></svg>@endif</template>
    <section class="ailly-panel" data-ailly-panel role="dialog" aria-label="Chat with {{ $ally['name'] }}" hidden>
        <header class="ailly-head"><span class="ailly-face" data-ailly-face></span><span class="ailly-who"><strong>{{ $ally['name'] }}</strong> <span><i class="ailly-dot" aria-hidden="true"></i><span data-ailly-status>AI assistant · replies instantly, 24/7</span></span></span>
            <button type="button" class="ailly-x" data-ailly-close aria-label="Close chat">&times;</button></header>
        <div class="ailly-log" data-ailly-log aria-live="polite"></div>
        <form class="ailly-form" data-ailly-form>
            <label class="ailly-hp" aria-hidden="true">Leave empty <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
            <div class="ailly-compose">
                <label class="sr-only" for="ailly-input">Message</label>
                <textarea id="ailly-input" name="message" rows="1" maxlength="800" autocomplete="off" enterkeyhint="send" placeholder="Ask about homes or the area…"></textarea>
                <button type="button" class="ailly-mic" data-ailly-mic aria-label="Speak your question" aria-pressed="false" hidden><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="9" y="3" width="6" height="11" rx="3" fill="none" stroke="currentColor" stroke-width="2"/><path d="M5.5 11a6.5 6.5 0 0 0 13 0M12 17.5V21" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
                <button type="submit" class="ailly-send" aria-label="Send" disabled><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 19V5M5 12l7-7 7 7" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg></button>
            </div>
        </form>
        {{-- UX1: "Powered by" always shown; not a brokerage setting. --}}
        <p class="ailly-foot"><span class="ailly-note">AI answers can be wrong. Please don't share financial details.</span> · Powered by <a href="https://{{ config('core.platform_domain') }}" target="_blank" rel="noopener">RightAlly</a></p>
    </section>
    <button type="button" class="ailly-open" data-ailly-open aria-expanded="false"><span class="ailly-face" data-ailly-face></span><span class="ailly-name">{{ $ally['name'] }}</span></button>
</div>
<script src="/site-assets/ailly.js?v=11" defer></script>
@endif
@stack('scripts')
</body>
</html>
