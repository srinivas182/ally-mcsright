{{--
    B3 (broker feedback, Dec 2026): the page of an agent the state's records list under the brokerage who hasn't joined
    RightAlly yet. It reads like any agent's page (built from the public license record and the brokerage's details),
    and everything it brings in goes to the broker: calls go to the office, the form and the website assistant to the
    brokerage. The agent's own phone, email and photo appear only once they join. "Are you {name}?" (?claim=1) shows
    the agent what joining gives them, and how many people asked about them in the last 30 days.
--}}
@extends('sites::layout')

@php
    $first = $agent['first_name'] !== '' ? $agent['first_name'] : $agent['name'];
    $initials = mb_strtoupper(collect(explode(' ', $agent['name']))->filter()->map(fn ($w) => mb_substr($w, 0, 1))->take(2)->implode(''));
    $tel = preg_replace('/[^0-9+]/', '', $phone);
    $place = \Modules\Sites\Content\DemoPhotos::url(\Modules\Sites\Content\StarterSite::cityPhoto((array) $site->info), 'card');
    $where = $area !== '' ? ' in '.$area : '';
@endphp

@section('content')
<main id="main">
    @if ($claim)
        {{-- What the agent gets by joining: shown only on the claim link, never to visitors. --}}
        <section class="section claim-panel" aria-labelledby="claim-title">
            <div class="wrap">
                <h1 class="section-title" id="claim-title">{{ $first }}, this is your page on {{ $brokerageName }}'s website</h1>
                @if ($asked > 0)
                    <p class="lead"><strong>{{ $asked }} {{ $asked === 1 ? 'person' : 'people' }} asked about working with you in the last 30 days.</strong> Their enquiries went to your broker, because you haven't joined yet.</p>
                @else
                    <p class="lead">Buyers and sellers find you here. Until you join, their enquiries go to your broker.</p>
                @endif
                <ul class="feature-list">
                    <li>Every enquiry from your page, and from your website assistant, comes straight to you.</li>
                    <li>Your photo, your story, your listings and reviews, edited in minutes.</li>
                    <li>Your own CRM, follow-ups and AI help to win more of those leads.</li>
                </ul>
                <p><a class="btn btn-primary" href="/join-us">Join {{ $brokerageName }} on RightAlly</a></p>
            </div>
        </section>
    @endif

    <section class="agent-hero" aria-labelledby="agent-name">
        <div class="wrap agent-hero-grid">
            <figure class="agent-portrait agent-portrait-place">
                @if ($place)<img class="agent-place" src="{{ $place }}" alt="" width="640" height="800" fetchpriority="high">@endif
                <span class="agent-monogram" aria-hidden="true">{{ $initials }}</span>
            </figure>
            <div class="agent-intro">
                <p class="agent-role">Real estate agent with <strong>{{ $brokerageName }}</strong></p>
                <h1 class="agent-name" id="agent-name">{{ $agent['name'] }}</h1>
                <p class="agent-tagline">Helping people buy and sell homes{{ $where }}, from the first look to the keys.</p>
                <div class="agent-actions">
                    <a class="btn btn-primary agent-act" href="#contact"><span>Work with {{ $first }}</span></a>
                    @if ($tel !== '')<a class="btn btn-ghost agent-act" href="tel:{{ $tel }}"><span>Call the office</span></a>@endif
                </div>
                <p class="agent-more"><a href="/home-value">What is my home worth?</a> <a href="/homes">Search homes for sale</a></p>
                <p class="agent-licence">{{ $agent['state'] }} real estate license {{ $agent['number'] }}</p>
            </div>
        </div>
    </section>

    <section class="section" aria-labelledby="about-title">
        <div class="wrap">
            <h2 class="section-title" id="about-title">About {{ $first }}</h2>
            <p class="lead">{{ $agent['name'] }} is a licensed real estate agent with {{ $brokerageName }}{{ $where }}. Whether you are buying your first home, moving up or selling, {{ $first }} and the {{ $brokerageName }} team guide you through every step: pricing, showings, offers, inspections and closing.</p>
        </div>
    </section>

    <section class="section" aria-labelledby="help-title">
        <div class="wrap">
            <h2 class="section-title" id="help-title">How {{ $first }} can help</h2>
            <div class="features">
                <div class="feature"><h3>Buying a home</h3><p>Homes that fit what you want, tours that fit your week, and an offer that stands out.</p><p><a href="/homes">Search homes</a></p></div>
                <div class="feature"><h3>Selling a home</h3><p>A price based on what is actually selling nearby, and marketing that brings serious buyers.</p><p><a href="/home-value">Get your home's value</a></p></div>
                <div class="feature"><h3>Questions first?</h3><p>Not ready to move yet? Ask anything: there is no pressure and no cost to talk.</p><p><a href="#contact">Send a message</a></p></div>
            </div>
        </div>
    </section>

    <section class="section" aria-labelledby="contact">
        <div class="wrap">
            @include('sites::partials.lead-form', ['return' => $current, 'heading' => 'Work with '.$first, 'message' => '', 'button' => 'Send to '.$first."'s team"])
            @unless ($claim)
                <p class="fine">Are you {{ $first }}? <a href="{{ $current }}?claim=1" rel="nofollow">Make this page yours</a>.</p>
            @endunless
        </div>
    </section>
</main>
@endsection
