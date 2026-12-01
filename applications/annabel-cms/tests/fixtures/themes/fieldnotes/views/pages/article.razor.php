@extends('layout.default')
@section('content')
    <article>
        <h1>{{ $page->title }}</h1>
        @if ($page->content->kind === 'components-v1')
            {{ $page->content->html }}
        @else
            <p class="fieldnotes-text">{{ $page->content->text }}</p>
        @endif
    </article>
@endsection
