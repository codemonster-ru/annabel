@extends('layout.default')
@section('content')
    <article>
        <h1>{{ $page->title }}</h1>
        <p class="fieldnotes-text">{{ $page->content->text }}</p>
    </article>
@endsection
