<?php $assets->require('theme/example/fieldnotes:styles'); ?>
<!doctype html>
<html lang="{{ $site->locale }}" data-theme-id="{{ $context->themeId }}"
    data-palette="{{ $settings['palette'] }}" data-cm-theme="{{ $uiMode }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $meta->title }}</title>
    @if ($meta->description !== null)
        <meta name="description" content="{{ $meta->description }}">
    @endif
    @if ($meta->canonicalUrl !== null)
        <link rel="canonical" href="{{ $meta->canonicalUrl }}">
    @endif
    {{ $assets->head() }}
</head>
<body>
    <a href="#main">{{ $texts->get('nav.skip') }}</a>
    @include('partials.header')
    <main id="main" class="fieldnotes-inner">@yield('content')</main>
    <footer class="fieldnotes-inner">{{ $site->name }}</footer>
    {{ $assets->body() }}
</body>
</html>
