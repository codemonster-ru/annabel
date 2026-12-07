@if ($context->isPreview || $listing === null)
    <p>{{ $texts->get('feed.preview') }}</p>
@else
    <section class="annabel-publications">
        @if ($listing['rubrics'] !== [] || $listing['rubric'] !== null)
            <nav aria-label="{{ $texts->get('feed.rubrics') }}">
                <ul class="annabel-publications__links">
                    <li><a href="{{ $listing['allUrl'] }}" aria-current="{{ $listing['rubric'] === null ? 'true' : 'false' }}">{{ $texts->get('feed.all') }}</a></li>
                    @foreach ($listing['rubrics'] as $rubric)
                        <li><a href="{{ $rubric['url'] }}" aria-current="{{ $rubric['url'] === ($listing['rubric']['url'] ?? null) ? 'true' : 'false' }}">{{ $rubric['name'] }}</a></li>
                    @endforeach
                </ul>
            </nav>
        @endif
        @if ($listing['cards'] === [])
            <p>{{ $texts->get('feed.empty') }}</p>
        @else
            <ul class="annabel-publications__grid">
                @foreach ($listing['cards'] as $card)
                    <li>
                        <article>
                            <cm-card>
                                @if ($card['cover'] !== null)
                                    <img class="annabel-publications__cover" src="{{ $card['cover']['url'] }}" alt="{{ $card['cover']['alt'] }}" width="{{ $card['cover']['width'] }}" height="{{ $card['cover']['height'] }}" loading="lazy" decoding="async">
                                @endif
                                <h2><a href="{{ $card['url'] }}">{{ $card['title'] }}</a></h2>
                                <p class="annabel-publications__details">
                                    <span>{{ $texts->get($card['kind'] === 'news' ? 'feed.news' : 'feed.article') }}</span>
                                    @if ($card['author'] !== '')
                                        <span>{{ $card['author'] }}</span>
                                    @endif
                                    @if ($card['date'] !== null)
                                        <time datetime="{{ $card['date'] }}">{{ $card['dateLabel'] }}</time>
                                    @endif
                                </p>
                                @if ($card['excerpt'] !== '')
                                    <p class="annabel-content-text">{{ $card['excerpt'] }}</p>
                                @endif
                                @if ($card['rubrics'] !== [])
                                    <ul class="annabel-publications__links">
                                        @foreach ($card['rubrics'] as $rubric)
                                            <li><a href="{{ $rubric['url'] }}">{{ $rubric['name'] }}</a></li>
                                        @endforeach
                                    </ul>
                                @endif
                            </cm-card>
                        </article>
                    </li>
                @endforeach
            </ul>
        @endif
        @if ($listing['previous'] !== null || $listing['next'] !== null)
            <nav aria-label="{{ $texts->get('feed.pagination') }}">
                <ul class="annabel-publications__links">
                    @if ($listing['previous'] !== null)
                        <li><a rel="prev" href="{{ $listing['previous'] }}">{{ $texts->get('feed.previous') }}</a></li>
                    @endif
                    <li>{{ sprintf($texts->get('feed.page'), $listing['page']) }}</li>
                    @if ($listing['next'] !== null)
                        <li><a rel="next" href="{{ $listing['next'] }}">{{ $texts->get('feed.next') }}</a></li>
                    @endif
                </ul>
            </nav>
        @endif
    </section>
@endif
