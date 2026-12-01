@extends('layout.default')
@section('content')
    <cm-container size="md">
        <cm-card>
            <razor-slot name="header"><h1>{{ $page->title }}</h1></razor-slot>
            @if ($page->content->kind === 'components-v1')
                {{ $page->content->html }}
            @else
                <?php $lines = preg_split('/\r\n|\r|\n/u', $page->content->text) ?: []; ?>
                <p>
                    @foreach ($lines as $index => $line)
                        @if ($index > 0)<br>@endif
                        {{ $line }}
                    @endforeach
                </p>
            @endif
        </cm-card>
    </cm-container>
@endsection
