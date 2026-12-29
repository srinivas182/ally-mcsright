{{--
    LP1 / LV1 (after IDX7, SU3): the license and the MLS boards, in two blocks.
    1. Where they hold a real estate license: every state RightAlly works in, and the license number for each ticked
       state (required; checked against the state's records when they continue; B1: only an active license signs up).
       B2: a brokerage run as a company also gives the company's brokerage license for each state.
    2. Their MLS boards, under each ticked state that has boards. Boards are optional: without one, the website is a
       professional landing page (no listings) until a board is added. One board is included in the price; each extra
       board adds its own monthly fee.
    Works without JavaScript (every state's panel is shown); the small script shows a state's panel once it is ticked
    and adds up the total.
--}}
@php
    $usd = fn (int $c) => \Modules\Billing\HealthCheck\HealthScore::usd($c);
    $picked = array_map('strval', (array) old('boards', $prefillBoards ?? []));
    $allStates = $signupStates ?? [];
    $byState = [];
    foreach ($idxBoards ?? [] as $b) {
        foreach ((array) ($b['states'] ?? [$b['state']]) as $st) {
            $byState[$st][] = $b;
        }
    }
    $allSaved = collect((array) json_decode((string) ($draft->licences ?? $draft->licenses ?? '[]'), true))->filter(fn ($l) => is_array($l));
    $savedLicences = $allSaved->filter(fn ($l) => ($l['kind'] ?? '') !== 'company')->keyBy('state');
    $savedCompany = $allSaved->filter(fn ($l) => ($l['kind'] ?? '') === 'company')->keyBy('state');
    $companyNumbers = (array) old('company_numbers', $savedCompany->map(fn ($l) => (string) ($l['number'] ?? ''))->all());
    $isCompany = (string) old('company', $savedCompany->isNotEmpty() ? 'yes' : ($allSaved->isNotEmpty() ? 'no' : ''));
    $solo = $solo ?? false;
    $numbers = (array) old('licence_numbers', $savedLicences->map(fn ($l) => (string) ($l['number'] ?? ''))->all());
    $licensed = array_map('strval', (array) old('licence_states', $savedLicences->keys()->all() ?: array_keys(array_filter($byState, fn ($list) => collect($list)->contains(fn ($b) => in_array($b['ulid'], $picked, true))))));
@endphp
@if (! empty($allStates))
<div id="idx-boards">
<fieldset id="idx-licence"><legend>Your real estate license</legend>
    <p class="muted small">Tick every state you hold a license in, and type the license number. We check it in the state's public records before you pay: <strong>an active license is required to sign up</strong>. MLS boards can be added in states where your license is active.</p>
    @unless ($solo)
        {{-- B2: a brokerage run as a company has its own brokerage license, besides the designated broker's. --}}
        <div class="company-q" role="radiogroup" aria-labelledby="company-q-label">
            <p id="company-q-label"><strong>Do you run your brokerage as a company (LLC, Inc or partnership)?</strong></p>
            <label><input type="radio" name="company" value="yes" data-company required @checked($isCompany === 'yes')> Yes, it is a company with its own brokerage license</label>
            <label><input type="radio" name="company" value="no" data-company @checked($isCompany === 'no')> No, I work under my own broker license</label>
            @error('company')<p class="error" role="alert">{{ $message }}</p>@enderror
        </div>
    @endunless
    <div class="choices" role="group" aria-label="States where you hold a license" style="grid-template-columns:repeat(auto-fit,minmax(170px,1fr))">
        @foreach ($allStates as $code => $stateName)
            <label><input type="checkbox" name="licence_states[]" data-idx-state value="{{ $code }}" @checked(in_array($code, $licensed, true))> {{ $stateName }}</label>
        @endforeach
    </div>
    @error('licence_states')<p class="error" role="alert">{{ $message }}</p>@enderror
    @foreach ($allStates as $code => $stateName)
        <div class="board-group" data-idx-group="{{ $code }}">
            <label>{{ $solo ? $stateName.' license number' : 'Your '.$stateName.' broker license number' }}
                <input type="text" name="licence_numbers[{{ $code }}]" value="{{ $numbers[$code] ?? '' }}" maxlength="40" autocomplete="off" spellcheck="false" style="max-width:280px" @error('licence_numbers.'.$code) aria-invalid="true" @enderror>
            </label>
            @error('licence_numbers.'.$code)<p class="error" role="alert">{{ $message }}</p>@enderror
            {{-- Name check (Dec 2026): the name on this license, next to the name typed above. --}}
            <div class="card small" data-name-check="{{ $code }}" hidden></div>
            @unless ($solo)
                <label data-company-field>Your company's {{ $stateName }} brokerage license number
                    <input type="text" name="company_numbers[{{ $code }}]" value="{{ $companyNumbers[$code] ?? '' }}" maxlength="40" autocomplete="off" spellcheck="false" style="max-width:280px" @error('company_numbers.'.$code) aria-invalid="true" @enderror>
                </label>
                @error('company_numbers.'.$code)<p class="error" role="alert">{{ $message }}</p>@enderror
                {{-- Dec 2026: the name on this company license, next to the brokerage name typed above. --}}
                <div class="card small" data-firm-check="{{ $code }}" hidden></div>
            @endunless
        </div>
    @endforeach
</fieldset>

<fieldset id="idx-board-list"><legend>Your MLS boards (for listings on your website)</legend>
    <p class="muted small"><strong>One board is included in the price.</strong> Each extra board adds the fee shown, every month. No board yet? You can skip this: your website starts as a professional landing page, and home search and listings switch on when you add a board in Settings › MLS.</p>
    <p class="card small" data-idx-none>Tick a state above and its MLS boards appear here.</p>
    @foreach ($allStates as $code => $stateName)
        <div class="board-group" data-idx-group="{{ $code }}">
            <p class="board-group-title"><strong>{{ $stateName }}</strong></p>
            @if (! empty($byState[$code]))
                <div class="choices" role="group" aria-label="MLS boards in {{ $stateName }}">
                    @foreach ($byState[$code] as $b)
                        <label><input type="checkbox" name="boards[]" value="{{ $b['ulid'] }}" data-fee="{{ (int) $b['fee_cents'] }}" @checked(in_array($b['ulid'], $picked, true))>
                            <span>{{ $b['name'] }} @if ($b['region'])<span class="muted small">({{ $b['region'] }})</span>@endif<br>
                            <span class="muted small"><span data-board-price data-extra="{{ $usd((int) $b['fee_cents']) }} a month as an extra board.">Your first board is included in your plan; any other board is {{ $usd((int) $b['fee_cents']) }} a month.</span> Approval usually takes {{ $b['approval'] }}.</span></span>
                        </label>
                    @endforeach
                </div>
            @else
                <p class="card small">We don't connect to an MLS board in {{ $stateName }} yet, so your website starts as a professional landing page about you, without listings. We add home search as soon as a board here is connected.</p>
            @endif
        </div>
    @endforeach
    <p class="card small" id="idx-total" role="status" aria-live="polite">No boards ticked yet.</p>
    <p class="muted small">Your board is not listed? Sign up without it, then choose "My board isn’t listed" in Settings › MLS and we will add it. After you pay, we prepare each board's paperwork for you to sign. Until the board approves, your website shows sample listings, clearly marked.</p>
</fieldset>
</div>
<style nonce="{{ Vite::cspNonce() }}">
    .company-q{display:grid;gap:6px;margin:6px 0 14px}
    .company-q p{margin:0}
    .company-q label{display:flex;gap:8px;align-items:center;font-weight:400}
</style>
<script nonce="{{ Vite::cspNonce() }}">
(function () {
    // B2: the company's license number shows only when they run the brokerage as a company.
    var radios = document.querySelectorAll('[data-company]');
    function sync() {
        var yes = Array.prototype.some.call(radios, function (r) { return r.checked && r.value === 'yes'; });
        document.querySelectorAll('[data-company-field]').forEach(function (f) { f.hidden = !yes; });
    }
    radios.forEach(function (r) { r.addEventListener('change', sync); }); sync();
})();
(function () {
    var box = document.getElementById('idx-boards'); if (!box) return;
    var money = function (c) { return '$' + Math.round(c / 100).toLocaleString('en-US'); };
    function update(e) {
        // A board that serves two states is listed under both: keep both copies in step.
        if (e && e.target && e.target.name === 'boards[]') {
            box.querySelectorAll('input[name="boards[]"][value="' + e.target.value + '"]').forEach(function (i) { i.checked = e.target.checked; });
        }
        var states = Array.prototype.map.call(box.querySelectorAll('[data-idx-state]:checked'), function (i) { return i.value; });
        box.querySelectorAll('[data-idx-group]').forEach(function (g) {
            var on = states.indexOf(g.getAttribute('data-idx-group')) !== -1;
            g.hidden = !on;
            if (!on) { g.querySelectorAll('input[name="boards[]"]').forEach(function (i) {
                var elsewhere = Array.prototype.some.call(box.querySelectorAll('[data-idx-group]:not([hidden]) input[value="' + i.value + '"]'), function (x) { return x !== i; });
                if (!elsewhere) { i.checked = false; }
            }); }
        });
        box.querySelector('[data-idx-none]').hidden = states.length > 0;
        box.querySelector('#idx-total').hidden = states.length === 0;
        var seen = {}, fees = [];
        box.querySelectorAll('input[name="boards[]"]:checked').forEach(function (i) { if (!seen[i.value]) { seen[i.value] = 1; fees.push(+i.getAttribute('data-fee')); } });
        fees.sort(function (a, b) { return b - a; });
        // QA 28 Dec (N001, N003): the board that is included says so; only the others show their monthly fee.
        var included = null;
        box.querySelectorAll('input[name="boards[]"]:checked').forEach(function (i) { if (included === null && +i.getAttribute('data-fee') === fees[0]) included = i.value; });
        box.querySelectorAll('input[name="boards[]"]').forEach(function (i) {
            var p = i.parentNode.querySelector('[data-board-price]'); if (!p) return;
            if (!p.getAttribute('data-first')) p.setAttribute('data-first', p.textContent);
            p.textContent = i.value === included ? 'Included in your plan.' : (included === null ? p.getAttribute('data-first') : p.getAttribute('data-extra'));
        });
        var out = document.getElementById('idx-total');
        if (fees.length === 0) { out.textContent = 'No board: your website starts as a landing page, without listings.'; return; }
        var extra = fees.slice(1).reduce(function (a, b) { return a + b; }, 0);
        out.textContent = fees.length === 1 ? '1 board: included in your price.' : fees.length + ' boards: 1 included, plus ' + money(extra) + ' a month for the other ' + (fees.length - 1) + '.';
    }
    box.addEventListener('change', update); update();
})();
</script>
@endif

<script nonce="{{ Vite::cspNonce() }}">
    // Name check (Dec 2026): once a license number is typed, show the name the state's list gives for it. Matches:
    // green. Doesn't: the typed name in red, the license's name in green, and a button that puts it in the name field.
    (function () {
        var nameInput = document.querySelector('input[name="name"]') || document.querySelector('input[name="owner_name"]');
        if (!nameInput) return;
        var norm = function (s) { return (s || '').normalize('NFD').toLowerCase().replace(/[^a-z]/g, ''); };
        document.querySelectorAll('[data-name-check]').forEach(function (box) {
            var code = box.getAttribute('data-name-check');
            var input = document.querySelector('input[name="licence_numbers[' + code + ']"]');
            var found = null;
            var timer = null;
            if (!input) return;
            function render() {
                box.textContent = '';
                if (!found) { box.hidden = true; return; }
                box.hidden = false;
                var words = nameInput.value.trim().split(/\s+/);
                var first = words[0] || '';
                var last = words.length > 1 ? words[words.length - 1] : '';
                var firstOk = norm(first) !== '' && norm(first) === norm(found.first);
                var lastOk = norm(last) === norm(found.last);
                var p = document.createElement('p');
                if (firstOk && lastOk) {
                    p.style.color = '#047857';
                    p.style.fontWeight = '600';
                    p.textContent = '\u2713 Your name matches this license: ' + found.display;
                    box.appendChild(p);
                    return;
                }
                var goesBy = document.querySelector('input[name="other_name"]');
                if (goesBy && goesBy.checked) {
                    p.appendChild(document.createTextNode('Your license is issued to ' + found.display + '. We keep that as your legal name, and show the name you typed on your website and in your emails.'));
                    box.appendChild(p);
                    return;
                }
                p.appendChild(document.createTextNode('This license is issued to '));
                var ok = document.createElement('strong');
                ok.style.color = '#047857';
                ok.textContent = found.display;
                p.appendChild(ok);
                p.appendChild(document.createTextNode('. '));
                if (nameInput.value.trim() !== '') {
                    p.appendChild(document.createTextNode('You typed '));
                    // QA 15 Dec (Lakshmi B012): every word as typed; the first and last names are marked right or wrong.
                    var shown = words.map(function (w, i) { return [w, i === 0 ? firstOk : (i === words.length - 1 && words.length > 1 ? lastOk : null)]; });
                    if (words.length < 2) shown.push(['', false]);
                    shown.forEach(function (w, i) {
                        if (i > 0) p.appendChild(document.createTextNode(' ')); // QA 17 Dec (B059): no space before the full stop
                        var s = document.createElement('span');
                        if (w[1] !== null) s.style.color = w[1] ? '#047857' : '#b91c1c';
                        if (w[1] === false) s.style.textDecoration = 'line-through';
                        s.textContent = w[0] || '(missing)';
                        p.appendChild(s);
                    });
                    p.appendChild(document.createTextNode('. '));
                }
                p.appendChild(document.createTextNode('Your name must match your license.'));
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'btn small';
                b.textContent = 'Use the name on my license: ' + found.display;
                b.addEventListener('click', function () {
                    nameInput.value = found.first + ' ' + found.last;
                    render();
                });
                box.setAttribute('role', 'alert');
                box.appendChild(p);
                box.appendChild(b);
            }
            function check() {
                var n = input.value.trim();
                if (n.length < 4) { found = null; render(); return; }
                fetch('/licence-name?state=' + encodeURIComponent(code) + '&number=' + encodeURIComponent(n), { headers: { Accept: 'application/json' } })
                    .then(function (r) { return r.ok ? r.json() : null; })
                    .then(function (j) { found = j && j.found ? j : null; render(); })
                    .catch(function () {});
            }
            input.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(check, 400); });
            nameInput.addEventListener('input', render);
            var other = document.querySelector('input[name="other_name"]');
            if (other) other.addEventListener('change', render);
            if (input.value.trim() !== '') check();
        });

        // Dec 2026 (owner): the same for the company license and the brokerage name.
        var firmInput = document.querySelector('input[name="brokerage"]');
        var stop = ['the', 'llc', 'pllc', 'inc', 'incorporated', 'corp', 'corporation', 'co', 'company', 'ltd', 'lp', 'llp', 'dba'];
        var firmNorm = function (s) {
            return (s || '').normalize('NFD').toLowerCase().replace(/&/g, ' and ').replace(/[^a-z0-9 ]/g, ' ').split(/\s+/)
                .filter(function (w) { return w !== '' && stop.indexOf(w) === -1; }).join('');
        };
        if (!firmInput) return;
        document.querySelectorAll('[data-firm-check]').forEach(function (box) {
            var code = box.getAttribute('data-firm-check');
            var input = document.querySelector('input[name="company_numbers[' + code + ']"]');
            var found = null, timer = null;
            if (!input) return;
            function render() {
                box.textContent = '';
                box.removeAttribute('role');
                // QA 15 Dec (Lakshmi B012): nothing about a company license once "No, I work under my own broker license" is chosen.
                var company = document.querySelector('input[name="company"]:checked');
                if (!found || (company && company.value !== 'yes')) { box.hidden = true; return; }
                box.hidden = false;
                var a = firmNorm(firmInput.value), b = firmNorm(found.name);
                var p = document.createElement('p');
                // QA 15 Dec (Lakshmi B003): the whole name, as on the license ("HomeRock" is not "Homerock Realty LLC").
                if (a !== '' && a === b) {
                    p.style.color = '#047857';
                    p.style.fontWeight = '600';
                    p.textContent = '\u2713 Your brokerage name matches this company license: ' + found.name;
                    box.appendChild(p);
                    return;
                }
                p.appendChild(document.createTextNode('This company license is issued to '));
                var ok = document.createElement('strong');
                ok.style.color = '#047857';
                ok.textContent = found.name;
                p.appendChild(ok);
                p.appendChild(document.createTextNode('. Your brokerage name must match your company license.'));
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn small';
                btn.textContent = 'Use the name on my company license: ' + found.name;
                btn.addEventListener('click', function () { firmInput.value = found.name; firmInput.dispatchEvent(new Event('input')); render(); });
                box.setAttribute('role', 'alert');
                box.appendChild(p);
                box.appendChild(btn);
            }
            function check() {
                var n = input.value.trim();
                if (n.length < 4) { found = null; render(); return; }
                fetch('/licence-name?kind=firm&state=' + encodeURIComponent(code) + '&number=' + encodeURIComponent(n), { headers: { Accept: 'application/json' } })
                    .then(function (r) { return r.ok ? r.json() : null; })
                    .then(function (j) { found = j && j.found ? j : null; render(); })
                    .catch(function () {});
            }
            input.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(check, 400); });
            firmInput.addEventListener('input', render);
            document.querySelectorAll('input[name="company"]').forEach(function (r) { r.addEventListener('change', render); });
            if (input.value.trim() !== '') check();
        });
    })();
</script>
