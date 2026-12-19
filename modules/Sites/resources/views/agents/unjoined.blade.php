{{--
    B3 (broker feedback, Dec 2026): the page of an agent the state's records list under the brokerage who hasn't joined
    RightAlly yet. It reads like any agent's page (built from the public license record and the brokerage's details),
    and everything it brings in goes to the broker: calls go to the office, the form and the website assistant to the
    brokerage. The agent's own phone, email and photo appear only once they join. "Are you {name}?" (?claim=1) shows
    the agent what joining gives them, and how many people asked about them in the last 30 days. Grace period (Dec 2026):
    also the page of a joined agent with no seat once their grace period is over ($lapsed: "Choose my plan").
--}}
@extends('sites::layout')

@php
    $first = $agent['first_name'] !== '' ? $agent['first_name'] : $agent['name'];
    $initials = mb_strtoupper(collect(explode(' ', $agent['name']))->filter()->map(fn ($w) => mb_substr($w, 0, 1))->take(2)->implode(''));
    $tel = preg_replace('/[^0-9+]/', '', $phone);
    $place = \Modules\Sites\Content\DemoPhotos::url(\Modules\Sites\Content\StarterSite::cityPhoto((array) $site->info), 'card');
    $where = $area !== '' ? ' in '.$area : '';
    // Owner's request (Dec 2026): until the agent has a seat, the office's email and social media stand in for theirs.
    $officeEmail = (string) ($site->info['email'] ?? '');
    $officeSocial = \Modules\Sites\Content\SocialLinks::clean($site->info['social'] ?? []);
    $phoneIcon = '<svg aria-hidden="true" viewBox="0 0 24 24" width="20" height="20"><path fill="currentColor" d="M6.6 10.8a15.1 15.1 0 0 0 6.6 6.6l2.2-2.2a1 1 0 0 1 1-.25 11.4 11.4 0 0 0 3.6.57 1 1 0 0 1 1 1V20a1 1 0 0 1-1 1A17 17 0 0 1 3 4a1 1 0 0 1 1-1h3.5a1 1 0 0 1 1 1c0 1.25.2 2.45.57 3.6a1 1 0 0 1-.25 1z"/></svg>';
    $mailIcon = '<svg aria-hidden="true" viewBox="0 0 24 24" width="20" height="20"><path fill="currentColor" d="M4 4h16a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2zm8 7 8-5H4l8 5zm0 2L4 8v10h16V8l-8 5z"/></svg>';
@endphp

