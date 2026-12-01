<h1>{{ $heading }}</h1>
<p class="{{ $messageClass }}">{{ $notice }}</p>
@if($contact !== 0)
    <p>{{ $contactLabel }}: {{ $contact }}</p>
@endif
