{{-- CT5: the line under a stock photo. Links to the photographer and the source, as their terms ask; never followed for ranking. --}}
@php($by = trim((string) ($credit['by'] ?? '')))
@php($rel = 'nofollow noopener')
Stock photo.
@if ($by !== '')
    Photo by @if (str_starts_with((string) ($credit['by_url'] ?? ''), 'https://'))<a href="{{ $credit['by_url'] }}" rel="{{ $rel }}" target="_blank">{{ $by }}</a>@else{{ $by }}@endif
    on
@else
    From
@endif
@if (str_starts_with((string) ($credit['page'] ?? ''), 'https://'))<a href="{{ $credit['page'] }}" rel="{{ $rel }}" target="_blank">{{ $credit['source'] ?? 'the source' }}</a>@else{{ $credit['source'] ?? '' }}@endif
@if (trim((string) ($credit['licence'] ?? '')) !== '')
    (@if (str_starts_with((string) ($credit['licence_url'] ?? ''), 'https://'))<a href="{{ $credit['licence_url'] }}" rel="{{ $rel }}" target="_blank">{{ $credit['licence'] }}</a>@else{{ $credit['licence'] }}@endif)
@endif
