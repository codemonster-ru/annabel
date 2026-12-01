@extends('layout.default')
@section('content')
    <?php $assets->require('theme/example/fieldnotes:home-script'); ?>
    <h1>{{ $page->title }}</h1>
    @if ($page->content->kind === 'components-v1')
        {{ $page->content->html }}
    @else
        <p class="fieldnotes-text">{{ $page->content->text }}</p>
    @endif
    <details data-fieldnotes-about data-open-label="{{ $texts->get('home.about-open') }}"
        data-closed-label="{{ $texts->get('home.about-closed') }}">
        <summary><span data-fieldnotes-label>{{ $texts->get('home.about') }}</span></summary>
        <p>{{ $texts->get('home.about-text', ['name' => $site->name]) }}</p>
        <cm-checkbox id="fieldnotes-read" :label="$texts->get('home.mark-read')" indeterminate />
    </details>
@endsection
