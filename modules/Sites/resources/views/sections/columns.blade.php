@php($media = app(\Modules\Sites\Content\MediaLibrary::class))
{{-- Dec 2026: two to four columns side by side, each with a photo, heading, text and button (all optional). --}}
<section class="section" id="{{ $block['id'] }}">
    <div class="wrap">
        @if ($p['title'] !== '')<h2 class="section-title">{{ $p['title'] }}</h2>@endif
        <div class="cols cols-{{ max(1, count($p['items'])) }}">
            @foreach ($p['items'] as $item)
                @php($img = $media->url($item['image'] ?? null, 'card'))
                <div class="col">
                    @if ($img)<img class="col-photo" src="{{ $img }}" alt="{{ $media->alt($item['image'] ?? null, $item['title']) }}" loading="lazy" decoding="async" width="800" height="550">@endif
                    @if ($item['title'] !== '')<h3>{{ $item['title'] }}</h3>@endif
                    @foreach (preg_split('/\n{2,}/', (string) $item['body']) ?: [] as $para)
                        @if (trim($para) !== '')<p>{{ $para }}</p>@endif
                    @endforeach
                    @if ($item['button'] !== '')<p><a class="btn btn-ghost" href="{{ $item['link'] }}">{{ $item['button'] }}</a></p>@endif
                </div>
            @endforeach
        </div>
    </div>
</section>
