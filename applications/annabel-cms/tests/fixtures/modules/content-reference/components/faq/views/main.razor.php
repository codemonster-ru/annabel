<section data-annabel-disclosure aria-labelledby="{{ $context->domId }}-heading">
    <h2 id="{{ $context->domId }}-heading">{{ $texts->get('component.name') }}</h2>
    <div data-annabel-disclosure-native>
        @foreach ($contentData['items'] as $item)
            <details>
                <summary>{{ $item['question'] }}</summary>
                <p class="annabel-content-text">{{ $item['answer'] }}</p>
            </details>
        @endforeach
    </div>
    @if (!$context->isPreview)
        <?php
        $accordionItems = [];
        foreach ($contentData['items'] as $index => $item) {
            $accordionItems[] = [
                'id' => 'item-' . ($index + 1),
                'title' => $item['question'],
                'content' => $item['answer'],
            ];
        }
        ?>
        <div hidden data-annabel-disclosure-enhanced>
            <cm-accordion :id="$context->domId" :items="$accordionItems" :multiple="$settings['allowMultiple']" />
        </div>
    @endif
</section>
