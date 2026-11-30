@extends('layout.default')
@section('content')
    <cm-container size="md" class="cms-page">
        <cm-stack>
            <cm-card element="article">
                <razor-slot name="header"><h1>{{ $page->title }}</h1></razor-slot>
                <p class="cms-page__content">{{ $page->content->text }}</p>
            </cm-card>
        </cm-stack>
    </cm-container>
@endsection
