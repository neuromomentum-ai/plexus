<!DOCTYPE html>
<html>
<body>
<p>Run {{ $run }} of {{ $flow_name }} ({{ $flow }}) failed{{ $again ? ' again' : '' }} at {{ $failed_at }}.</p>
@if ($step !== null)
<p>{{ $ended_by_step ? 'Ended by' : 'Step' }}: {{ $step }}@if ($went_on_from !== null), from {{ $went_on_from }}@endif</p>
@endif
<p>{{ $failure }}, tried {{ $tried }}, started by {{ $started_by }}.</p>
@if ($error !== null)
<p style="white-space: pre-wrap">{{ $error }}</p>
@endif
@if ($cut !== null)
<p>{{ $cut['shown'] }} of {{ $cut['of'] }}</p>
@endif
@if ($can_go_on)
<p>It can go on.</p>
@endif
@if ($link !== null)
<p><a href="{{ $link }}">{{ $link }}</a></p>
@endif
<p>{{ $app_name }}</p>
</body>
</html>
