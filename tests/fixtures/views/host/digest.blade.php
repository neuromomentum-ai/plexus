<!DOCTYPE html>
<html>
<body>
<p>{{ count($rows) }} {{ count($rows) === 1 ? 'exchange' : 'exchanges' }} that a flow had with a model and that were not mailed before.
@if ($of > 1)
Mail {{ $part }} of {{ $of }}.
@endif
</p>
@foreach ($rows as $row)
<hr>
<p>
Time: {{ $row['time'] }}<br>
Flow: {{ $row['flow'] }}<br>
Fixed: {{ $row['fixed'] }}<br>
Cost: {{ $row['cost'] }}
</p>
<p style="white-space: pre-wrap">Input: {{ $row['input'] }}</p>
<p style="white-space: pre-wrap">Output: {{ $row['output'] }}</p>
@endforeach
</body>
</html>
