<header class="annabel-publication-heading">
    @if ($publication['author'] !== '' || $publication['date'] !== null)
        <p class="annabel-publications__details">
            @if ($publication['author'] !== '')
                <span>{{ $publication['author'] }}</span>
            @endif
            @if ($publication['date'] !== null)
                <time datetime="{{ $publication['date'] }}">{{ $publication['dateLabel'] }}</time>
            @endif
        </p>
    @endif
    @if ($publication['excerpt'] !== '')
        <p class="annabel-content-text">{{ $publication['excerpt'] }}</p>
    @endif
    @if ($publication['cover'] !== null)
        <img class="annabel-publications__cover" src="{{ $publication['cover']['url'] }}" alt="{{ $publication['cover']['alt'] }}" width="{{ $publication['cover']['width'] }}" height="{{ $publication['cover']['height'] }}" decoding="async">
    @endif
</header>
