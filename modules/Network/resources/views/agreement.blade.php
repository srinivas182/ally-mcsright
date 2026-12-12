{{-- The referral agreement for a referral to an agent outside RightAlly (owner's request, Dec 2026), ready to print. --}}
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>Referral agreement: {{ $a['client'] }}</title>
<style>
    body { font: 17px/1.6 Georgia, 'Times New Roman', serif; color: #111; max-width: 46rem; margin: 2rem auto; padding: 0 1.25rem; }
    h1 { font-size: 1.6rem; margin: 0 0 .25rem; } .muted { color: #555; }
    dl { display: grid; grid-template-columns: 12rem 1fr; gap: .4rem 1rem; } dt { font-weight: 700; }
    .sign { display: grid; grid-template-columns: 1fr 1fr; gap: 2rem; margin-top: 3rem; } .line { border-top: 1px solid #111; padding-top: .3rem; }
    .print { margin: 1rem 0; font: 600 16px system-ui; padding: .6rem 1rem; } @media print { .print { display: none; } }
</style>
</head>
<body>
<button class="print" type="button" onclick="window.print()">Print or save as PDF</button>
<h1>Referral agreement</h1>
<p class="muted">Approved by {{ $a['broker'] }} on {{ $a['approved_on'] }}</p>
<dl>
    <dt>Referring brokerage</dt><dd>{{ $a['brokerage'] }}</dd>
    <dt>Referring agent</dt><dd>{{ $a['agent'] }}@if ($a['agent_email']) ({{ $a['agent_email'] }})@endif</dd>
    <dt>Receiving agent</dt><dd>{{ $a['to_name'] }}@if ($a['to_licence']), license {{ $a['to_state'] }} {{ $a['to_licence'] }}@endif</dd>
    <dt>Receiving brokerage</dt><dd>{{ $a['to_brokerage'] }}</dd>
    <dt>Client</dt><dd>{{ $a['client'] }}, {{ $a['side'] === 'buyer' ? 'buying' : 'selling' }} in {{ $a['area'] }}</dd>
    @if ($a['needs'])<dt>What they need</dt><dd>{{ $a['needs'] }}</dd>@endif
    <dt>Referral fee</dt><dd>{{ $a['fee'] }} of the receiving agent's side of the commission</dd>
</dl>
<p>If the client buys or sells through the receiving agent within twelve months of this referral, the receiving brokerage pays the referral fee to {{ $a['brokerage'] }} at closing. The fee is paid brokerage to brokerage, never to an agent directly. Both brokers should check this agreement meets their state's rules before signing.</p>
<div class="sign">
    <div><p class="line">For {{ $a['brokerage'] }} (broker)</p></div>
    <div><p class="line">For {{ $a['to_brokerage'] }} (broker)</p></div>
</div>
</body>
</html>
