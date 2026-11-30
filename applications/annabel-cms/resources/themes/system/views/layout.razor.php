<?php $assets->require('theme/annabel/system:styles'); ?>
<!doctype html>
<html lang="{{ $site->locale }}" data-theme-id="{{ $context->themeId }}" data-cm-theme="{{ $uiMode }}">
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
    <a href="#main" lang="{{ $texts->localeFor('nav.skip') ?? $site->locale }}">{{ $texts->get('nav.skip') }}</a>
    <header class="annabel-band"><a href="{{ $site->homeUrl }}">{{ $site->name }}</a></header>
    <main id="main" class="annabel-main">@yield('content')</main>
    <footer class="annabel-band">{{ $site->name }}</footer>
    {{ $assets->body() }}
</body>
</html>
