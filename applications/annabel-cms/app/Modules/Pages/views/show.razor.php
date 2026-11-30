@extends('pages::layout')

@section('content')
    <cm-container element="main" size="md" class="cms-page">
        <cm-stack>
            <cm-card element="article" :title="$title">
                <p class="cms-page__content">{{ $content }}</p>
            </cm-card>
        </cm-stack>
    </cm-container>
@endsection
