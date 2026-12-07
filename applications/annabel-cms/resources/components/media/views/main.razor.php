@if ($context->isPreview)
    <p>{{ $texts->get('media.preview') }}</p>
@elseif ($media === null)
    <p>{{ $texts->get('media.unavailable') }}</p>
@elseif ($media['width'] !== null && $media['height'] !== null)
    <img class="annabel-media" src="{{ $media['url'] }}" alt="{{ $media['alt'] }}" width="{{ $media['width'] }}" height="{{ $media['height'] }}" loading="lazy" decoding="async">
@else
    <p><a href="{{ $media['url'] }}">{{ $media['name'] }}</a></p>
@endif
