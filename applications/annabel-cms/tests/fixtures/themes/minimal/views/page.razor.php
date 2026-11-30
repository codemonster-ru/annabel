@extends('layout.default')
@section('content')
    <cm-container size="md">
        <cm-card>
            <razor-slot name="header"><h1>{{ $page->title }}</h1></razor-slot>
            <?php $lines = preg_split('/\r\n|\r|\n/u', $page->content->text) ?: []; ?>
            <p>
                @foreach ($lines as $index => $line)
                    @if ($index > 0)<br>@endif
                    {{ $line }}
                @endforeach
            </p>
        </cm-card>
    </cm-container>
@endsection
