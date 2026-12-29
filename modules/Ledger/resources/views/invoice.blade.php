<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>Invoice {{ $inv['number'] }}</title>
<style>
    body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 12px; color: #111; }
    h1 { font-size: 22px; margin: 0 0 4px; }
    .muted { color: #555; }
    table { width: 100%; border-collapse: collapse; margin-top: 18px; }
    th, td { padding: 8px 6px; border-bottom: 1px solid #ddd; text-align: left; }
    td.amt, th.amt { text-align: right; }
    .total td { font-weight: bold; font-size: 14px; border-bottom: 0; }
    .head { width: 100%; }
    .head td { border: 0; vertical-align: top; padding: 0; }
</style>
</head>
<body>
<table class="head"><tr>
    <td>@if (! empty($from['logo']))<img src="{{ $from['logo'] }}" alt="" style="max-height:48px;max-width:180px;margin-bottom:6px"><br>@endif<h1>{{ $brokerage }}</h1>
        <div class="muted">@if (! empty($from['street'])){{ $from['street'] }}<br>@endif @if (! empty($from['city'])){{ $from['city'] }}<br>@endif @if (! empty($from['phone'])){{ $from['phone'] }}@endif @if (! empty($from['phone']) && ! empty($from['email'])) · @endif @if (! empty($from['email'])){{ $from['email'] }}@endif</div></td>
    <td style="text-align:right"><strong>Invoice {{ $inv['number'] }}</strong><br>Issued {{ $inv['issue_date'] ? \Carbon\CarbonImmutable::parse($inv['issue_date'])->format('m/d/Y') : '' }}<br>Due {{ $inv['due_date'] ? \Carbon\CarbonImmutable::parse($inv['due_date'])->format('m/d/Y') : '' }}@if ($inv['status'] === 'paid')<br><strong>Paid {{ $inv['paid_on'] ? \Carbon\CarbonImmutable::parse($inv['paid_on'])->format('m/d/Y') : '' }}</strong>@endif</td>
</tr></table>
<p style="margin-top:18px"><span class="muted">Bill to</span><br><strong>{{ $inv['customer'] }}</strong>@if ($inv['customer_address'])<br>{!! nl2br(e($inv['customer_address'])) !!}@endif @if ($inv['customer_email'])<br>{{ $inv['customer_email'] }}@endif</p>
<table>
    <thead><tr><th>Description</th><th class="amt">Amount</th></tr></thead>
    <tbody>
        @foreach ($inv['lines'] as $l)<tr><td>{{ $l['description'] }}</td><td class="amt">${{ number_format($l['cents'] / 100, 2) }}</td></tr>@endforeach
        <tr class="total"><td>Total</td><td class="amt">${{ number_format($inv['total_cents'] / 100, 2) }}</td></tr>
    </tbody>
</table>
@if ($inv['memo'])<p class="muted">{{ $inv['memo'] }}</p>@endif
<p style="margin-top:24px"><strong>How to pay</strong><br>Pay {{ $brokerage }} by the due date and include invoice number {{ $inv['number'] }}.@if (! empty($from['phone']) || ! empty($from['email'])) Questions about this invoice: {{ trim(($from['phone'] ?? '').' '.(! empty($from['phone']) && ! empty($from['email']) ? 'or ' : '').($from['email'] ?? '')) }}.@endif</p>
<p class="muted">For your safety, we never send bank or wiring details by email or on an invoice. If you get payment instructions that look different, call us on a number you already know before you pay.</p>
</body>
</html>
