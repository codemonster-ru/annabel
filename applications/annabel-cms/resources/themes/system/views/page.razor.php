@extends('layout.default')
@section('content')
    <div class="cm-container cm-container--md cms-page">
        <cm-stack>
            <cm-card element="article">
                <razor-slot name="header"><h1>{{ $page->title }}</h1></razor-slot>
                @if ($page->content->kind === 'components-v1')
                    {{ $page->content->html }}
                @else
                    <p class="cms-page__content">{{ $page->content->text }}</p>
                @endif
            </cm-card>
        </cm-stack>
    </div>
@endsection
