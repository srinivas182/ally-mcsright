{{-- Dec 2026: a one-to-one email with the sender's signature under it. The message is plain text (escaped); the signature
     is built by the brand kit from inline-styled tables only. --}}
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"></head>
<body style="margin:0;padding:16px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#222">
<div style="white-space:pre-line">{{ $body }}</div>
<div style="margin-top:20px">{!! $signature !!}</div>
</body></html>
