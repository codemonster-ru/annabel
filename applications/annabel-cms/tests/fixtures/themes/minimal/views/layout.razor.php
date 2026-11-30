<?php $assets->require('ui/codemonster:styles'); ?>
<!doctype html>
<html lang="{{ $site->locale }}" data-cm-theme="{{ $uiMode }}" data-theme-id="{{ $context->themeId }}">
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
    <a href="#main" lang="en">Skip to content</a>
    <header><a href="{{ $site->homeUrl }}">{{ $site->name }}</a></header>
    <main id="main">@yield('content')</main>
    <footer>{{ $site->name }}</footer>
    {{ $assets->body() }}
</body>
</html>
