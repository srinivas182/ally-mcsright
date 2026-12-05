{{--
    A row of social media and portal profile icons (owner's request, Dec 2026), shaped like the design's buttons.
    Params: $links (network => https link, from SocialLinks::clean), $label (shown before the icons, e.g. "Follow Jane"),
    $who (for screen readers: "Jane on Instagram"), $me (false for the office's links on an agent's page).
--}}
@php
    $icons = [
        'facebook' => '<path d="M13.5 21v-7.5h2.6l.4-3h-3V8.6c0-.9.3-1.5 1.5-1.5h1.6V4.4A21 21 0 0 0 14.3 4C12 4 10.5 5.4 10.5 8v2.5H8v3h2.5V21z"/>',
        'instagram' => '<path d="M12 7.2a4.8 4.8 0 1 0 0 9.6 4.8 4.8 0 0 0 0-9.6zm0 7.9a3.1 3.1 0 1 1 0-6.2 3.1 3.1 0 0 1 0 6.2zm5-8.1a1.1 1.1 0 1 1-2.2 0 1.1 1.1 0 0 1 2.2 0zM12 3.6c2.7 0 3 0 4.1.1 2.7.1 4 1.4 4.1 4.1.1 1.1.1 1.4.1 4.1s0 3-.1 4.1c-.1 2.7-1.4 4-4.1 4.1-1.1.1-1.4.1-4.1.1s-3 0-4.1-.1c-2.7-.1-4-1.4-4.1-4.1C3.7 15 3.6 14.7 3.6 12s0-3 .1-4.1c.1-2.7 1.4-4 4.1-4.1C9 3.6 9.3 3.6 12 3.6zM12 2c-2.7 0-3.1 0-4.2.1C4.2 2.3 2.3 4.2 2.1 7.8 2 8.9 2 9.3 2 12s0 3.1.1 4.2c.2 3.6 2.1 5.5 5.7 5.7 1.1.1 1.5.1 4.2.1s3.1 0 4.2-.1c3.6-.2 5.5-2.1 5.7-5.7.1-1.1.1-1.5.1-4.2s0-3.1-.1-4.2c-.2-3.6-2.1-5.5-5.7-5.7C15.1 2 14.7 2 12 2z"/>',
        'linkedin' => '<path d="M4.5 9h3.6v11H4.5zm1.8-5.5a2.1 2.1 0 1 1 0 4.2 2.1 2.1 0 0 1 0-4.2zM10.3 9h3.4v1.5c.5-.9 1.7-1.8 3.4-1.8 3.6 0 4.3 2.4 4.3 5.5V20h-3.6v-5.1c0-1.2 0-2.8-1.7-2.8s-2 1.3-2 2.7V20h-3.6z"/>',
        'youtube' => '<path fill-rule="evenodd" d="M21.6 7.2a2.5 2.5 0 0 0-1.8-1.8C18.2 5 12 5 12 5s-6.2 0-7.8.4a2.5 2.5 0 0 0-1.8 1.8A26 26 0 0 0 2 12a26 26 0 0 0 .4 4.8 2.5 2.5 0 0 0 1.8 1.8C5.8 19 12 19 12 19s6.2 0 7.8-.4a2.5 2.5 0 0 0 1.8-1.8A26 26 0 0 0 22 12a26 26 0 0 0-.4-4.8zM10 15V9l5.2 3z"/>',
        'tiktok' => '<path d="M16.6 3c.3 2.3 1.6 3.7 3.9 3.9v3a6.9 6.9 0 0 1-3.9-1.2v6.2a5.9 5.9 0 1 1-5.9-5.9h.5v3.1h-.5a2.8 2.8 0 1 0 2.8 2.8V3z"/>',
        'x' => '<path d="M17.8 3h3.1l-6.8 7.8L22 21h-6.2l-4.9-6.4L5.3 21H2.2l7.3-8.3L2 3h6.4l4.4 5.8zm-1.1 16.2h1.7L7.4 4.7H5.6z"/>',
        'zillow' => '<path d="M12 3 2.5 10.6l1.2 1.5L5 11.1V20h5.2v-5.2h3.6V20H19v-8.9l1.3 1 1.2-1.5z"/>',
        'realtor' => '<path d="M5 3h8.2c3.3 0 5.5 2 5.5 5 0 2.3-1.3 3.9-3.4 4.6L19.8 21h-4.4l-3.9-7.8H9V21H5zm4 3.4v3.5h3.8c1.3 0 2-.7 2-1.8s-.7-1.7-2-1.7z"/>',
        'google' => '<path d="M12 2.5 14.9 8.6l6.6.8-4.9 4.6 1.3 6.5L12 17.2l-5.9 3.3 1.3-6.5-4.9-4.6 6.6-.8z"/>',
    ];
@endphp
@if (! empty($links))
    <div class="social-row">
        <span class="social-label">{{ $label }}</span>
        <ul class="social-icons">
            @foreach ($links as $network => $url)
                @isset($icons[$network])
                    <li><a class="social-btn" href="{{ $url }}" target="_blank" rel="{{ ($me ?? true) ? 'me noopener' : 'noopener' }}" aria-label="{{ $who }} on {{ \Modules\Sites\Content\SocialLinks::NETWORKS[$network] }}" title="{{ \Modules\Sites\Content\SocialLinks::NETWORKS[$network] }}"><svg aria-hidden="true" viewBox="0 0 24 24" width="20" height="20" fill="currentColor">{!! $icons[$network] !!}</svg></a></li>
                @endisset
            @endforeach
        </ul>
    </div>
@endif
