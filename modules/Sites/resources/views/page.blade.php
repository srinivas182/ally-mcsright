@extends('sites::layout')

@section('content')
@php($builder = request()->is('_preview/*') && ! request()->is('_preview/post/*'))
<main id="main" @class(['agent-page' => app(\Modules\Sites\Rendering\SiteContext::class)->agent() !== null])>
    @foreach ($blocks as $block)
        @php($lay = \Modules\Sites\Sections::classes($block) ?: null)
        @if ($builder || $lay)<div class="ra-block{{ $lay ? ' '.$lay : '' }}"@if ($builder) data-ra-block="{{ $block['id'] }}"@endif style="display:contents">@endif
        @include('sites::sections.'.$block['type'], ['p' => $block['props'], 'block' => $block, 'first' => $loop->first])
        @if ($builder || $lay)</div>@endif
    @endforeach
</main>
@if ($builder)
    {{-- WB1: in the editor's preview, hovering a section outlines it and clicking it opens it in the editor. --}}
    <style>.ra-block>*{cursor:pointer}.ra-block>*:hover{outline:2px dashed #2563eb;outline-offset:-2px}.ra-block.ra-picked>*{outline:3px solid #2563eb;outline-offset:-3px}
    .ra-picked [data-ra-edit]:hover{background:color-mix(in oklab,#2563eb 12%,transparent);cursor:text}[data-ra-edit][contenteditable]{outline:2px solid #2563eb;outline-offset:2px;cursor:text;background:#fff;color:#111}</style>
    {{-- Dec 2026: edit on the page. Each short text of a section (headings, lines, buttons, list items) can be double-clicked and typed over here; the change goes to the editor, which saves it like any other. --}}
    <script type="application/json" id="ra-texts">{!! json_encode(\Modules\Sites\Sections::editableTexts($blocks), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>
    <script nonce="{{ Vite::cspNonce() }}">
    (function () {
        if (window.parent === window) return;
        var blocks = Array.prototype.slice.call(document.querySelectorAll('.ra-block'));
        function pick(id, scroll) {
            blocks.forEach(function (b) {
                var on = b.getAttribute('data-ra-block') === id;
                b.classList.toggle('ra-picked', on);
                if (on && scroll && b.firstElementChild) b.firstElementChild.scrollIntoView({ block: 'center', behavior: 'smooth' });
            });
        }
        blocks.forEach(function (b) {
            b.addEventListener('click', function (e) {
                e.preventDefault(); e.stopPropagation();
                var id = b.getAttribute('data-ra-block');
                pick(id, false);
                window.parent.postMessage({ source: 'rightally-builder', block: id }, '*');
            }, true);
        });
        var texts = {};
        try { texts = JSON.parse(document.getElementById('ra-texts').textContent || '{}'); } catch (err) {}
        function norm(t) { return String(t || '').replace(/\s+/g, ' ').trim(); }
        blocks.forEach(function (b) {
            var id = b.getAttribute('data-ra-block'), list = texts[id] || [];
            var els = Array.prototype.slice.call(b.querySelectorAll('h1,h2,h3,h4,p,li,a,span,strong,blockquote,figcaption,summary,dt,dd,small,button,cite'));
            list.forEach(function (pair) {
                var want = norm(pair[1]);
                if (!want) return;
                for (var i = 0; i < els.length; i++) {
                    var el = els[i];
                    if (el.hasAttribute('data-ra-edit') || el.querySelector('[data-ra-edit]') || norm(el.textContent) !== want) continue;
                    if (el.children.length && el.querySelector('img,input,select,textarea,svg')) continue;
                    el.setAttribute('data-ra-edit', pair[0]);
                    el.setAttribute('title', 'Double-click to change this text');
                    break;
                }
            });
            b.addEventListener('dblclick', function (e) {
                var el = e.target.closest ? e.target.closest('[data-ra-edit]') : null;
                if (!el || !b.contains(el)) return;
                e.preventDefault(); e.stopPropagation();
                var before = el.textContent;
                try { el.contentEditable = 'plaintext-only'; } catch (err) { el.contentEditable = 'true'; }
                if (el.contentEditable !== 'plaintext-only') el.contentEditable = 'true';
                el.focus();
                var r = document.createRange(); r.selectNodeContents(el); var s = window.getSelection(); s.removeAllRanges(); s.addRange(r);
                function done(keep) {
                    el.removeEventListener('blur', onBlur); el.removeEventListener('keydown', onKey);
                    el.removeAttribute('contenteditable');
                    var now = norm(el.textContent);
                    if (!keep || now === '' || now === norm(before)) { el.textContent = before; return; }
                    el.textContent = now;
                    window.parent.postMessage({ source: 'rightally-builder', edit: { block: id, path: el.getAttribute('data-ra-edit'), value: now } }, '*');
                }
                function onBlur() { done(true); }
                function onKey(k) {
                    if (k.key === 'Escape') { k.preventDefault(); done(false); el.blur(); }
                    else if (k.key === 'Enter' && !k.shiftKey) { k.preventDefault(); el.blur(); }
                }
                el.addEventListener('blur', onBlur); el.addEventListener('keydown', onKey);
            }, true);
        });
        window.addEventListener('message', function (e) {
            if (e.source === window.parent && e.data && e.data.source === 'rightally-editor' && typeof e.data.block === 'string') pick(e.data.block, true);
        });
    })();
    </script>
@endif
@endsection
