{{--
    SU1: the RightAlly address field, checked while it is typed: free, taken (with a suggestion) or not allowed.
    Params: $value, $hint, $from (the name of the field it is suggested from, e.g. "brokerage"), $example.
--}}
{{-- Week-1 fix (Dec 2026): one address everywhere in sign-up: the website's, as the review step and welcome page show it. --}}
@php($siteDomain = (string) config('sites.platform_domain'))
@php($officeDomain = (string) config('core.platform_domain'))
<label>Your website address
    <span style="display:flex;align-items:center;gap:6px"><input type="text" name="slug" id="slug" required maxlength="40" value="{{ $value }}" pattern="[a-z0-9\-]+" title="Small letters, numbers and dashes only" autocapitalize="none" autocomplete="off" spellcheck="false" aria-describedby="slug-help slug-status" @error('slug') aria-invalid="true" @enderror> <span class="muted">.{{ $siteDomain }}</span></span>
    <span id="slug-status" class="small slug-status" role="status" aria-live="polite"></span>
    @error('slug')<span class="error" role="alert">{{ $message }}</span>@enderror
    <span id="slug-help" class="muted small" style="font-weight:400">{{ $hint }}@if ($officeDomain !== '' && $officeDomain !== $siteDomain) You and your agents sign in at the same name on .{{ $officeDomain }}.@endif</span>
</label>
<script nonce="{{ Vite::cspNonce() }}">
(function () {
    var input = document.getElementById('slug'), out = document.getElementById('slug-status'); if (!input) return;
    var from = document.querySelector('[name="{{ $from }}"]'), touched = input.value !== '', timer = null, last = '';
    function suggest(name) { return name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 40); }
    function show(ok, text, suggestion) {
        out.className = 'small slug-status ' + (ok ? 'ok' : 'bad');
        // A taken or not-allowed address can't be sent: the form stops on it and the button is greyed out.
        input.setCustomValidity(ok ? '' : text);
        if (input.form) input.form.querySelectorAll('[type="submit"]').forEach(function (b) { b.disabled = !ok; b.title = ok ? '' : 'Choose a free address first'; });
        out.textContent = (ok ? '✓ ' : '✗ ') + text;
        if (suggestion) {
            var b = document.createElement('button'); b.type = 'button'; b.className = 'linkish'; b.textContent = 'Use ' + suggestion;
            b.addEventListener('click', function () { input.value = suggestion; touched = true; check(); });
            out.appendChild(document.createTextNode(' ')); out.appendChild(b);
        }
    }
    function check() {
        var slug = input.value.trim().toLowerCase();
        if (slug === '') { out.textContent = ''; return; }
        if (slug === last) return; last = slug;
        clearTimeout(timer);
        timer = setTimeout(function () {
            // The email field comes after this one on the page: look it up now, not when the script first runs.
            var mail = input.form ? input.form.querySelector('[name="owner_email"], [name="email"]') : null;
            fetch('/start/address?slug=' + encodeURIComponent(slug) + (mail && mail.value ? '&email=' + encodeURIComponent(mail.value) : ''), { headers: { Accept: 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (d) { if (input.value.trim().toLowerCase() !== slug) return; d.ok ? show(true, d.host + ' is free.') : show(false, d.message, d.suggestion); })
                .catch(function () { out.textContent = ''; });
        }, 350);
    }
    input.addEventListener('input', function () { touched = true; input.value = input.value.toLowerCase(); check(); });
    if (from) from.addEventListener('input', function () { if (!touched) { input.value = suggest(from.value); last = ''; check(); } });
    check();
})();
</script>
