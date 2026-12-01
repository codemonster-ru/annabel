<section class="annabel-features">
    @if (isset($contentData['heading']))
        <h2>{{ $contentData['heading'] }}</h2>
    @endif
    <ul class="annabel-features__items">
        @foreach ($contentData['items'] as $feature)
            <li>
                @if (isset($contentData['heading']))
                    <h3>{{ $feature['title'] }}</h3>
                @else
                    <h2>{{ $feature['title'] }}</h2>
                @endif
                @if (isset($feature['description']))
                    <p class="annabel-content-text">{{ $feature['description'] }}</p>
                @endif
                @if (isset($feature['actionLabel']))
                    @if ($context->isPreview)
                        <span>{{ $feature['actionLabel'] }}</span>
                    @else
                        <a href="{{ $feature['actionUrl'] }}">{{ $feature['actionLabel'] }}</a>
                    @endif
                @endif
            </li>
        @endforeach
    </ul>
</section>
