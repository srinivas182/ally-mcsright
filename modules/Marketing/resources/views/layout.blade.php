{{--
    RightAlly's public website (SG1, specs/marketing/01): server-rendered, readable without JavaScript, clear text and
    big targets for every reader, built to the SEO and AEO standard (specs/websites/04). SITE1: sizes follow common B2B
    SaaS practice (17px body, headings up to 34px, headline up to 52px).
--}}
<!DOCTYPE html>
<html lang="{{ $L }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>{{ $title }}</title>
    <meta name="description" content="{{ $description }}">
    <meta name="robots" content="{{ $preview ? 'noindex, nofollow' : 'index, follow, max-snippet:-1, max-image-preview:large' }}">
    <link rel="canonical" href="{{ $canonical }}">
    @foreach ($alternates as $hl => $href)<link rel="alternate" hreflang="{{ $hl }}" href="{{ $href }}">
    @endforeach
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="RightAlly">
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:url" content="{{ $canonical }}">
    <meta property="og:locale" content="{{ $L === 'es' ? 'es_US' : 'en_US' }}">
    @if (! empty($ogImage))<meta property="og:image" content="{{ $ogImage }}">
    <meta name="twitter:card" content="summary_large_image">
    @else<meta name="twitter:card" content="summary">
    @endif
    <meta name="theme-color" content="#04163F">
    <link rel="icon" href="/favicon.ico?v=br1" sizes="any">
    <link rel="icon" href="/favicon.svg?v=br1" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png?v=br1">
    <script type="application/ld+json">{!! $jsonld !!}</script>
    <style>
        /* BR3: RightAlly's website. Deep navy and the logo's blue; calm, readable type. */
        :root{--ink:#0A1330;--muted:#4E5B76;--line:#E3E8F2;--bg:#FFFFFF;--tint:#F4F6FB;--card:#FFFFFF;--brand:#155DFC;--brand-deep:#06369E;--navy:#04163F;--gold:#E2B65C;--radius:18px;
            --shadow:0 1px 2px rgb(6 22 63/.04),0 14px 36px -18px rgb(6 22 63/.22)}
        *{box-sizing:border-box}html{-webkit-text-size-adjust:100%;scroll-behavior:smooth}
        body{margin:0;background:var(--bg);color:var(--ink);font:400 17px/1.65 ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;-webkit-font-smoothing:antialiased}
        a{color:var(--brand-deep)}:focus-visible{outline:3px solid var(--brand);outline-offset:3px;border-radius:6px}
        .wrap{max-width:1180px;margin:0 auto;padding:0 20px}
        .skip{position:absolute;left:-999px}.skip:focus{left:16px;top:8px;background:#fff;padding:8px 12px;z-index:99}
        h1{font-size:clamp(34px,4.4vw,52px);line-height:1.08;letter-spacing:-.03em;margin:0 0 18px;font-weight:700}
        h2{font-size:clamp(24px,2.6vw,34px);line-height:1.18;letter-spacing:-.02em;margin:0 0 12px;font-weight:700}
        h3{margin:0 0 6px;font-size:19px;letter-spacing:-.01em;font-weight:650}
        section{padding:64px 0}section.tinted{background:var(--tint)}
        .lead{color:var(--muted);font-size:19px;max-width:60ch;margin:0 0 28px}.muted{color:var(--muted)}.small{font-size:15px}
        /* SITE1: section headings and card groups are centered; paragraphs and questions stay left-aligned to read easily. */
        .head{max-width:760px;margin:0 auto 36px;text-align:center}.head .lead{margin-left:auto;margin-right:auto}
        .hero{position:relative;overflow:hidden;background:var(--navy);color:#fff;padding:96px 0 88px}
        .hero::before{content:"";position:absolute;inset:0;opacity:.13;background-image:linear-gradient(to right,#8FB3FF 1px,transparent 1px),linear-gradient(to bottom,#8FB3FF 1px,transparent 1px);background-size:48px 48px;-webkit-mask-image:radial-gradient(ellipse at 20% 30%,#000 15%,transparent 70%);mask-image:radial-gradient(ellipse at 20% 30%,#000 15%,transparent 70%)}
        .hero::after{content:"";position:absolute;right:-180px;top:-200px;width:720px;height:720px;border-radius:50%;background:var(--brand);opacity:.45;filter:blur(140px)}
        .hero .wrap{position:relative;z-index:1}.hero:not(.split) .wrap{text-align:center}.hero:not(.split) .lead{margin-left:auto;margin-right:auto}
        .hero.split .wrap{display:grid;gap:56px;align-items:center}
        @media (min-width:1000px){.hero.split .wrap{grid-template-columns:1.05fr .95fr}}
        .hero .lead{color:#C9D6F5}
        .hero .btn.ghost{color:#fff;border-color:rgb(255 255 255/.28);background:rgb(255 255 255/.06)}
        .hero .btn.ghost:hover{background:rgb(255 255 255/.12)}
        .facts{display:flex;flex-wrap:wrap;gap:10px 22px;margin:34px 0 0;padding:0;list-style:none;color:#AFC0E6;font-size:16px}
        .facts li{display:flex;gap:8px;align-items:center;white-space:nowrap}.hc-note{margin:14px 0 0;color:#AFC0E6;max-width:46ch}.facts li::before{content:"";width:8px;height:8px;border-radius:50%;background:var(--gold)}
        .btn{display:inline-flex;align-items:center;justify-content:center;min-height:54px;padding:0 26px;border-radius:14px;border:1px solid transparent;background:var(--brand);color:#fff;font-family:inherit;font-weight:650;font-size:17px;line-height:1;text-decoration:none;margin:6px 10px 0 0;box-shadow:0 1px 0 rgb(255 255 255/.18) inset,0 10px 24px -10px rgb(21 93 252/.75);transition:background .15s}
        .btn:hover{background:#0F4FDB}
        .btn.ghost{background:transparent;color:var(--brand-deep);border-color:var(--line);box-shadow:none}
        .btn.small{min-height:44px;padding:0 18px;font-size:16px;margin:0}
        /* The product preview beside the home page headline: an illustration of the daily brief. */
        .preview-app{background:#fff;color:var(--ink);border-radius:22px;padding:18px;box-shadow:0 40px 80px -30px rgb(0 0 0/.6),0 0 0 1px rgb(255 255 255/.08);transform:perspective(1600px) rotateY(-6deg) rotateX(2deg)}
        .preview-app .band{border-radius:14px;background:var(--navy);color:#fff;padding:18px 20px;position:relative;overflow:hidden}
        .preview-app .band::after{content:"";position:absolute;right:-60px;top:-80px;width:220px;height:220px;border-radius:50%;background:var(--brand);opacity:.55;filter:blur(50px)}
        .preview-app .band b{display:block;font-size:22px;letter-spacing:-.02em;position:relative}.preview-app .band span{font-size:13px;color:#AFC0E6;position:relative}
        .preview-app ul{list-style:none;margin:14px 0 0;padding:0;display:grid;gap:10px}
        .preview-app li{display:grid;grid-template-columns:auto 1fr auto;gap:12px;align-items:center;border:1px solid var(--line);border-radius:12px;padding:12px 14px;font-size:15px;line-height:1.35}
        .preview-app li i{width:34px;height:34px;border-radius:10px;display:grid;place-items:center;font-style:normal;font-weight:700;font-size:13px}
        .preview-app li small{display:block;color:var(--muted);font-size:13px}
        .preview-app .tag{font-size:12px;font-weight:700;border-radius:999px;padding:4px 10px;background:#EAF0FF;color:#0B3FB8}
        @media (max-width:999px){.preview-app{transform:none}}
        .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:18px}
        .card{background:var(--card);border:1px solid rgb(6 22 63/.07);border-radius:var(--radius);padding:26px;box-shadow:var(--shadow)}
        .card h3{font-size:19px}
        .feature .ico{width:44px;height:44px;border-radius:12px;display:grid;place-items:center;background:linear-gradient(180deg,#2A6BFF,#0B3FB8);color:#fff;margin-bottom:16px;box-shadow:0 8px 18px -8px rgb(21 93 252/.8)}
        .feature .ico svg{width:22px;height:22px}.modules .card{padding:22px}.modules .card p{margin:6px 0 0;font-size:16px;color:var(--muted)}
        .answer{background:linear-gradient(180deg,#F4F7FF,#fff);border:1px solid #DCE5FB;border-radius:var(--radius);padding:30px 32px}
        .answer{max-width:880px;margin:0 auto}.answer h2{font-size:clamp(22px,2.2vw,28px)}
        main details{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:18px 22px;margin:0 0 12px}
        main details[open]{box-shadow:var(--shadow)}main summary{font-weight:650;cursor:pointer;min-height:32px;font-size:17px}
        main details p{margin:12px 0 0;color:var(--muted)}
        table{width:100%;border-collapse:separate;border-spacing:0;background:var(--card);border:1px solid var(--line);border-radius:14px;overflow:hidden}
        td,th{padding:14px 16px;border-top:1px solid var(--line);text-align:left;vertical-align:top}thead th{background:var(--tint);border-top:0}
        .tablewrap{overflow-x:auto}
        .price{font-size:38px;font-weight:750;letter-spacing:-.03em;margin:8px 0 2px}.price span{letter-spacing:0;font-weight:500;font-size:16px}
        .plans{grid-template-columns:repeat(auto-fit,minmax(260px,360px));justify-content:center}.price span.per{display:block;font-size:16px;margin-top:2px}.plans .card{display:flex;flex-direction:column}.plans .card .btn{margin-top:auto;width:100%}
        .plans .card.best{border:2px solid var(--brand);position:relative}
        .cta-band .btn,.hero:not(.split) .btn{margin:6px 5px 0}
        section:has(>.prose)+section:has(>.prose){padding-top:0}.prose h2{font-size:clamp(20px,2vw,24px)}.prose{margin:0 auto}
        .modules .grid{display:flex;flex-wrap:wrap;justify-content:center}.modules .grid>.card{flex:0 1 calc((100% - 54px)/4);min-width:240px}
        @media (max-width:640px){.modules .grid>.card{flex-basis:100%}}.plans+.small{text-align:center;margin-top:18px}
        .plans .card.best::before{content:attr(data-best);position:absolute;top:-14px;left:24px;background:var(--brand);color:#fff;font-size:13px;font-weight:700;border-radius:999px;padding:4px 12px}
        .doors .door{display:grid;gap:10px;text-decoration:none;color:var(--ink);padding:34px;transition:border-color .15s,transform .15s}
        .doors .door:hover,.doors .door:focus-visible{border-color:var(--brand);transform:translateY(-2px)}.doors .door h3{font-size:24px}
        .doors .door .go{color:var(--brand-deep);font-weight:700}
        /* 19 Dec 2026: the journey, light so it stands apart from the navy top of the page. Phones: stops down a line.
           Computers: a curved road across the page with stops above and below it, each showing what is on the screen. */
        section.journey{position:relative;overflow:hidden;background:linear-gradient(#EAF0FF,var(--tint) 45%);padding:96px 0 88px}
        .journey .wrap{position:relative;z-index:1}
        .j-intro{max-width:760px;margin:0 0 40px}.j-intro h2{font-size:clamp(30px,3.4vw,46px);line-height:1.08}.j-intro .lead{margin-bottom:0}
        .j-kicker{margin:0 0 10px;color:var(--brand-deep);font-weight:700;font-size:16px}
        .j-curve{display:none}
        .j-path{list-style:none;margin:0;padding:0 0 0 40px;position:relative}
        .j-path::before{content:"";position:absolute;left:11px;top:12px;bottom:12px;width:3px;border-radius:3px;background:linear-gradient(var(--brand),var(--gold))}
        .j-path li{position:relative;padding:0 0 36px}.j-path li:last-child{padding-bottom:0}
        .j-path li::before{content:"";position:absolute;left:-40px;top:2px;width:26px;height:26px;border-radius:50%;background:#fff;border:6px solid var(--brand);box-sizing:border-box;box-shadow:0 0 0 6px rgb(21 93 252/.12)}
        .j-path li.last::before{border-color:var(--gold);box-shadow:0 0 0 6px rgb(226 182 92/.2)}
        .j-when{margin:0 0 6px;font-size:13px;font-weight:800;color:var(--brand-deep);letter-spacing:.01em}
        .j-path h3{font-size:20px;line-height:1.25}.j-path .muted{margin:0}
        .j-moment{display:flex;align-items:center;gap:10px;margin:14px 0 0;padding:10px 14px;border-radius:12px;background:var(--navy);color:#fff;font-size:14px;font-weight:600;line-height:1.35}
        .j-moment span{width:9px;height:9px;border-radius:50%;background:#5BE39B;flex:none;box-shadow:0 0 0 4px rgb(91 227 155/.2)}
        .j-more{margin:10px 0 0;font-size:15px}.j-more a{font-weight:700}
        @media (min-width:1100px){
            .j-intro{text-align:center;margin:0 auto 44px}
            .j-road{position:relative;display:grid;grid-template-columns:repeat(var(--cols),minmax(0,1fr));grid-template-rows:auto 140px auto}
            .j-curve{display:block;grid-row:2;grid-column:1/-1;width:100%;height:140px}
            .j-path{display:contents}.j-path::before{display:none}
            .j-path li{margin:0 7px;padding:20px 20px 20px;border-radius:20px;background:#fff;border:1px solid rgb(6 22 63/.07);box-shadow:var(--shadow);transition:transform .2s,box-shadow .2s}
            .j-path li:hover{transform:translateY(-4px);box-shadow:0 1px 2px rgb(6 22 63/.04),0 24px 48px -20px rgb(6 22 63/.3)}
            .j-path li.up{grid-row:1;align-self:end}.j-path li.down{grid-row:3;align-self:start}
            .j-path li::before{left:calc(50% - 13px);top:auto}
            .j-path li.up::before{bottom:-47px}.j-path li.down::before{top:-47px}
            .j-path li::after{content:"";position:absolute;left:calc(50% - 1px);width:2px;background:#C9D2E3}
            .j-path li.up::after{bottom:-21px;height:21px}.j-path li.down::after{top:-21px;height:21px}
            .j-path h3{font-size:18px}.j-path .muted{font-size:15px;line-height:1.55}
            .j-moment{font-size:13px;padding:9px 12px}
        }
        @media (prefers-reduced-motion:reduce){.j-path li{transition:none}.j-path li:hover{transform:none}}
        /* 19 Dec 2026: For brokers' top: what lands on a broker's screen in one day, as a stack of notifications. */
        .feed{display:grid;gap:12px;position:relative}
        .feed .s-toast{position:relative;left:auto;bottom:auto;max-width:none;background:#fff;color:var(--ink);box-shadow:0 30px 60px -30px rgb(0 0 0/.6),0 0 0 1px rgb(255 255 255/.1)}
        .feed .s-toast span{color:var(--muted)}.feed .s-toast span b{color:var(--ink)}
        .feed .s-toast:nth-child(2){margin-left:36px}.feed .s-toast:nth-child(3){margin-left:12px}.feed .s-toast:nth-child(4){margin-left:48px}
        .feed small.t{display:block;font-size:11px;font-weight:700;color:var(--brand-deep);margin-bottom:1px}
        @media (max-width:999px){.feed .s-toast{margin-left:0!important}}
        /* 19 Dec 2026: one feature, big, beside an illustration of its screen. */
        .spotlight{scroll-margin-top:80px}.spotlight .wrap{display:grid;gap:48px;align-items:center}@media (min-width:1000px){.spotlight .wrap{grid-template-columns:1fr 1.05fr}.spotlight.flip .wrap{grid-template-columns:1.05fr 1fr}.spotlight.flip .s-visual{order:-1}.spotlight.flip .s-toast{left:auto;right:-18px}}
        .s-checks{list-style:none;margin:12px 0 0;padding:0;display:grid;gap:8px}
        .s-checks li{display:flex!important;gap:12px;align-items:center;border:1px solid var(--line);border-radius:12px;padding:11px 14px;font-size:15px;font-weight:600}
        .s-checks i{flex:none;width:26px;height:26px;border-radius:8px;display:grid;place-items:center;font-style:normal;font-weight:800;font-size:14px;background:#E6F6EE;color:#0B6B3A}
        .s-checks .problem i{background:#FFF1E6;color:#B4530A}.s-checks .next i{background:#EAF0FF;color:#0B3FB8}
        .s-kicker{margin:0 0 10px;color:var(--brand-deep);font-weight:700;font-size:16px}
        .spotlight h2{font-size:clamp(30px,3.4vw,44px);line-height:1.1}
        .s-points{list-style:none;padding:0;margin:0 0 26px;display:grid;gap:12px}
        .s-points li{position:relative;padding-left:30px;color:var(--muted)}.s-points b{color:var(--ink)}
        .s-points li::before{content:"";position:absolute;left:0;top:7px;width:18px;height:18px;border-radius:6px;background:#EAF0FF;box-shadow:inset 0 0 0 5px #EAF0FF,inset 0 0 0 9px var(--brand)}
        .s-visual{position:relative;padding:0 0 58px}
        .s-app{background:#fff;border-radius:22px;padding:18px;border:1px solid var(--line);box-shadow:0 40px 80px -36px rgb(6 22 63/.45)}
        .s-top{border-radius:14px;background:var(--navy);color:#fff;padding:16px 18px;position:relative;overflow:hidden}
        .s-top::after{content:"";position:absolute;right:-60px;top:-80px;width:220px;height:220px;border-radius:50%;background:var(--brand);opacity:.55;filter:blur(50px)}
        .s-top b{display:block;font-size:20px;position:relative}.s-top span{font-size:13px;color:#AFC0E6;position:relative}
        .s-app ul{list-style:none;margin:12px 0 0;padding:0;display:grid;gap:8px}
        .s-app ul:not(.s-checks) li{display:grid;grid-template-columns:1.6fr 1fr auto auto;gap:12px;align-items:center;border:1px solid var(--line);border-radius:12px;padding:11px 14px;font-size:15px;line-height:1.3;font-weight:600}
        .s-app small{display:block;color:var(--muted);font-size:13px;font-weight:400}
        .s-up{color:#0B7A43;font-size:14px}.s-down{color:#B4530A;font-size:14px}
        .s-score{min-width:44px;text-align:center;border-radius:999px;padding:5px 10px;font-size:14px;background:#EAF0FF;color:#0B3FB8}
        .s-score.hot{background:var(--brand);color:#fff}.s-score.low{background:var(--tint);color:var(--muted)}
        .s-legend{margin:10px 2px 0;font-size:13px;color:var(--muted);text-align:right}
        .s-chat{display:grid;gap:8px;margin:12px 0 0}.s-chat p{margin:0;padding:10px 14px;border-radius:14px;font-size:15px;max-width:80%}
        .s-chat .q{background:var(--tint)}.s-chat .a{background:var(--brand);color:#fff;justify-self:end}
        .s-forms{display:flex;flex-wrap:wrap;gap:8px;margin:14px 0 0}.s-forms span{font-size:13px;font-weight:600;border-radius:999px;padding:5px 12px;background:#E6F6EE;color:#0B6B3A}
        .s-toast{position:absolute;left:-18px;bottom:0;display:flex;align-items:center;gap:12px;background:var(--navy);color:#fff;border-radius:16px;padding:14px 16px;max-width:400px;box-shadow:0 24px 50px -20px rgb(6 22 63/.7);font-size:14px;line-height:1.35}
        .s-toast b{display:block;font-size:15px}.s-toast span{color:#C9D6F5}.s-toast span b{color:#fff}
        .s-toast i{flex:none;width:32px;height:32px;border-radius:10px;display:grid;place-items:center;background:var(--gold);color:var(--navy);font-style:normal;font-weight:800}
        .s-toast em{font-style:normal;font-weight:700;background:var(--brand);border-radius:10px;padding:7px 12px;margin-left:auto}
        /* 19 Dec 2026: a different picture for each kind of section. */
        .v-call{padding:22px}.c-head{display:flex;align-items:baseline;gap:12px}.c-live{font-size:12px;font-weight:800;color:#fff;background:#E5484D;border-radius:999px;padding:4px 10px}
        .c-timer{font-size:44px;letter-spacing:-.03em;line-height:1}.c-head small{color:var(--muted);font-size:14px}
        .c-who{display:flex;gap:12px;align-items:center;margin:18px 0 6px}.c-who i{width:44px;height:44px;border-radius:50%;display:grid;place-items:center;background:#EAF0FF;color:#0B3FB8;font-style:normal;font-weight:800}
        .c-who span{font-size:14px;color:var(--muted);line-height:1.35}.c-who b{display:block;font-size:17px;color:var(--ink)}
        .c-wave{display:flex;align-items:center;gap:4px;height:54px;margin:10px 0}.c-wave span{flex:1;border-radius:3px;background:linear-gradient(var(--brand),#7EA6FF)}
        .c-say{margin:0 0 16px;padding:12px 14px;border-radius:14px;background:var(--brand);color:#fff;font-size:15px}
        .c-line{list-style:none;margin:0;padding:0 0 0 18px;border-left:2px solid var(--line);display:grid;gap:10px;font-size:14px;color:var(--muted)}
        .c-line li{position:relative}.c-line li::before{content:"";position:absolute;left:-24px;top:5px;width:10px;height:10px;border-radius:50%;background:#C9D2E3}
        .c-line li.now::before{background:#0B7A43;box-shadow:0 0 0 4px rgb(11 122 67/.15)}.c-line b{display:inline-block;min-width:96px;color:var(--ink)}
        .v-phone{width:320px;max-width:100%;margin:0 auto;background:#fff;border:10px solid #0A1330;border-radius:42px;padding:16px 14px 20px;box-shadow:0 40px 80px -36px rgb(6 22 63/.55);position:relative}
        .p-notch{width:110px;height:22px;background:#0A1330;border-radius:0 0 14px 14px;margin:-16px auto 12px}
        .p-top{border-radius:16px;background:var(--navy);color:#fff;padding:14px 16px}.p-top b{display:block;font-size:18px}.p-top span{font-size:12px;color:#AFC0E6}
        .p-form{display:grid;gap:10px;margin-top:12px}.p-form label{display:block;font-size:12px;color:var(--muted);font-weight:600}
        .p-form label span{display:flex;justify-content:space-between;gap:8px;align-items:center;margin-top:4px;border:1px solid var(--line);border-radius:10px;padding:10px 12px;font-size:14px;color:var(--ink);font-weight:600}
        .p-form .ok{font-style:normal;font-size:11px;font-weight:800;color:#0B6B3A;background:#E6F6EE;border-radius:999px;padding:3px 8px;white-space:nowrap}
        .p-btn{margin:4px 0 0;text-align:center;background:var(--brand);color:#fff;border-radius:12px;padding:12px;font-weight:700;font-size:15px}
        .p-list{list-style:none;margin:12px 0 0;padding:0;display:grid;gap:8px}
        .p-list li{display:grid;grid-template-columns:1fr auto auto;gap:6px;align-items:center;border:1px solid var(--line);border-radius:12px;padding:10px}
        .p-list span{font-size:12px;color:var(--muted);line-height:1.3}.p-list b{display:block;font-size:15px;color:var(--ink)}
        .p-list em{font-style:normal;font-weight:800;font-size:13px;color:#fff;background:#0B7A43;border-radius:10px;padding:9px 10px}.p-list em.t{background:var(--brand)}
        .p-mic{display:flex;gap:10px;align-items:center;margin:12px 0 0;background:var(--tint);border-radius:999px;padding:10px 14px;font-size:13px;font-weight:600}
        .p-mic i{width:28px;height:28px;border-radius:50%;background:#E5484D;flex:none;box-shadow:0 0 0 5px rgb(229 72 77/.18)}
        .v-doc{position:relative}.d-page{background:#fff;border:1px solid var(--line);border-radius:6px;padding:26px 26px 22px;box-shadow:0 40px 80px -36px rgb(6 22 63/.45);font-family:Georgia,"Times New Roman",serif;font-size:14px;color:#222}
        .d-title{margin:0 0 14px;text-align:center;font-weight:700;font-size:15px}.d-line{margin:0 0 9px;line-height:1.5}.d-line.in{padding-left:22px}
        .d-line u{display:inline-block;width:40px;border-bottom:1px solid #999}.d-line u.w{width:92%}.d-line u.w2{width:70%}
        .d-page mark{background:#FFF3BF;border-bottom:2px solid #E2B65C;padding:0 4px;font-family:ui-sans-serif,system-ui,sans-serif;font-weight:700;font-size:13px}
        .d-page mark.new{background:#DCE8FF;border-color:var(--brand)}.tick{display:inline-block;width:14px;height:14px;border:1.5px solid #333;vertical-align:-2px;position:relative}.tick::after{content:"X";position:absolute;inset:-3px 0 0 2px;font:700 12px ui-sans-serif,system-ui}
        .d-sign{display:flex;gap:24px;margin:16px 0 0}.d-sign span{flex:1;border-top:1px solid #999;padding-top:4px;font-size:12px;color:#666}
        .d-q{position:relative;display:inline-block;margin:0 0 -16px -22px;z-index:2;background:var(--navy);color:#fff;border-radius:16px;padding:14px 16px;box-shadow:0 24px 50px -20px rgb(6 22 63/.7);font-family:ui-sans-serif,system-ui,sans-serif;max-width:250px}
        .d-q small{display:block;color:#AFC0E6;font-size:12px}.d-q b{display:block;font-size:15px;margin:2px 0 8px}.d-q span{display:inline-block;background:var(--brand);border-radius:10px;padding:6px 12px;font-weight:700}
        .v-review{display:grid;gap:16px}@media (min-width:640px){.v-review{grid-template-columns:1.2fr 1fr;align-items:start}}
        .v-review .d-page{position:relative}.d-init{display:flex;gap:10px;margin:18px 0 0;font-family:ui-sans-serif,system-ui,sans-serif;font-size:11px;color:#666}
        .d-init b{display:inline-grid;place-items:center;width:30px;height:22px;border:1px solid #999;margin-left:4px;font-size:11px}.d-init b.miss{border:2px solid #E5484D;color:#E5484D;border-radius:50%}
        .d-flag{position:absolute;left:14px;bottom:-14px;background:#E5484D;color:#fff;font:700 12px ui-sans-serif,system-ui;border-radius:999px;padding:5px 10px}
        .d-findings{list-style:none;margin:0;padding:0;display:grid;gap:8px}.d-findings li{background:#fff;border:1px solid var(--line);border-left:4px solid #0B7A43;border-radius:10px;padding:10px 12px;font-size:13px;color:var(--muted)}
        .d-findings li.bad{border-left-color:#E5484D}.d-findings b{display:block;font-size:14px;color:var(--ink)}
        .v-pay .y-big{display:flex;align-items:baseline;gap:12px;margin:18px 2px 12px}.y-big small{color:var(--muted);font-size:14px}.y-big b{font-size:40px;letter-spacing:-.03em}
        .y-big em{font-style:normal;font-size:12px;font-weight:800;color:#0B6B3A;background:#E6F6EE;border-radius:999px;padding:4px 10px}
        .y-bar{display:flex;height:40px;border-radius:12px;overflow:hidden;font-size:12px;font-weight:700;color:#fff}.y-bar span{display:flex;align-items:center;padding:0 10px;white-space:nowrap;overflow:hidden}
        .y-bar .a{background:var(--brand)}.y-bar .b{background:var(--navy)}.y-bar .c{background:var(--gold)}
        .y-key{display:flex;flex-wrap:wrap;gap:6px 14px;align-items:center;margin:10px 2px 0;font-size:12px;color:var(--muted)}.y-key span{width:10px;height:10px;border-radius:3px;display:inline-block;margin-right:-8px}
        .y-key .a{background:var(--brand)}.y-key .b{background:var(--navy)}.y-key .c{background:var(--gold)}
        .y-cap{margin:18px 2px 0;font-size:13px}.y-cap small{color:var(--muted)}.y-cap div{height:12px;border-radius:999px;background:var(--tint);margin:6px 0;overflow:hidden}.y-cap div span{display:block;height:100%;background:linear-gradient(90deg,var(--brand),var(--gold))}
        .t-tree{display:grid;gap:26px;justify-items:center;padding:22px 0 6px;position:relative}
        .t-row{display:flex;gap:14px;justify-content:center;position:relative}.t-row::before{content:"";position:absolute;left:15%;right:15%;top:-14px;border-top:2px solid var(--line)}
        .t-node{display:grid;justify-items:center;gap:2px;min-width:88px;position:relative}.t-node::before{content:"";position:absolute;top:-14px;height:14px;border-left:2px solid var(--line)}.t-node.me::before{display:none}
        .t-node i{width:48px;height:48px;border-radius:50%;display:grid;place-items:center;font-style:normal;font-weight:800;background:#EAF0FF;color:#0B3FB8}
        .t-node.me i{width:60px;height:60px;background:var(--brand);color:#fff;box-shadow:0 0 0 6px rgb(21 93 252/.15)}.t-node.add i{background:#FFF4DE;color:#8A5A00}
        .t-node b{font-size:14px}.t-node small{font-size:12px;color:var(--muted)}.t-2{margin-left:-110px}
        .v-browser{background:#fff;border-radius:16px;border:1px solid var(--line);overflow:hidden;box-shadow:0 40px 80px -36px rgb(6 22 63/.45)}
        .b-bar{display:flex;gap:6px;align-items:center;padding:10px 14px;background:var(--tint);border-bottom:1px solid var(--line)}.b-bar i{width:10px;height:10px;border-radius:50%;background:#C9D2E3}
        .b-bar span{margin-left:10px;flex:1;background:#fff;border-radius:8px;padding:5px 10px;font-size:12px;color:var(--muted)}
        .b-hero{padding:34px 20px;background-size:cover;background-position:center;color:#fff}.b-hero b{display:block;font-size:22px}.b-search{display:inline-block;margin-top:10px;background:#fff;color:var(--ink);border-radius:10px;padding:8px 12px;font-size:13px;font-weight:600}
        .b-cards{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;padding:14px}.b-cards div{border:1px solid var(--line);border-radius:10px;overflow:hidden;font-size:14px}
        .b-photo{display:block;height:86px;background:#DDE3EE center/cover}.b-cards b{display:block;padding:8px 10px 0}.b-cards small{display:block;padding:0 10px 10px;color:var(--muted);font-size:11px}
        .b-chat{position:absolute;right:-16px;top:150px;max-width:210px;background:#fff;border-radius:16px 16px 4px 16px;padding:10px 12px;font-size:13px;box-shadow:0 20px 40px -18px rgb(6 22 63/.5);border:1px solid var(--line)}.b-chat b{display:block;color:var(--brand-deep);font-size:12px}
        .v-browser{position:relative;overflow:visible!important}.v-browser .b-bar{border-radius:16px 16px 0 0}
        .b-article{margin:0 14px 14px;border-radius:10px;background:var(--tint);padding:10px 12px;font-size:13px;font-weight:600}.b-article em{font-style:normal;color:#fff;background:#0B7A43;border-radius:999px;padding:2px 8px;font-size:11px;margin-right:8px}
        .v-social{display:grid;grid-template-columns:1.15fr .8fr .95fr;gap:14px;align-items:end}
        .v-social>div{background:#fff;border-radius:16px;border:1px solid var(--line);overflow:hidden;box-shadow:0 30px 60px -30px rgb(6 22 63/.45);position:relative}
        .g-photo{display:block;height:200px;background:#DDE3EE center/cover;position:relative}
        .g-acct{display:flex;align-items:center;gap:8px;margin:0;padding:10px 12px;font-size:13px}.g-acct i{width:26px;height:26px;border-radius:50%;display:grid;place-items:center;background:var(--brand);color:#fff;font-style:normal;font-size:10px;font-weight:800}
        .g-acct small{margin-left:auto;color:var(--muted);font-size:11px}
        .g-tag{position:absolute;left:10px;bottom:10px;font-style:normal;font-size:11px;font-weight:800;letter-spacing:.06em;background:var(--gold);color:var(--navy);border-radius:6px;padding:4px 8px}
        .g-acts{margin:0;padding:8px 12px 2px;font-size:16px}.g-cap{display:block;padding:0 12px 12px;font-size:12px;color:var(--muted);line-height:1.4}.g-cap b{color:var(--ink)}
        .g-story{border-radius:22px!important}.g-story .g-photo{height:330px}
        .g-story .g-photo::after{content:"";position:absolute;inset:0;background:linear-gradient(transparent 55%,rgb(0 0 0/.65))}
        .g-bar{position:absolute;left:10px;right:10px;top:10px;height:3px;border-radius:3px;background:rgb(255 255 255/.4)}.g-bar i{display:block;width:40%;height:100%;border-radius:3px;background:#fff}
        .g-story b{position:absolute;left:12px;bottom:12px;color:#fff;font-size:14px;line-height:1.3;z-index:1}.g-story b small{font-weight:500;font-size:11px;opacity:.85}
        .g-play{position:absolute;left:50%;top:42%;width:50px;height:50px;margin:-25px 0 0 -25px;border-radius:50%;background:rgb(255 255 255/.92);z-index:1}.g-play::after{content:"";position:absolute;left:20px;top:15px;border-left:14px solid var(--navy);border-top:10px solid transparent;border-bottom:10px solid transparent}
        .g-staged .g-photo{height:220px}.g-staged em{position:absolute;top:10px;left:10px;font-style:normal;font-size:11px;font-weight:800;background:#fff;border-radius:999px;padding:4px 9px}.g-staged small{display:block;padding:10px 12px;font-size:12px;font-weight:600}
        @media (max-width:640px){.v-social{grid-template-columns:1fr 1fr}.g-staged{display:none}.d-q{position:static;margin-bottom:12px;max-width:none}.t-2{margin-left:0}.b-cards{grid-template-columns:1fr 1fr}.b-cards div:nth-child(3){display:none}}
        @media (max-width:640px){.s-app ul:not(.s-checks) li{grid-template-columns:1fr auto;}.s-app li .s-num,.s-app li .s-up,.s-app li .s-down{display:none}.s-toast{left:0;right:0}}
        ol.steps{counter-reset:s;list-style:none;padding:0;display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:18px}
        ol.steps li{counter-increment:s;background:var(--card);border:1px solid rgb(6 22 63/.07);border-radius:var(--radius);padding:26px;box-shadow:var(--shadow)}
        ol.steps li::before{content:counter(s);width:40px;height:40px;border-radius:12px;background:var(--navy);color:#fff;display:grid;place-items:center;font-weight:800;margin-bottom:16px}
        /* CT5: a post's stock photo and its credit */.post-photo{max-width:960px;margin:-40px auto 0;position:relative}.post-photo img{display:block;width:100%;height:auto;max-height:540px;object-fit:cover;border-radius:14px}.post-photo figcaption{margin-top:8px;font-size:14px;color:#5B6B86}.post-photo figcaption a{color:inherit}
        blockquote{margin:0;font-size:18px}.prose{max-width:72ch}.prose img{max-width:100%;height:auto}
        .cta-band{position:relative;overflow:hidden;background:var(--navy);color:#fff;border-radius:26px;padding:56px 48px;text-align:center}.cta-band .lead{margin-left:auto;margin-right:auto}
        .cta-band::after{content:"";position:absolute;right:-120px;bottom:-200px;width:520px;height:520px;border-radius:50%;background:var(--brand);opacity:.5;filter:blur(120px)}
        .cta-band>*{position:relative;z-index:1}.cta-band .lead{color:#C9D6F5}
        /* SITE1: the "what do you pay today" boxes line up: label on top, every input on the same line. */
        .savings{max-width:980px;margin:0 auto;text-align:center}.savings .lead{margin-left:auto;margin-right:auto}
        .savings .grid{grid-template-columns:repeat(auto-fit,minmax(200px,1fr));align-items:stretch;text-align:left;margin:8px 0 20px}
        .savings label{display:flex;flex-direction:column;justify-content:space-between;gap:8px;line-height:1.35;font-weight:600;font-size:15px}
        .savings input{border:1px solid #C9D2E3;border-radius:10px;background:#fff;font-family:inherit;width:100%;font-size:17px;padding:10px 12px;min-height:48px}
        .savings [data-savings-result]{margin:0 auto;font-weight:600;color:var(--ink)}
        .plans .includes{list-style:none;margin:14px 0 18px;padding:14px 0 0;border-top:1px solid var(--line);display:grid;gap:8px;font-size:15px;color:var(--ink)}
        .plans .includes li{display:grid;grid-template-columns:18px 1fr;gap:8px;line-height:1.4}
        .plans .includes li::before{content:"";width:18px;height:18px;margin-top:1px;border-radius:50%;background:#E6EEFF url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20' fill='%23155DFC'%3E%3Cpath d='M8.2 13.6 4.9 10.3l1.2-1.2 2.1 2.1 5.7-5.7 1.2 1.2z'/%3E%3C/svg%3E") center/14px no-repeat}
        .plans .includes .more{color:var(--muted)}.plans .includes .more::before{background:none}
        .plans.single{grid-template-columns:minmax(0,880px)}
        @media (min-width:641px){.plans.single .includes{grid-template-columns:1fr 1fr;column-gap:32px}.plans.single .card .btn{width:auto;align-self:flex-start;min-width:280px}}
        /* SITE1: language selector. */
        .preview{background:#fef3c7;color:#78350f;text-align:center;padding:8px;font-weight:700}
        @media (prefers-reduced-motion:reduce){*{transition:none!important;scroll-behavior:auto!important}}
    </style>
    @include('marketing::partials.chrome-css')
</head>
<body>
<a class="skip" href="#main">{{ $L === 'es' ? 'Ir al contenido' : 'Skip to content' }}</a>
@if ($preview)<div class="preview" role="status">{{ $L === 'es' ? 'Vista previa privada: aún no se publica' : 'Private preview: not published yet' }}</div>@endif
@include('marketing::partials.site-header')
<main id="main">
    @yield('content')
</main>
@include('marketing::partials.site-footer')
</body>
</html>
