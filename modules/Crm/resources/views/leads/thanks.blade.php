<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Thank you | {{ $brokerage }}</title>
    {{-- QA 28 Dec (N015): the brokerage's look, its phone and a way back to its website. --}}
    <style>
        :root { color-scheme: light dark; --bg: #f8fafc; --card: #fff; --text: #0f172a; --muted: #475569; --line: #cbd5e1; --accent: {{ $colour ?? '#0f172a' }}; }
        @media (prefers-color-scheme: dark) { :root { --bg: #020617; --card: #0f172a; --text: #f1f5f9; --muted: #94a3b8; --line: #334155; } }
        body { font-family: system-ui, sans-serif; display: grid; place-items: center; min-height: 100vh; margin: 0; background: var(--bg); color: var(--text); }
        main { max-width: 32rem; margin: 1rem; padding: 2rem 1.5rem; text-align: center; background: var(--card); border: 1px solid var(--line); border-top: 6px solid var(--accent); border-radius: .75rem; }
        img { max-height: 64px; max-width: 220px; object-fit: contain; margin-bottom: 1rem; }
        h1 { margin: 0 0 .5rem; }
        p { color: var(--muted); line-height: 1.6; font-size: 1.05rem; }
        a { color: inherit; font-weight: 600; }
        .button { display: inline-block; margin-top: .75rem; padding: .7rem 1.2rem; border-radius: .5rem; background: var(--accent); color: #fff; text-decoration: none; }
    </style>
</head>
<body>
<main>
    @if ($logo)
        <img src="{{ $logo }}" alt="{{ $brokerage }}">
    @endif
    <h1>Thank you</h1>
    <p>An agent from {{ $brokerage }} will be in touch shortly.</p>
    @if ($phone)
        <p>Need us sooner? Call <a href="tel:{{ preg_replace('/[^0-9+]/', '', $phone) }}">{{ $phone }}</a>.</p>
    @endif
    @if ($website)
        <a class="button" href="{{ $website }}">Back to {{ $brokerage }}'s website</a>
    @endif
</main>
</body>
</html>
