@use('NeuroMomentum\Plexus\Mail\FailuresMail')
@use('NeuroMomentum\Plexus\Mail\Pages')
{!! FailuresMail::title($count, $flow_name) !!}

{!! $lead !!}

{!! implode(' | ', FailuresMail::COLUMNS) !!}
@foreach ($rows as $row)
{!! implode(' | ', [$row['run'], $row['step'], $row['failure'], $row['failed_at']]) !!}
@endforeach
@if ($more > 0)

{!! FailuresMail::capped($shown, $more, $link !== null) !!}
@endif

@if ($link !== null)
{!! $link !!}
@else
{!! Pages::OFF !!}
@endif

@include('plexus::mail.foot_text', ['why' => FailuresMail::WHY])
