@extends('marketing::layout')
@section('content')
<article>
    <section class="hero"><div class="wrap prose">
        <p class="small"><a href="{{ rtrim($home, '/') }}/blog">Blog</a></p>
        <h1>{{ $post->title }}</h1>
        <p class="lead">{{ $post->description }}</p>
        <p class="small muted">{{ $post->author }} · <time datetime="{{ \Carbon\CarbonImmutable::parse($post->published_at)->toDateString() }}">{{ \Carbon\CarbonImmutable::parse($post->published_at)->locale($L)->isoFormat('LL') }}</time>
            · {{ $L === 'es' ? 'Actualizado' : 'Updated' }} <time datetime="{{ \Carbon\CarbonImmutable::parse($post->updated_at)->toDateString() }}">{{ \Carbon\CarbonImmutable::parse($post->updated_at)->locale($L)->isoFormat('LL') }}</time>
            · {{ $rendered['minutes'] }} min</p>
    </div></section>
    @if ($cover)
        <figure class="wrap post-photo"><img src="{{ $cover['hero'] }}" alt="{{ $cover['alt'] }}" width="1600" height="{{ (int) round(1600 * $cover['height'] / max(1, $cover['width'])) }}" fetchpriority="high" decoding="async">
            <figcaption>@include('sites::partials.photo-credit', ['credit' => $cover['credit']])</figcaption></figure>
    @endif
    <section><div class="wrap prose">
        @if (count($rendered['toc']) > 2)
            <nav class="card" aria-label="{{ $L === 'es' ? 'Contenido' : 'Contents' }}"><ul>@foreach ($rendered['toc'] as $t)<li><a href="#{{ $t['id'] }}">{{ $t['text'] }}</a></li>@endforeach</ul></nav>
        @endif
        {!! $rendered['html'] !!}
    </div></section>
</article>
@include('marketing::partials.talk', ['talkReturn' => request()->getPathInfo(), 'talkPage' => 'Blog: '.$post->title])
@endsection
