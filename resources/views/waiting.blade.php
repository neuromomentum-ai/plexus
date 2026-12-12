<!DOCTYPE html>
<html>
<body>
<p>A run of {{ $flow }} waits for your answer.
@if ($round > 1)
This is round {{ $round }}.
@endif
</p>
@if ($question !== null)
<p>Question: {{ $question }}</p>
@endif
@if ($shown !== null)
<p style="white-space: pre-wrap">{{ $shown }}</p>
@endif
@if ($due !== null)
<p>Answer by: {{ $due }}</p>
@endif
<p>Run: {{ $run }}</p>
@if ($link !== null)
<p><a href="{{ $link }}">{{ $link }}</a></p>
@endif
</body>
</html>
