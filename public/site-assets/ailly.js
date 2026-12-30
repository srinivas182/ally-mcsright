/*
 * AIlly, the website assistant (specs/websites/11). A small chat that answers questions, shows matching homes and
 * hands the visitor to an agent. Everything from the server is inserted as text (never HTML). The chat starts only
 * when the visitor opens it, and continues across pages in this browser tab. Visitors can book a call, showing or
 * listing appointment in an agent's open times (specs/websites/13). The interface follows the browser's language
 * (English or Spanish); the assistant replies in whatever language the visitor writes. When an agent joins the chat
 * (specs/websites/14), the widget checks for their messages every few seconds while it is open.
 *
 * Value first, for every brokerage: the visitor always gets an answer. After a few answers Ally offers, in one friendly
 * card, to have an agent follow up; the visitor can keep chatting. It never says no one is available: with no open
 * times online, the visitor picks a time of day and an agent confirms.
 */
(function () {
    'use strict';
    // On an agent's website (Dec 2026) home links stay under their address, so the visitor stays with the agent.
    var BASE = document.documentElement.getAttribute('data-base') || '';
    function within(u) {
        return BASE && /^\/(homes|home-value|market\/)/.test(u) ? BASE + u : u;
    }
    var root = document.querySelector('[data-ailly]');
    if (!root) return;
    var name = root.getAttribute('data-ailly') || 'Ally';
    var consent = root.getAttribute('data-consent') || '';
    var openBtn = root.querySelector('[data-ailly-open]');
    var panel = root.querySelector('[data-ailly-panel]');
    var log = root.querySelector('[data-ailly-log]');
    var form = root.querySelector('[data-ailly-form]');
    var input = form.querySelector('textarea[name="message"]');
    var sendBtn = form.querySelector('.ailly-send');
    var micBtn = form.querySelector('[data-ailly-mic]');
    var closeBtn = root.querySelector('[data-ailly-close]');
    var avatar = root.querySelector('[data-ailly-avatar]');
    var es = /^es\b/i.test(navigator.language || '');
    var T = {
        callQ: ['Pick a time for your call', 'Elija una hora para su llamada'],
        showQ: [
            'Pick a time to see this home',
            'Elija una hora para ver esta casa',
        ],
        listQ: [
            'Pick a time for an agent to price your home',
            'Elija una hora para que un agente valore su casa',
        ],
        who: [
            'Where should the agent reach you?',
            '¿Dónde le contacta el agente?',
        ],
        whoSub: [
            'Takes 20 seconds. You can keep chatting afterwards.',
            'Toma 20 segundos. Puede seguir conversando después.',
        ],
        name: ['Your name', 'Su nombre'],
        namePh: ['First and last name', 'Nombre y apellido'],
        email: ['Email', 'Correo electrónico'],
        emailPh: ['you@example.com', 'usted@ejemplo.com'],
        phone: ['Mobile phone', 'Teléfono móvil'],
        phonePh: ['(555) 555-0123', '(555) 555-0123'],
        pickWhen: [
            'Pick what suits you. An agent will confirm the exact time.',
            'Elija lo que le convenga. Un agente confirmará la hora exacta.',
        ],
        today: ['Later today', 'Hoy más tarde'],
        evening: ['This evening', 'Esta tarde-noche'],
        tmrAm: ['Tomorrow morning', 'Mañana por la mañana'],
        tmrPm: ['Tomorrow afternoon', 'Mañana por la tarde'],
        weekend: ['This weekend', 'Este fin de semana'],
        other: ['Another time', 'Otra hora'],
        otherPh: [
            'e.g. Saturday after 2pm',
            'p. ej. sábado después de las 2pm',
        ],
        later: ['Not now, keep chatting', 'Ahora no, seguir conversando'],
        askText: [
            'Would you like an agent to follow up with more homes and answers like these? Just your name and number. You can keep chatting either way.',
            '¿Quiere que un agente le envíe más casas y respuestas como estas? Solo su nombre y número. Puede seguir conversando de todos modos.',
        ],
        askYes: ['Yes, please', 'Sí, por favor'],
        askNo: ['Keep chatting', 'Seguir conversando'],
        starters: [
            [
                'Show me homes for sale',
                "What's my home worth?",
                'How does buying work here?',
                'Talk to an agent',
            ],
            [
                'Muéstreme casas en venta',
                '¿Cuánto vale mi casa?',
                '¿Cómo funciona comprar aquí?',
                'Hablar con un agente',
            ],
        ],
        status: [
            'AI assistant · replies instantly, 24/7',
            'Asistente de IA · responde al instante, 24/7',
        ],
        loading: ['Finding open times…', 'Buscando horarios…'],
        send: ['Send my details', 'Enviar mis datos'],
        book: ['Book this time', 'Reservar esta hora'],
        request: ['Request this time', 'Solicitar esta hora'],
        sendAria: ['Send', 'Enviar'],
        pickTime: [
            'Please choose a time that suits you.',
            'Elija una hora que le convenga.',
        ],
        need: [
            'Add an email or a phone number.',
            'Agregue un correo o un teléfono.',
        ],
        check: [
            'Please check your details and try again.',
            'Revise sus datos e inténtelo de nuevo.',
        ],
        bookedCall: [
            'Your call is booked for ',
            'Su llamada está reservada para el ',
        ],
        bookedShow: [
            'Your showing is booked for ',
            'Su visita está reservada para el ',
        ],
        bookedList: [
            'Your home value appointment is booked for ',
            'Su cita de valoración está reservada para el ',
        ],
        confirm: [
            '. A confirmation is on its way.',
            '. Le enviamos una confirmación.',
        ],
        thanksCall: [
            'Thanks! An agent will call you soon.',
            '¡Gracias! Un agente le llamará pronto.',
        ],
        thanksShow: [
            'Thanks! An agent will be in touch to set up the showing.',
            '¡Gracias! Un agente se comunicará para coordinar la visita.',
        ],
        thanksList: [
            "Thanks! An agent will be in touch about your home's value.",
            '¡Gracias! Un agente se comunicará sobre el valor de su casa.',
        ],
        thanks: [
            'Thanks! An agent has your details. What else can I help with?',
            '¡Gracias! Un agente tiene sus datos. ¿En qué más puedo ayudarle?',
        ],
        bookCall: [
            'Book a call with an agent',
            'Reservar una llamada con un agente',
        ],
        bookList: [
            'Book a listing appointment',
            'Reservar una cita para vender',
        ],
        seeIt: ['Ask to see it', 'Pedir una visita'],
        allHomes: ['See all homes', 'Ver todas las casas'],
        save: [
            'Save a search and get alerts',
            'Guardar búsqueda y recibir alertas',
        ],
        worth: ['What is my home worth?', '¿Cuánto vale mi casa?'],
        agent: ['Talk to an agent', 'Hablar con un agente'],
        seeNew: ['See them', 'Verlas'],
        range: ['Likely range', 'Rango probable'],
        basis: [
            'From {n} similar homes for sale in {zip}. An agent confirms it with recent sales.',
            'Según {n} casas similares en venta en {zip}. Un agente lo confirma con ventas recientes.',
        ],
        nudge: [
            'Questions about this home? I can book a showing in a minute.',
            '¿Preguntas sobre esta casa? Puedo reservar una visita en un minuto.',
        ],
        typing: [' is typing…', ' está escribiendo…'],
        useLocation: ['Use my location', 'Usar mi ubicación'],
        nearMe: ['Homes near me', 'Casas cerca de mí'],
        noLocation: [
            "I couldn't get your location. Tell me a town, ZIP or address instead.",
            'No pude obtener su ubicación. Dígame una ciudad, código postal o dirección.',
        ],
        helpful: ['Helpful', 'Útil'],
        notHelpful: ['Not helpful', 'No fue útil'],
        thanksVote: ['Thanks for telling us.', 'Gracias por decirnos.'],
        listening: ['Listening… speak now', 'Escuchando… hable ahora'],
        micAria: ['Speak your question', 'Diga su pregunta'],
        micStop: ['Stop listening', 'Dejar de escuchar'],
        micBlocked: [
            'To speak to me, allow the microphone for this site in your browser. You can always type instead.',
            'Para hablarme, permita el micrófono para este sitio en su navegador. También puede escribir.',
        ],
        wrong: [
            "That didn't go through. Please send it again.",
            'No se envió. Por favor, envíelo de nuevo.',
        ],
        off: [
            'Hi! Tell us how to reach you and an agent will get right back to you.',
            '¡Hola! Díganos cómo contactarle y un agente le responderá enseguida.',
        ],
        placeholder: [
            'Ask about homes or the area…',
            'Pregunte sobre casas o la zona…',
        ],
        note: [
            "AI answers can be wrong. Please don't share financial details.",
            'Las respuestas de IA pueden tener errores. No comparta datos financieros.',
        ],
    };
    function t(key) {
        return T[key][es ? 1 : 0];
    }
    function face() {
        return avatar && avatar.content.firstElementChild
            ? avatar.content.firstElementChild.cloneNode(true)
            : el('span');
    }
    if (es) {
        input.placeholder = t('placeholder');
        sendBtn.setAttribute('aria-label', t('sendAria'));
        var note = root.querySelector('.ailly-note');
        if (note) note.textContent = t('note');
        var status = root.querySelector('[data-ailly-status]');
        if (status) status.textContent = t('status');
    }
    root.querySelectorAll('[data-ailly-face]').forEach(function (slot) {
        slot.appendChild(face());
    });
    var state = { id: null, items: [], last: 0 };
    try {
        state =
            JSON.parse(sessionStorage.getItem('ra_ailly') || 'null') || state;
    } catch (e) {
        /* storage blocked: the chat lives on this page only */
    }

    function save() {
        try {
            sessionStorage.setItem(
                'ra_ailly',
                JSON.stringify({
                    id: state.id,
                    items: state.items.slice(-30),
                    visitor: state.visitor || null,
                    last: state.last || 0,
                    answers: state.answers || 0,
                    search: state.search || null,
                }),
            );
        } catch (e) {
            /* ignore */
        }
    }
    function vid() {
        try {
            return JSON.parse(localStorage.getItem('ra_vid') || 'null');
        } catch (e) {
            return null;
        }
    }
    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = text;
        return n;
    }
    var agentSite =
        (
            location.pathname.match(/^\/agents\/([a-z0-9-]{1,80})(\/|$)/) || []
        )[1] || null;
    function post(url, body) {
        if (agentSite) body.agent_site = agentSite;
        return fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            credentials: 'same-origin',
            body: JSON.stringify(body),
        }).then(function (r) {
            return r.json().catch(function () {
                return { ok: false };
            });
        });
    }
    function money(v) {
        return v ? '$' + Number(v).toLocaleString('en-US') : '';
    }

    // Answers appear word by word, like the leading chat assistants (skipped when the visitor prefers less motion).
    function reveal(p, text, bubble) {
        var words = String(text).split(/(\s+)/);
        var reduce =
            window.matchMedia &&
            window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (reduce || words.length < 4) {
            p.textContent = text;
            return;
        }
        bubble.classList.add('ailly-revealing');
        p.setAttribute('aria-label', text);
        var i = 0;
        var step = Math.max(1, Math.round(words.length / 60));
        (function tick() {
            i = Math.min(words.length, i + step * 2);
            p.textContent = words.slice(0, i).join('');
            log.scrollTop = log.scrollHeight;
            if (i < words.length) {
                setTimeout(tick, 28);
            } else {
                p.removeAttribute('aria-label');
                bubble.classList.remove('ailly-revealing');
                log.scrollTop = log.scrollHeight;
            }
        })();
    }

    function render(item, fresh) {
        if (item.role === 'contact')
            return log.appendChild(contactForm(item.want, item.listing));
        if (item.role === 'ask') return log.appendChild(askCard(item.want));
        var b = el('div', 'ailly-msg ailly-' + item.role);
        if (item.role === 'note') {
            b.appendChild(el('p', null, item.text));
            log.appendChild(b);
            return;
        }
        if (item.role === 'agent') {
            b.appendChild(el('strong', 'ailly-by', item.by || 'Agent'));
            b.appendChild(el('p', null, item.text));
            log.appendChild(b);
            return;
        }
        if (item.role === 'ailly') {
            var row0 = el('div', 'ailly-line');
            var f = el('span', 'ailly-face');
            f.appendChild(face());
            row0.appendChild(f);
            var said = el('p', null, fresh ? '' : item.text);
            row0.appendChild(said);
            b.appendChild(row0);
            if (fresh) reveal(said, item.text, b);
        } else {
            b.appendChild(el('p', null, item.text));
        }
        (item.homes || []).forEach(function (h) {
            var card = el('div', 'ailly-home');
            var a = el('a');
            a.href = within(h.url || '/homes/' + encodeURIComponent(h.ulid));
            if (h.photo) {
                var img = el('img');
                img.src = h.photo;
                img.alt = h.label || 'Home for sale';
                img.loading = 'lazy';
                a.appendChild(img);
            }
            a.appendChild(el('strong', null, money(h.price)));
            if (h.nearby) a.appendChild(el('em', 'ailly-near', h.nearby));
            a.appendChild(
                el(
                    'span',
                    null,
                    [
                        h.beds ? h.beds + ' bd' : '',
                        h.baths ? h.baths + ' ba' : '',
                        h.label || '',
                    ]
                        .filter(Boolean)
                        .join(' · '),
                ),
            );
            card.appendChild(a);
            if (h.attribution)
                card.appendChild(el('small', null, h.attribution));
            var show = el('button', 'ailly-chip', t('seeIt'));
            show.type = 'button';
            show.addEventListener('click', function () {
                add({ role: 'contact', want: 'showing', listing: h.ulid });
            });
            card.appendChild(show);
            b.appendChild(card);
        });
        if (item.value) b.appendChild(valueCard(item.value));
        if (item.answerNo && state.id) b.appendChild(thumbs(item.answerNo));
        if (item.link) {
            var go = el('a', 'ailly-chip', t('seeNew'));
            go.href = item.link;
            b.appendChild(go);
        }
        if (item.starters) {
            var st = el('div', 'ailly-starters');
            t('starters').forEach(function (label, n) {
                var c = el('button', 'ailly-chip', label);
                c.type = 'button';
                c.addEventListener('click', function () {
                    st.remove();
                    if (n === 3) return add({ role: 'contact', want: 'call' });
                    ask(label);
                });
                st.appendChild(c);
            });
            b.appendChild(st);
        }
        var next = item.next;
        if (next && next !== 'none') {
            var row = el('div', 'ailly-next');
            var chip = function (label, fn) {
                var c = el('button', 'ailly-chip', label);
                c.type = 'button';
                c.addEventListener('click', fn);
                row.appendChild(c);
            };
            if (next === 'book_call')
                chip(t('bookCall'), function () {
                    add({ role: 'contact', want: 'call' });
                });
            if (next === 'book_listing')
                chip(t('bookList'), function () {
                    add({ role: 'contact', want: 'listing' });
                });
            if (next === 'see_homes' || next === 'save_search') {
                // The homes page with what they asked for; "Save a search" also opens "Save this search" there.
                var lastSearch = within(
                    item.search || state.search || '/homes',
                );
                chip(
                    next === 'save_search' ? t('save') : t('allHomes'),
                    function () {
                        location.href =
                            next === 'save_search'
                                ? lastSearch +
                                  (lastSearch.indexOf('?') < 0 ? '?' : '&') +
                                  'save=1'
                                : lastSearch;
                    },
                );
            }
            if (next === 'use_location')
                chip('📍 ' + t('useLocation'), function () {
                    if (!navigator.geolocation) {
                        add({ role: 'note', text: t('noLocation') });
                        return;
                    }
                    navigator.geolocation.getCurrentPosition(
                        function (pos) {
                            var last = state.items
                                .filter(function (i) {
                                    return i.role === 'visitor';
                                })
                                .pop();
                            ask(last ? last.text : t('nearMe'), {
                                lat:
                                    Math.round(pos.coords.latitude * 1000) /
                                    1000,
                                lng:
                                    Math.round(pos.coords.longitude * 1000) /
                                    1000,
                            });
                        },
                        function () {
                            add({ role: 'note', text: t('noLocation') });
                        },
                        {
                            enableHighAccuracy: false,
                            timeout: 10000,
                            maximumAge: 600000,
                        },
                    );
                });
            if (next === 'home_value')
                chip(t('worth'), function () {
                    location.href = within('/home-value');
                });
            if (
                next !== 'book_call' &&
                next !== 'book_listing' &&
                next !== 'use_location'
            )
                chip(t('agent'), function () {
                    add({ role: 'contact', want: 'call' });
                });
            b.appendChild(row);
        }
        log.appendChild(b);
    }
    // AI-2: thumbs up or down under an answer (only the chat and the answer's number are sent).
    function thumbs(n) {
        var row = el('div', 'ailly-thumbs');
        var vote = function (helpful) {
            row.textContent = t('thanksVote');
            post('/_ailly/feedback', {
                conversation: state.id,
                answer: n,
                helpful: helpful,
            });
        };
        [
            ['👍', true, t('helpful')],
            ['👎', false, t('notHelpful')],
        ].forEach(function (x) {
            var btn = el('button', null, x[0]);
            btn.type = 'button';
            btn.setAttribute('aria-label', x[2]);
            btn.addEventListener('click', function () {
                vote(x[1]);
            });
            row.appendChild(btn);
        });
        return row;
    }

    // The gentle offer to take details: shown with an answer, never instead of one.
    function askCard(want) {
        var b = el('div', 'ailly-msg ailly-ailly');
        var card = el('div', 'ailly-ask');
        card.appendChild(el('p', null, t('askText')));
        var row = el('div');
        var yes = el('button', 'ailly-chip', t('askYes'));
        yes.type = 'button';
        var no = el('button', 'ailly-later', t('askNo'));
        no.type = 'button';
        function drop() {
            state.items = state.items.filter(function (i) {
                return i.role !== 'ask';
            });
            save();
            b.remove();
        }
        yes.addEventListener('click', function () {
            drop();
            add({ role: 'contact', want: want || null });
        });
        no.addEventListener('click', function () {
            drop();
            input.focus();
        });
        row.appendChild(yes);
        row.appendChild(no);
        card.appendChild(row);
        b.appendChild(card);
        return b;
    }
    function add(item, fresh) {
        state.items.push(item);
        save();
        render(item, fresh);
        log.scrollTop = log.scrollHeight;
    }

    function valueCard(v) {
        var card = el('div', 'ailly-value');
        card.appendChild(el('small', null, t('range')));
        card.appendChild(
            el('strong', null, money(v.low) + ' – ' + money(v.high)),
        );
        card.appendChild(
            el(
                'p',
                null,
                t('basis').replace('{n}', v.comps).replace('{zip}', v.zip),
            ),
        );
        return card;
    }

    function slotPicker(f, want, chosen) {
        var box = el('fieldset', 'ailly-slots');
        box.appendChild(
            el(
                'legend',
                null,
                t(
                    want === 'showing'
                        ? 'showQ'
                        : want === 'listing'
                          ? 'listQ'
                          : 'callQ',
                ),
            ),
        );
        var list = el('div', 'ailly-slot-list', t('loading'));
        box.appendChild(list);
        function fill(slots) {
            list.textContent = '';
            if (!slots || !slots.length) {
                list.appendChild(el('p', null, t('pickWhen')));
                var sb = f.querySelector('.ailly-submit');
                if (sb) sb.textContent = t('request');
                timesOfDay().forEach(function (o) {
                    var lab = el('label', 'ailly-slot');
                    var r = el('input');
                    r.type = 'radio';
                    r.name = 'when';
                    r.value = o.value;
                    lab.appendChild(r);
                    lab.appendChild(el('span', null, o.label));
                    list.appendChild(lab);
                });
                var other = el('label', 'ailly-other');
                var lr = el('input');
                lr.type = 'radio';
                lr.name = 'when';
                lr.value = '';
                lr.className = 'ailly-hp';
                lr.tabIndex = -1;
                var ot = el('input');
                ot.type = 'text';
                ot.name = 'when_other';
                ot.autocomplete = 'off';
                ot.maxLength = 120;
                ot.placeholder = t('other') + ': ' + t('otherPh');
                ot.setAttribute('aria-label', t('other'));
                ot.addEventListener('input', function () {
                    lr.checked = !!ot.value;
                });
                other.appendChild(lr);
                other.appendChild(ot);
                list.appendChild(other);
                return;
            }
            slots.forEach(function (s) {
                var lab = el('label', 'ailly-slot');
                var r = el('input');
                r.type = 'radio';
                r.name = 'slot';
                r.value = s.start;
                r.setAttribute('data-agent', s.agent);
                lab.appendChild(r);
                lab.appendChild(
                    el(
                        'span',
                        null,
                        s.label + (s.agent_name ? ' · ' + s.agent_name : ''),
                    ),
                );
                list.appendChild(lab);
            });
            // QA 24 Dec (Dinakar BUG-022): a day that is not listed (a Saturday) can still be asked for.
            var more = el('label', 'ailly-other');
            var mt = el('input');
            mt.type = 'text';
            mt.name = 'when_other';
            mt.autocomplete = 'off';
            mt.maxLength = 120;
            mt.placeholder = t('other') + ': ' + t('otherPh');
            mt.setAttribute('aria-label', t('other'));
            mt.addEventListener('input', function () {
                if (mt.value)
                    list.querySelectorAll('input[name="slot"]').forEach(
                        function (x) {
                            x.checked = false;
                        },
                    );
            });
            more.appendChild(mt);
            list.appendChild(more);
        }
        chosen.refill = fill;
        post('/_ailly/slots', { kind: want }).then(function (d) {
            fill(d && d.ok ? d.slots : []);
        });
        return box;
    }

    // Times of day the visitor can choose when no open times are online, each with its date for the agent.
    function timesOfDay() {
        var now = new Date();
        var day = function (d) {
            return d.toLocaleDateString(es ? 'es-US' : 'en-US', {
                weekday: 'short',
                month: 'short',
                day: 'numeric',
            });
        };
        var tmr = new Date(now.getTime() + 864e5);
        var out = [];
        var h = now.getHours();
        if (h < 15)
            out.push({
                label: t('today'),
                value: t('today') + ', ' + day(now),
            });
        if (h < 19)
            out.push({
                label: t('evening'),
                value: t('evening') + ', ' + day(now),
            });
        out.push({ label: t('tmrAm'), value: t('tmrAm') + ', ' + day(tmr) });
        out.push({ label: t('tmrPm'), value: t('tmrPm') + ', ' + day(tmr) });
        var wd = now.getDay();
        if (wd >= 1 && wd <= 4)
            out.push({ label: t('weekend'), value: t('weekend') });
        return out.slice(0, 4);
    }

    function contactForm(want, listing) {
        var f = el('form', 'ailly-contact');
        var picker = {};
        if (want === 'call' || want === 'showing' || want === 'listing')
            f.appendChild(slotPicker(f, want, picker));
        else {
            f.appendChild(el('h3', null, t('who')));
            f.appendChild(el('p', 'ailly-sub', t('whoSub')));
        }
        var field = function (label, type, nameAttr, auto, required, ph) {
            var l = el('label', 'ailly-field', label);
            var i = el('input');
            i.type = type;
            i.name = nameAttr;
            if (auto) i.autocomplete = auto;
            if (required) i.required = true;
            if (ph) i.placeholder = ph;
            if (type === 'tel') i.inputMode = 'tel';
            l.appendChild(i);
            f.appendChild(l);
        };
        field(t('name'), 'text', 'name', 'name', true, t('namePh'));
        field(t('phone'), 'tel', 'phone', 'tel', false, t('phonePh'));
        field(t('email'), 'email', 'email', 'email', false, t('emailPh'));
        // QA 24 Dec (FB-25): never ask again for a name, phone or email already given in this chat.
        var known = state.visitor || {};
        if (known.name) f.name.value = known.name;
        if (known.phone) f.phone.value = known.phone;
        if (known.email) f.email.value = known.email;
        var c = el('label', 'consent');
        var box = el('input');
        box.type = 'checkbox';
        box.name = 'sms_consent';
        c.appendChild(box);
        c.appendChild(el('span', null, consent));
        f.appendChild(c);
        var hp = el('input');
        hp.type = 'text';
        hp.name = 'website';
        hp.tabIndex = -1;
        hp.autocomplete = 'off';
        hp.className = 'ailly-hp';
        f.appendChild(hp);
        var err = el('p', 'ailly-error');
        err.setAttribute('role', 'alert');
        f.appendChild(err);
        var send = el('button', 'ailly-submit', want ? t('book') : t('send'));
        send.type = 'submit';
        f.appendChild(send);
        var later = el('button', 'ailly-later', t('later'));
        later.type = 'button';
        later.addEventListener('click', function () {
            state.items = state.items.filter(function (i) {
                return i.role !== 'contact';
            });
            save();
            f.remove();
            input.focus();
        });
        // With the assistant switched off there is no chat to carry on, so "Not now, keep chatting" would leave an empty box.
        if (!form.hidden) f.appendChild(later);
        f.addEventListener('submit', function (e) {
            e.preventDefault();
            if (!f.email.value && !f.phone.value) {
                err.textContent = t('need');
                return;
            }
            var slot = f.querySelector('input[name="slot"]:checked');
            var whenPick = f.querySelector('input[name="when"]:checked');
            var whenOther = f.querySelector('input[name="when_other"]');
            var when = {
                value:
                    (whenOther && whenOther.value.trim()) ||
                    (whenPick ? whenPick.value : ''),
            };
            // A call, showing or listing appointment needs a time: no time, no booking.
            if (
                (want === 'call' || want === 'showing' || want === 'listing') &&
                !slot &&
                !when.value
            ) {
                err.textContent = t('pickTime');
                var first = f.querySelector('.ailly-slots input');
                if (first) first.focus();
                return;
            }
            send.disabled = true;
            post('/_ailly/contact', {
                conversation: state.id,
                name: f.name.value,
                email: f.email.value || null,
                phone: f.phone.value || null,
                sms_consent: box.checked,
                want: want || null,
                slot: slot ? slot.value : null,
                slot_agent: slot ? slot.getAttribute('data-agent') : null,
                when: when.value || null,
                listing: listing || null,
                website: hp.value,
                vid: vid(),
            }).then(function (d) {
                if (!d.ok) {
                    send.disabled = false;
                    err.textContent = d.error || t('check');
                    if (d.slots && picker.refill) picker.refill(d.slots);
                    return;
                }
                state.items = state.items.filter(function (i) {
                    return i.role !== 'contact';
                });
                state.visitor = {
                    name: f.name.value,
                    phone: f.phone.value,
                    email: f.email.value,
                };
                save();
                f.remove();
                var text = d.booked
                    ? t(
                          want === 'showing'
                              ? 'bookedShow'
                              : want === 'listing'
                                ? 'bookedList'
                                : 'bookedCall',
                      ) +
                      d.booked +
                      t('confirm')
                    : t(
                          want === 'call'
                              ? 'thanksCall'
                              : want === 'showing'
                                ? 'thanksShow'
                                : want === 'listing'
                                  ? 'thanksList'
                                  : 'thanks',
                      );
                add({ role: 'ailly', text: text });
            });
        });
        return f;
    }

    function start() {
        if (state.id) return Promise.resolve(true);
        return post('/_ailly/start', {
            vid: vid(),
            page: location.pathname,
            website: '',
        }).then(function (d) {
            if (!d.ok) {
                // Story 0: hide the chat box first, so the contact card knows there is no chat to go back to.
                form.hidden = true;
                add({ role: 'ailly', text: t('off') });
                add({ role: 'contact', want: 'call' });
                return false;
            }
            state.id = d.conversation;
            add({
                role: 'ailly',
                text: d.greeting,
                link: d.search_url || null,
                starters: !d.search_url,
            });
            return true;
        });
    }

    // An agent's messages, while the chat is open.
    var agentMode = false;
    var timer = null;
    function poll() {
        if (!state.id || panel.hidden) return;
        post('/_ailly/poll', {
            conversation: state.id,
            after: state.last || 0,
        }).then(function (d) {
            if (d && d.ok) {
                (d.messages || []).forEach(function (m) {
                    state.last = Math.max(state.last || 0, m.id);
                    add({ role: m.role, text: m.body, by: m.by });
                });
                agentMode = !!d.agent;
                save();
            }
            clearTimeout(timer);
            if (!panel.hidden && state.id)
                timer = setTimeout(poll, agentMode ? 3000 : 8000);
        });
    }

    function open() {
        panel.hidden = false;
        openBtn.setAttribute('aria-expanded', 'true');
        if (!log.childElementCount) state.items.forEach(render);
        start().then(function () {
            input.focus();
            poll();
        });
    }
    function close() {
        panel.hidden = true;
        openBtn.setAttribute('aria-expanded', 'false');
        openBtn.focus();
    }
    openBtn.addEventListener('click', function () {
        panel.hidden ? open() : close();
    });
    closeBtn.addEventListener('click', close);
    panel.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') close();
    });
    function grow() {
        input.style.height = 'auto';
        if (input.scrollHeight)
            input.style.height = Math.min(input.scrollHeight, 120) + 'px';
        sendBtn.disabled = !input.value.trim();
    }
    input.addEventListener('input', grow);
    grow();
    input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
            e.preventDefault();
            if (form.requestSubmit) form.requestSubmit();
            else form.dispatchEvent(new Event('submit', { cancelable: true }));
        }
    });
    // Speak instead of typing: the browser's own speech recognition (Chrome, Edge, Safari). No audio reaches
    // RightAlly and no credits are used; where the browser has none, the mic button stays hidden.
    var Speech = window.SpeechRecognition || window.webkitSpeechRecognition;
    if (Speech && micBtn) {
        micBtn.hidden = false;
        if (es) micBtn.setAttribute('aria-label', t('micAria'));
        var rec = null;
        var heard = '';
        var stopMic = function () {
            micBtn.setAttribute('aria-pressed', 'false');
            micBtn.setAttribute('aria-label', t('micAria'));
            input.placeholder = t('placeholder');
        };
        micBtn.addEventListener('click', function () {
            if (rec) {
                rec.stop();
                return;
            }
            rec = new Speech();
            rec.lang = es ? 'es-US' : 'en-US';
            rec.interimResults = true;
            rec.continuous = false;
            heard = '';
            rec.onresult = function (ev) {
                var text = '';
                for (var i = 0; i < ev.results.length; i++)
                    text += ev.results[i][0].transcript;
                heard = text.trim();
                input.value = heard;
                grow();
            };
            rec.onerror = function (ev) {
                if (
                    ev.error === 'not-allowed' ||
                    ev.error === 'service-not-allowed'
                )
                    add({ role: 'note', text: t('micBlocked') });
            };
            rec.onend = function () {
                rec = null;
                stopMic();
                // Sends what was heard, as if typed; the visitor can also edit it first by tapping the box.
                if (heard && document.activeElement !== input) {
                    if (form.requestSubmit) form.requestSubmit();
                    else
                        form.dispatchEvent(
                            new Event('submit', { cancelable: true }),
                        );
                }
            };
            try {
                rec.start();
                micBtn.setAttribute('aria-pressed', 'true');
                micBtn.setAttribute('aria-label', t('micStop'));
                input.placeholder = t('listening');
            } catch (err) {
                rec = null;
                stopMic();
            }
        });
    }
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var text = input.value.trim();
        if (!text || !state.id) return;
        input.value = '';
        grow();
        ask(text);
    });
    function ask(text, where) {
        if (!state.id) return;
        log.querySelectorAll('.ailly-starters').forEach(function (n) {
            n.remove();
        });
        state.items.forEach(function (i) {
            i.starters = false;
        });
        if (!where) add({ role: 'visitor', text: text });
        var typing = el('div', 'ailly-msg ailly-ailly ailly-typing');
        var tl = el('div', 'ailly-line');
        var tf = el('span', 'ailly-face');
        tf.appendChild(face());
        tl.appendChild(tf);
        var dots = el('span', 'ailly-dots');
        dots.setAttribute('role', 'status');
        dots.setAttribute('aria-label', name + t('typing'));
        dots.appendChild(el('i'));
        dots.appendChild(el('i'));
        dots.appendChild(el('i'));
        tl.appendChild(dots);
        typing.appendChild(tl);
        log.appendChild(typing);
        log.scrollTop = log.scrollHeight;
        post('/_ailly/message', {
            conversation: state.id,
            message: text,
            website: form.website.value,
            lat: where ? where.lat : null,
            lng: where ? where.lng : null,
        }).then(function (d) {
            typing.remove();
            if (d && d.agent) {
                agentMode = true;
                poll();
                return;
            }
            if (!d || !d.reply) {
                add({
                    role: 'ailly',
                    text: t('wrong'),
                });
                return;
            }
            state.answers = (state.answers || 0) + 1;
            if (d.search_url) state.search = d.search_url;
            // QA 24 Dec (FB-25): what they typed in the chat fills in the booking form later.
            if (d.visitor) state.visitor = d.visitor;
            add(
                {
                    role: 'ailly',
                    text: d.reply,
                    homes: d.homes,
                    value: d.value || null,
                    next: d.next_step,
                    answerNo: state.answers,
                    search: d.search_url || null,
                },
                true,
            );
            if (d.needs_contact && !hasForm())
                add({
                    role: 'ask',
                    want:
                        d.next_step === 'book_call'
                            ? 'call'
                            : d.next_step === 'book_listing'
                              ? 'listing'
                              : null,
                });
            if (d.ended) {
                state.id = null;
                save();
            }
        });
    }
    function hasForm() {
        return state.items.some(function (i) {
            return i.role === 'contact' || i.role === 'ask';
        });
    }

    // A gentle offer on a home's page after 40 seconds, once per tab session, never opening the chat by itself.
    if (
        root.hasAttribute('data-nudge') &&
        /^\/homes\/[0-9A-Za-z]{26}/.test(location.pathname)
    ) {
        var nudged = false;
        try {
            nudged = sessionStorage.getItem('ra_ailly_nudged') === '1';
        } catch (e) {
            nudged = true;
        }
        if (!nudged && !state.id)
            setTimeout(function () {
                if (!panel.hidden || state.id) return;
                var bubble = el('button', 'ailly-nudge', t('nudge'));
                bubble.type = 'button';
                bubble.addEventListener('click', function () {
                    bubble.remove();
                    open();
                });
                root.insertBefore(bubble, openBtn);
                try {
                    sessionStorage.setItem('ra_ailly_nudged', '1');
                } catch (e) {
                    /* ignore */
                }
            }, 40000);
    }
})();
