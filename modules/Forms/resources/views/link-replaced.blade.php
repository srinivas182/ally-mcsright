<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>This signing link has changed | {{ $brokerage }}</title>
    <style>
        body { font-family: system-ui, sans-serif; display: grid; place-items: center; min-height: 100vh; margin: 0; background: #f8fafc; color: #0f172a; }
        main { max-width: 32rem; margin: 1rem; padding: 2rem 1.5rem; background: #fff; border: 1px solid #cbd5e1; border-top: 6px solid {{ preg_match('/^#[0-9a-fA-F]{6}$/', (string) $color) === 1 ? $color : '#0f172a' }}; border-radius: .75rem; }
        img { max-height: 56px; max-width: 200px; object-fit: contain; }
        p { color: #475569; line-height: 1.6; font-size: 1.05rem; }
    </style>
</head>
<body>
<main>
    @if ($logo)<img src="{{ $logo }}" alt="{{ $brokerage }}">@endif
    <h1>This signing link has changed</h1>
    <p>A newer email with a new "Review and sign" link was sent to you (a reminder, or a new copy from your agent). Please use the most recent email from {{ $brokerage }}.</p>
    <p>Can't find it? Ask your agent to send it again. For your safety, each link works only until a new one is sent.</p>
</main>
</body>
</html>
