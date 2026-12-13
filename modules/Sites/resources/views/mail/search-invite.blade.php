<!DOCTYPE html>
<html lang="en"><body style="font-family: -apple-system, Segoe UI, Roboto, sans-serif; color: #0f172a; padding: 24px; line-height: 1.5;">
<p>Hi {{ $first !== '' ? $first : 'there' }},</p>
@if ($note !== '')<p>{{ $note }}</p>@else<p>I've set up a home search for you. You'll see every home for sale from the MLS, updated through the day, and you can save the ones you like so we can talk about them.</p>@endif
<p style="margin: 24px 0;"><a href="{{ $link }}" style="background: #1d4ed8; color: #ffffff; padding: 12px 20px; border-radius: 8px; text-decoration: none; font-weight: 600;">Start my home search</a></p>
<p>The button signs you in on this phone or computer, so there's no password to remember. It works for {{ $days }} days; after that you can sign in with your email any time.</p>
<p>{{ $agent }}@if ($brokerage !== '')<br>{{ $brokerage }}@endif</p>
<p style="font-size: 12px; color: #64748b;">You're getting this because {{ $agent }} sent it to you personally. Please don't forward it: the button signs in as you.</p>
</body></html>
