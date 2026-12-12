{{--
    Dec 2026: "Are you {name}? Claim this page". An agent who hasn't joined proves it is them: the license number on the
    state's record, then a code emailed to them. A joined agent without a plan signs in and chooses one.
--}}
@extends('sites::layout')

@php($first = $agent['first_name'] !== '' ? $agent['first_name'] : $agent['name'])

@section('content')
<main id="main" class="section claim-page">
    <div class="wrap contact-grid">
        <div>
            <h1 class="section-title">Are you {{ $agent['name'] }}?</h1>
            <p class="answer">Make this page yours. Buyers and sellers who contact you here will come straight to you, not to the office.</p>
            <ul class="contact-facts">
                <li>Your own photo, phone, email and story on the page</li>
                <li>Every enquiry sent to you by text and email</li>
                <li>Takes about 5 minutes</li>
            </ul>
        </div>
        <div class="form-card" id="claim">
            @if ($formError)<p class="form-error" role="alert">{{ $formError }}</p>@endif
            @if ($lapsed)
                <p>You already have an account with {{ $site->displayName() }}. Sign in and choose a plan, and this page is yours again.</p>
                <p><a class="btn btn-primary" href="{{ $plansUrl }}">Sign in and choose my plan</a></p>
            @elseif ($email)
                <form method="post" action="/_claim/verify">
                    <p>We emailed a 6-digit code to <strong>{{ $email }}</strong>. It works for 15 minutes.</p>
                    <label>Code <input name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9 ]{6,7}"></label>
                    <input type="hidden" name="slug" value="{{ $agent['slug'] }}"><input type="hidden" name="e" value="{{ $e }}">
                    <button class="btn btn-primary" type="submit">Confirm</button>
                    <p class="fine"><a href="{{ $current }}">Use a different email</a></p>
                </form>
            @else
                <form method="post" action="/_claim/start">
                    <label>Your license number <input name="licence" required autocomplete="off" placeholder="As on your {{ $agent['state'] ?: 'state' }} license"></label>
                    <label>Your email <input type="email" name="email" required autocomplete="email"></label>
                    <div class="hp" aria-hidden="true"><label>Leave empty <input name="website" tabindex="-1" autocomplete="off"></label></div>
                    <input type="hidden" name="slug" value="{{ $agent['slug'] }}">
                    <button class="btn btn-primary" type="submit">Email me a code</button>
                    <p class="fine">We check the number against the state's license record for {{ $agent['name'] }}.</p>
                </form>
            @endif
        </div>
    </div>
</main>
@endsection
