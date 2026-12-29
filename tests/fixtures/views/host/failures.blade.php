<!DOCTYPE html>
<html>
<body>
<p>{{ $count }} more of {{ $flow_name }} ({{ $flow }}) after run {{ $first_run }}. {{ $lead }}</p>
@foreach ($rows as $row)
<p><a href="{{ $row['link'] }}">{{ $row['run'] }}</a> {{ $row['step'] }} {{ $row['failure'] }} {{ $row['failed_at'] }}</p>
@endforeach
<p>{{ $shown }} shown, {{ $more }} more, {{ $link }}, {{ $app_name }}</p>
</body>
</html>
