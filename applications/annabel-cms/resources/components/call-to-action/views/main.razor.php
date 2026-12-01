<section class="annabel-cta annabel-cta--{{ $settings['emphasis'] }}">
    <h2>{{ $contentData['heading'] }}</h2>
    @if (isset($contentData['body']))
        <p class="annabel-content-text">{{ $contentData['body'] }}</p>
    @endif
    @if ($context->isPreview)
        <span>{{ $contentData['label'] }}</span>
    @else
        <a href="{{ $contentData['url'] }}">{{ $contentData['label'] }}</a>
    @endif
</section>
