<div class="form-card" id="contact">
    @if ($sent)
        <p class="form-ok" role="status">Thank you. An agent will be in touch shortly.</p>
    @else
        @if (! empty($heading))<h2 class="form-title">{{ $heading }}</h2>@endif
        @if ($formError)<p class="form-error" role="alert">{{ $formError }}</p>@endif
        <form method="post" action="/_lead" data-lead novalidate>
            <label>Name <input name="name" required autocomplete="name" value="{{ ($old ?? [])['name'] ?? '' }}"></label>
            <label>Email <input type="email" name="email" autocomplete="email" value="{{ ($old ?? [])['email'] ?? '' }}"></label>
            <label>Mobile phone <input type="tel" name="phone" autocomplete="tel" value="{{ ($old ?? [])['phone'] ?? '' }}"></label>
            @if (empty($listing))
                <label>I'm looking to
                    @php($chosen = ($old['intent'] ?? '') !== '' ? $old['intent'] : ($intent ?? ''))
                    <select name="intent"><option value="">Choose…</option>@foreach (['buy' => 'Buy', 'sell' => 'Sell', 'rent' => 'Rent'] as $v => $label)<option value="{{ $v }}" @selected($chosen === $v)>{{ $label }}</option>@endforeach</select>
                </label>
            @else
                <input type="hidden" name="intent" value="buy"><input type="hidden" name="listing" value="{{ $listing }}">
            @endif
            <label>Message <textarea name="message" rows="4">{{ ($old ?? [])['message'] ?? ($message ?? '') }}</textarea></label>
            <label class="consent"><input type="checkbox" name="sms_consent" value="1"> <span>{{ $consent }}</span></label>
            <div class="hp" aria-hidden="true"><label>Leave empty <input name="website" tabindex="-1" autocomplete="off"></label></div>
            <input type="hidden" name="first_referrer"><input type="hidden" name="landing_url"><input type="hidden" name="vid" data-vid>@if (! empty($chrome['agent']))<input type="hidden" name="agent" value="{{ $chrome['agent']['ulid'] }}">@endif
            <input type="hidden" name="return" value="{{ $return }}"><input type="hidden" name="t" value="{{ $t }}">
            @include('core::bot-check', ['bot' => $bot ?? app(\Modules\Core\Security\BotProtection::class)->widget(app(\Modules\Core\Tenancy\TenantContext::class)->idOrNull())])
            <button class="btn btn-primary" type="submit">{{ $button ?? 'Send' }}</button>
        </form>
    @endif
</div>
