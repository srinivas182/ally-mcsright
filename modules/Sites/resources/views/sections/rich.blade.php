{{-- Dec 2026: an article section built from the blog's blocks, shown like a blog post (photos, tips, video, questions). --}}
@php($html = \Modules\Sites\Content\Posts::render(\Modules\Sites\Content\BlogBlocks::toMarkdown($p['blocks'] ?? []))['html'])
<section class="section" id="{{ $block['id'] }}">
    <div class="wrap narrow prose post-body">{!! $html !!}</div>
</section>
