{{--
    "Refer a friend to {agent}" (owner's request, Dec 2026): a past client introduces a friend. The friend arrives in the
    agent's CRM as a lead marked "Referred by …"; texts are never switched on for the friend from here (TCPA).
--}}
@extends('sites::layout')

@section('content')
<main id="main" class="section refer">
    <div class="wrap contact-grid" id="refer">
        <div>
            <h1 class="section-title">Refer a friend to {{ $first }}</h1>
            <p class="answer">Know someone thinking of buying or selling a home? Send their details and {{ $first }} will get in touch, saying you sent them.</p>
            <ul class="contact-facts">
                <li>{{ $first }} thanks you personally</li>
                <li>Your friend is contacted once, politely, and never added to text messages without their say-so</li>
                <li>Your details go only to {{ $agentName }} at {{ $site->displayName() }}</li>
            </ul>
        </div>
        <div class="form-card">
            @if ($sent)
                <p class="form-ok" role="status">Thank you. {{ $first }} will be in touch with your friend soon.</p>
            @else
                @if ($formError)<p class="form-error" role="alert">{{ $formError }}</p>@endif
                <form method="post" action="/_refer" data-lead>
                    @if (! empty($chrome['agent']))<input type="hidden" name="agent" value="{{ $chrome['agent']['ulid'] }}">@endif
                    <fieldset>
                        <legend>Your friend</legend>
                        <label>Name <input name="friend_name" required></label>
                        <label>Email <input type="email" name="friend_email"></label>
                        <label>Mobile phone <input type="tel" name="friend_phone"></label>
                        <label>Anything {{ $first }} should know? <textarea name="note" rows="3" placeholder="For example: moving to the area in the spring, looking for 3 bedrooms"></textarea></label>
                    </fieldset>
                    <fieldset>
                        <legend>You</legend>
                        <label>Name <input name="you_name" required autocomplete="name"></label>
                        <label>Email <input type="email" name="you_email" autocomplete="email"></label>
                        <label>Mobile phone <input type="tel" name="you_phone" autocomplete="tel"></label>
                    </fieldset>
                    <label class="consent"><input type="checkbox" name="friend_ok" value="1" required> <span>My friend is happy for {{ $first }} to contact them.</span></label>
                    <div class="hp" aria-hidden="true"><label>Leave empty <input name="website" tabindex="-1" autocomplete="off"></label></div>
                    <input type="hidden" name="t" value="{{ $t }}">
                    @include('core::bot-check', ['bot' => $bot ?? null])
                    <button class="btn btn-primary" type="submit">Send to {{ $first }}</button>
                </form>
            @endif
        </div>
    </div>
</main>
@endsection