@section('content')
<main id="main" class="agent-page">
    @if ($claim)
        {{-- What the agent gets by joining (or choosing a plan): shown only on the claim link, never to visitors. --}}
        <section class="section claim-panel" aria-labelledby="claim-title">
            <div class="wrap claim-grid">
                <div class="claim-missed">
                    <p class="claim-kicker">{{ $lapsed ? 'Your plan' : 'Your page on '.$brokerageName."'s website" }}</p>
                    <h1 class="claim-title" id="claim-title">{{ $first }}, buyers and sellers are asking for you</h1>
                    <p class="claim-number"><strong>{{ $asked }}</strong> {{ $asked === 1 ? 'enquiry' : 'enquiries' }}</p>
                    <p class="claim-note">from your page and your website assistant in the last 30 days.
                        {{ $asked > 0 ? 'They went to your broker, not to you,' : 'Until you '.($lapsed ? 'choose a plan' : 'join').', every new one goes to your broker,' }}
                        because {{ $lapsed ? "you don't have a RightAlly plan" : "you haven't joined RightAlly" }} yet.</p>
                </div>
                <div class="claim-gets">
                    <h2 class="claim-gets-title">What you get{{ $lapsed ? ' back' : '' }}</h2>
                    <ul class="claim-list">
                        <li><strong>Your leads, straight to you.</strong> Every enquiry from this page and from your website assistant, with a text and email the moment it arrives.</li>
                        <li><strong>A page that sells you.</strong> Your photo, your own phone, email and social media, your story, listings and reviews, edited in minutes.</li>
                        <li><strong>Follow-up that runs itself.</strong> Your own CRM, reminders and AI help to answer fast and win more of those leads.</li>
                        <li><strong>Bookings in your calendar.</strong> Visitors pick a time you're free; it lands in Google or Outlook.</li>
                    </ul>
                    <p><a class="btn btn-primary" href="{{ $claimUrl }}">{{ $lapsed ? 'Choose my plan' : 'Join '.$brokerageName.' on RightAlly' }}</a></p>
                    <p class="claim-fine">Visitors never see this box. They see the page below.</p>
                </div>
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
                    @if ($tel !== '')<a class="btn btn-ghost agent-act" href="tel:{{ $tel }}">{!! $phoneIcon !!}<span>Call the office</span></a>@endif
                    @if ($officeEmail !== '')<a class="btn btn-ghost agent-act" href="mailto:{{ $officeEmail }}">{!! $mailIcon !!}<span>Email the office</span></a>@endif
                </div>
                @include('sites::partials.social-row', ['links' => $officeSocial, 'label' => 'Follow '.$brokerageName, 'who' => $brokerageName, 'me' => false])
                <p class="agent-more"><a href="/home-value">What is my home worth?</a> <a href="/homes">Search homes for sale</a></p>
                @if ($agent['sample'] ?? false)
                    <p class="agent-licence">Example profile, shown while {{ $brokerageName }} sets up its website. Messages go to the office.</p>
                @elseif ($agent['number'] !== '')
                    <p class="agent-licence">{{ $agent['state'] }} real estate license {{ $agent['number'] }}</p>
                @endif
                @unless ($claim || ($agent['sample'] ?? false))
                    <p class="agent-claim"><a href="/agents/{{ $agent['slug'] }}/claim" rel="nofollow">Are you {{ $first }}? Claim this page</a></p>
                @endunless
            </div>
        </div>
        @if ($tel !== '' || $officeEmail !== '')
            <nav class="agent-dock" aria-label="Contact the office">
                @if ($tel !== '')<a href="tel:{{ $tel }}" class="agent-dock-main">{!! $phoneIcon !!}<span>Call</span></a>@endif
                @if ($officeEmail !== '')<a href="mailto:{{ $officeEmail }}" @class(['agent-dock-main' => $tel === ''])>{!! $mailIcon !!}<span>Email</span></a>@endif
                <a href="#contact">{!! $mailIcon !!}<span>Message</span></a>
            </nav>
        @endif
    </section>

    <section class="section" aria-labelledby="about-title">
        <div class="wrap">
            <h2 class="section-title" id="about-title">About {{ $first }}</h2>
            <p class="lead">@if ($agent['sample'] ?? false)This is an example agent profile, so you can see how agent pages look.@else{{ $agent['name'] }} is a licensed real estate agent with {{ $brokerageName }}{{ $where }}.@endif Whether you are buying your first home, moving up or selling, {{ $first }} and the {{ $brokerageName }} team guide you through every step: pricing, showings, offers, inspections and closing.</p>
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

    @if (! empty($listings))
        {{-- The agent's homes for sale, in a row that slides sideways. --}}
        <section class="section" aria-labelledby="homes-title">
            <div class="wrap">
                <div class="section-head">
                    <h2 class="section-title" id="homes-title">{{ $first }}'s homes for sale</h2>
                    <a class="link-more" href="/homes">See all homes</a>
                </div>
                <ul class="cards cards-row" aria-label="{{ $first }}'s homes for sale">@include('sites::idx.cards', ['listings' => $listings])</ul>
            </div>
        </section>
    @endif

    <section class="section" aria-labelledby="contact">
        <div class="wrap">
            @include('sites::partials.lead-form', ['return' => $current, 'heading' => 'Work with '.$first, 'message' => '', 'button' => 'Send to '.$first."'s team"])
            @unless ($claim)
                <p class="fine">Are you {{ $first }}? <a href="/agents/{{ $agent['slug'] }}/claim" rel="nofollow">Make this page yours</a>.</p>
            @endunless
        </div>
    </section>
</main>
@endsection
