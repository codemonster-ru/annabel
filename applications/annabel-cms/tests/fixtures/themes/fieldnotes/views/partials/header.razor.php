<header class="fieldnotes-inner fieldnotes-header">
    <a href="{{ $site->homeUrl }}">{{ $site->name }}</a>
    @if ($settings['showAnnouncement'] && $settings['announcement'] !== '')
        <p>{{ $settings['announcement'] }}</p>
    @endif
</header>
