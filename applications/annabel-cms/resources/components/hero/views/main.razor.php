<section class="annabel-hero annabel-hero--{{ $settings['variant'] }}">
    <h2>{{ $contentData['heading'] }}</h2>
    @if (isset($contentData['body']))
        <p class="annabel-content-text">{{ $contentData['body'] }}</p>
    @endif
    @if (isset($contentData['actionLabel']))
        @if ($context->isPreview)
            <span>{{ $contentData['actionLabel'] }}</span>
        @else
            <a href="{{ $contentData['actionUrl'] }}">{{ $contentData['actionLabel'] }}</a>
        @endif
    @endif
</section>
