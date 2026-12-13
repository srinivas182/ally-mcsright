{{--
    The agent's digital business card (owner's request, Dec 2026). One page made for a phone: shown across a table as a
    QR code, texted after a showing, or put in an email signature. Built from the agent's profile, in the brokerage's
    colors and font, with the brokerage's name and the agent's license on it as advertising rules expect.
--}}
@php($design = (array) config('sites.templates.'.$chrome['template'], config('sites.templates.modern')))
@php($initials = collect(explode(' ', $p['name']))->map(fn ($w) => mb_substr($w, 0, 1))->take(2)->implode(''))
@php($faces = array_map('trim', explode('+', (string) ($design['fonts'] ?? 'Inter'))))
@php($serif = fn (string $f): string => preg_match('/garamond|fraunces|playfair|serif|lora|merriweather|cormorant|libre|dm serif/i', $f) === 1 ? "Georgia, 'Times New Roman', serif" : "system-ui, -apple-system, 'Segoe UI', sans-serif")
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>{{ $seo['title'] }}</title>
    <meta name="description" content="{{ $seo['description'] }}">
    <meta name="robots" content="noindex, follow">
    <link rel="canonical" href="{{ $base }}">
    <meta property="og:type" content="profile">
    <meta property="og:site_name" content="{{ $site->displayName() }}">
    <meta property="og:title" content="{{ $p['name'] }}, {{ $site->displayName() }}">
    <meta property="og:description" content="{{ $seo['description'] }}">
    <meta property="og:url" content="{{ $base }}/card">
    @if ($seo['image'])<meta property="og:image" content="{{ $seo['image'] }}">@endif
    <meta name="theme-color" content="{{ $chrome['brand']['primary'] ?? '#1d4ed8' }}">
    <link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?{{ $design['css'] ?? 'family=Inter:wght@400;500;600;700' }}&display=swap">
    <style>
        :root{--brand: {{ $chrome['brand']['primary'] ?? '#1d4ed8' }};--ink:#16181d;--soft:#5b6170;--line:#e3e5ea;--paper:#fff;
            --on-brand: {{ $onBrand }};--font: '{{ end($faces) }}', {!! $serif(end($faces)) !!};--display: '{{ $faces[0] }}', {!! $serif($faces[0]) !!}}
        *{box-sizing:border-box}
        html{background:color-mix(in srgb,var(--brand) 9%,#f4f5f7);-webkit-text-size-adjust:100%}
        body{margin:0;font-family:var(--font);color:var(--ink);line-height:1.5;min-height:100vh;padding:max(16px,env(safe-area-inset-top)) 16px 32px}
        a{color:inherit}
        .card{max-width:430px;margin:0 auto;background:var(--paper);border-radius:22px;overflow:hidden;box-shadow:0 1px 2px rgba(16,18,24,.06),0 12px 40px -12px rgba(16,18,24,.25)}
        .top{background:var(--brand);color:var(--on-brand);padding:28px 24px 64px;position:relative}
        .brokerage{display:flex;align-items:center;gap:10px;font-size:.82rem;letter-spacing:.01em;opacity:.92}
        .brokerage img{height:26px;width:auto;max-width:150px;object-fit:contain;background:#fff;border-radius:6px;padding:3px 6px}
        .face{position:absolute;left:24px;bottom:-52px;width:112px;height:112px;border-radius:20px;border:4px solid var(--paper);background:color-mix(in srgb,var(--brand) 70%,#000);
            display:grid;place-items:center;color:#fff;font:600 2.2rem/1 var(--display);overflow:hidden}
        .face img{width:100%;height:100%;object-fit:cover;display:block}
        .who{padding:64px 24px 4px}
        h1{font:700 1.9rem/1.12 var(--display);margin:0 0 6px;letter-spacing:-.01em}
        .tag{margin:0 0 6px;color:var(--soft)}
        .meta{margin:0;font-size:.85rem;color:var(--soft)}
        .actions{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;padding:20px 24px 0}
        .act{display:flex;flex-direction:column;align-items:center;gap:6px;padding:12px 4px;border:1px solid var(--line);border-radius:14px;text-decoration:none;font-weight:600;font-size:.92rem;min-height:72px;justify-content:center}
        .act svg{width:22px;height:22px;color:var(--brand)}
        .act:hover,.act:focus-visible{border-color:var(--brand)}
        .save{display:flex;align-items:center;justify-content:center;gap:10px;margin:12px 24px 0;padding:15px;border-radius:14px;background:var(--brand);color:var(--on-brand);text-decoration:none;font-weight:700;font-size:1.05rem}
        .save svg{width:20px;height:20px}
        .row2{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin:8px 24px 0}
        .ghost{font:inherit;font-weight:600;font-size:.95rem;padding:12px;border-radius:12px;border:1px solid var(--line);background:none;color:var(--ink);cursor:pointer;text-align:center;text-decoration:none}
        .ghost[aria-expanded="true"]{border-color:var(--brand);color:var(--brand)}
        .qr{margin:14px 24px 0;padding:18px;border:1px dashed var(--line);border-radius:14px;text-align:center}
        .qr svg{width:200px;height:200px;max-width:100%}
        .qr svg rect[fill="#ffffff"],.qr svg rect[fill="#fff"]{fill:#fff}
        .qr p{margin:8px 0 0;font-size:.85rem;color:var(--soft)}
        .links{list-style:none;margin:22px 0 0;padding:0 24px;border-top:1px solid var(--line)}
        .links li{border-bottom:1px solid var(--line)}
        .links a{display:flex;justify-content:space-between;align-items:center;padding:15px 2px;text-decoration:none;font-weight:500}
        .links a::after{content:"";width:8px;height:8px;border-right:2px solid var(--soft);border-top:2px solid var(--soft);transform:rotate(45deg);margin-right:4px}
        .social{display:flex;flex-wrap:wrap;gap:8px;padding:18px 24px 0}
        .social a{font-size:.88rem;padding:7px 12px;border-radius:999px;background:color-mix(in srgb,var(--brand) 10%,#fff);text-decoration:none;font-weight:600}
        details{margin:22px 24px 0;border:1px solid var(--line);border-radius:14px}
        summary{cursor:pointer;padding:15px 16px;font-weight:700;list-style:none;display:flex;justify-content:space-between}
        summary::-webkit-details-marker{display:none}
        summary::after{content:"+";font-weight:400;font-size:1.3rem;line-height:1;color:var(--brand)}
        details[open] summary::after{content:"–"}
        form{display:grid;gap:12px;padding:0 16px 16px}
        label{display:grid;gap:4px;font-size:.9rem;font-weight:600}
        input,textarea,select{font:inherit;font-weight:400;padding:11px 12px;border:1px solid #cdd1d9;border-radius:10px;width:100%;background:#fff;color:var(--ink)}
        input:focus,textarea:focus,select:focus,a:focus-visible,button:focus-visible,summary:focus-visible{outline:3px solid color-mix(in srgb,var(--brand) 45%,transparent);outline-offset:2px}
        .consent{display:flex;gap:8px;align-items:flex-start;font-weight:400;font-size:.8rem;color:var(--soft)}
        .consent input{width:auto;margin-top:3px}
        .hp{position:absolute;left:-9999px}
        button.send{font:inherit;font-weight:700;padding:13px;border:0;border-radius:12px;background:var(--brand);color:var(--on-brand);cursor:pointer}
        .ok{margin:22px 24px 0;padding:14px 16px;border-radius:12px;background:#ecfdf3;color:#05603a;font-weight:600}
        .err{margin:0;color:#b42318;font-weight:600}
        .legal{padding:22px 24px 26px;font-size:.75rem;color:var(--soft)}
        .legal p{margin:0 0 6px}
        .toast{position:fixed;left:50%;bottom:24px;transform:translateX(-50%);background:var(--ink);color:#fff;padding:10px 16px;border-radius:999px;font-size:.9rem}
        @media (prefers-reduced-motion:no-preference){.act,.ghost{transition:border-color .15s}}
    </style>
</head>
<body>
<main class="card" id="main">
    <div class="top">
        <div class="brokerage">
            @if (! empty($site->brand['logo_url']))<img src="{{ $site->brand['logo_url'] }}" alt="">@endif
            <span>{{ $site->displayName() }}</span>
        </div>
        <div class="face">@if ($p['photo'])<img src="{{ $p['photo'] }}" alt="Photo of {{ $p['name'] }}" width="112" height="112">@else<span aria-hidden="true">{{ $initials }}</span>@endif</div>
    </div>
    <div class="who">
        <h1>{{ $p['name'] }}</h1>
        @if ($p['tagline'] !== '')<p class="tag">{{ $p['tagline'] }}</p>@endif
        <p class="meta">Real estate agent with {{ $site->displayName() }}@if ($p['licence'])<br>{{ $p['licence']['state'] ? $p['licence']['state'].' ' : '' }}license {{ $p['licence']['number'] }}@endif</p>
        @if ($p['areas'] !== [])<p class="meta">Serving {{ implode(', ', array_slice($p['areas'], 0, 4)) }}</p>@endif
        @if ($p['specialties'] !== [])<p class="meta">Helps with {{ implode(', ', array_slice($p['specialties'], 0, 4)) }}</p>@endif
    </div>

    <nav class="actions" aria-label="Get in touch">
        @if ($tel !== '')
            <a class="act" href="tel:{{ $tel }}"><svg aria-hidden="true" viewBox="0 0 24 24"><path fill="currentColor" d="M6.6 10.8a15.1 15.1 0 0 0 6.6 6.6l2.2-2.2a1 1 0 0 1 1-.25 11.4 11.4 0 0 0 3.6.57 1 1 0 0 1 1 1V20a1 1 0 0 1-1 1A17 17 0 0 1 3 4a1 1 0 0 1 1-1h3.5a1 1 0 0 1 1 1c0 1.25.2 2.45.57 3.6a1 1 0 0 1-.25 1z"/></svg>Call</a>
            <a class="act" href="sms:{{ $tel }}"><svg aria-hidden="true" viewBox="0 0 24 24"><path fill="currentColor" d="M4 4h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H8l-4 4V6a2 2 0 0 1 2-2zm3 6v2h2v-2H7zm4 0v2h2v-2h-2zm4 0v2h2v-2h-2z"/></svg>Text</a>
        @endif
        @if ($p['email'] !== '')
            <a class="act" href="mailto:{{ $p['email'] }}"><svg aria-hidden="true" viewBox="0 0 24 24"><path fill="currentColor" d="M3 5h18a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1zm9 7.2L4.4 7H4v.9l8 5.4 8-5.4V7h-.4z"/></svg>Email</a>
        @endif
        @if ($tel === '' || $p['email'] === '')
            <a class="act" href="{{ $base }}"><svg aria-hidden="true" viewBox="0 0 24 24"><path fill="currentColor" d="M12 3 2 11h3v9h5v-6h4v6h5v-9h3z"/></svg>My page</a>
        @endif
    </nav>

    <a class="save" href="/agents/{{ $slug }}/card.vcf" download><svg aria-hidden="true" viewBox="0 0 24 24"><path fill="currentColor" d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zm0 2c-3.3 0-8 1.7-8 5v1h11.1a6 6 0 0 1-.1-1 6 6 0 0 1 1.1-3.5A12 12 0 0 0 12 14zm6 0v3h-3v2h3v3h2v-3h3v-2h-3v-3z"/></svg>Save my contact</a>
    <div class="row2">
        <button type="button" class="ghost" data-share data-url="{{ $base }}/card" data-title="{{ $p['name'] }}, {{ $site->displayName() }}">Share my card</button>
        <button type="button" class="ghost" aria-expanded="false" aria-controls="qr" data-qr-toggle>Show QR code</button>
    </div>
    <div class="qr" id="qr" hidden>
        {!! $qr !!}
        <p>Point a phone camera here to open this card.</p>
    </div>

    <ul class="links">
        <li><a href="{{ $base }}">About {{ $p['first_name'] }}</a></li>
        <li><a href="{{ $base }}/homes">Homes for sale</a></li>
        <li><a href="{{ $base }}/home-value">What is my home worth?</a></li>
        <li><a href="{{ $base }}/refer-a-friend">Refer a friend to {{ $p['first_name'] }}</a></li>
    </ul>

    @if ($p['social'] !== [])
        <div class="social" aria-label="{{ $p['first_name'] }} online">
            @foreach ($p['social'] as $network => $url)<a href="{{ $url }}" rel="noopener" target="_blank">{{ ['linkedin' => 'LinkedIn', 'youtube' => 'YouTube', 'tiktok' => 'TikTok', 'x' => 'X', 'twitter' => 'X'][$network] ?? ucfirst($network) }}</a>@endforeach
        </div>
    @endif

    @if ($sent)
        <p class="ok" role="status" id="contact">Thank you. {{ $p['first_name'] }} has your details and will be in touch soon.</p>
    @else
        <details id="contact" @if ($formError) open @endif>
            <summary>Leave your details for {{ $p['first_name'] }}</summary>
            <form method="post" action="/_lead" data-lead>
                @if ($formError)<p class="err" role="alert">{{ $formError }}</p>@endif
                <label>Name <input name="name" required autocomplete="name"></label>
                <label>Mobile phone <input type="tel" name="phone" autocomplete="tel"></label>
                <label>Email <input type="email" name="email" autocomplete="email"></label>
                <label>I'm thinking of
                    <select name="intent"><option value="">Choose…</option><option value="buy">Buying</option><option value="sell">Selling</option><option value="rent">Renting</option></select>
                </label>
                <label>Anything {{ $p['first_name'] }} should know? <textarea name="message" rows="3"></textarea></label>
                <label class="consent"><input type="checkbox" name="sms_consent" value="1"> <span>{{ $consent }}</span></label>
                <div class="hp" aria-hidden="true"><label>Leave empty <input name="website" tabindex="-1" autocomplete="off"></label></div>
                <input type="hidden" name="first_referrer"><input type="hidden" name="landing_url"><input type="hidden" name="vid" data-vid>
                <input type="hidden" name="agent" value="{{ $ulid }}"><input type="hidden" name="return" value="/agents/{{ $slug }}/card"><input type="hidden" name="t" value="{{ $t }}">
                @include('core::bot-check', ['bot' => $bot ?? null])
                <button class="send" type="submit">Send to {{ $p['first_name'] }}</button>
            </form>
        </details>
    @endif

    <footer class="legal">
        <p>{{ $p['name'] }} is a real estate agent with {{ $site->displayName() }}@if (! empty($site->info['licence'])), license {{ $site->info['licence'] }}@endif.</p>
        @foreach ($chrome['disclaimers'] as $d)<p>{{ $d }}</p>@endforeach
        <p><a href="/privacy">Privacy policy</a></p>
    </footer>
</main>
<script nonce="{{ Vite::cspNonce() }}">
(function(){
var q=document.querySelector('[data-qr-toggle]'),box=document.getElementById('qr');
if(q&&box){q.addEventListener('click',function(){var o=box.hidden;box.hidden=!o;q.setAttribute('aria-expanded',String(o));q.textContent=o?'Hide QR code':'Show QR code';});}
var s=document.querySelector('[data-share]');
function toast(t){var d=document.createElement('div');d.className='toast';d.setAttribute('role','status');d.textContent=t;document.body.appendChild(d);setTimeout(function(){d.remove();},2200);}
if(s){s.addEventListener('click',function(){var u=s.getAttribute('data-url'),t=s.getAttribute('data-title');
if(navigator.share){navigator.share({title:t,url:u}).catch(function(){});return;}
if(navigator.clipboard){navigator.clipboard.writeText(u).then(function(){toast('Link copied');}).catch(function(){toast(u);});}else{toast(u);}});}
try{var k='ra_first_touch',st=window.localStorage,v=JSON.parse(st.getItem(k)||'null');if(!v){v={r:document.referrer,l:location.href};st.setItem(k,JSON.stringify(v));}
document.querySelectorAll('form[data-lead]').forEach(function(f){f.first_referrer.value=v.r;f.landing_url.value=location.href;});}catch(e){}
fetch('/_ref?remember='+encodeURIComponent(@json($slug)),{credentials:'same-origin',headers:{Accept:'application/json'},cache:'no-store'}).catch(function(){});
})();
</script>
<script src="/site-assets/visitor.js?v=4" defer></script>
</body>
</html>
