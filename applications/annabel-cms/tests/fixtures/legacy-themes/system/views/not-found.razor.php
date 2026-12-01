@extends('layout.default')
@section('content')
    <cm-container size="md">
        <h1 lang="{{ $texts->localeFor('error.not-found') ?? $site->locale }}">{{ $texts->get('error.not-found') }}</h1>
    </cm-container>
@endsection
