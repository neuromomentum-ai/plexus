A run of {!! $flow_name !!} waits for your answer
@if ($link !== null && $shown !== null)

Read the text below, then answer on the run's page.
@endif

@foreach (\NeuroMomentum\Plexus\Mail\WaitMail::facts($flow_name, $due, $round, $run) as $label => $value)
{!! $label !!}: {!! $value !!}
@endforeach
@if ($question !== null)

Question
{!! $question !!}
@endif
@if ($shown !== null)

What you are asked to read
{!! $shown !!}
@if ($cut !== null)

@include('plexus::mail.cut')

@endif
@endif

@if ($link !== null)
{!! $link !!}

Nothing in this mail answers the run. You answer Yes or No on its page.
@else
This application's Plexus dashboard is off, so this mail has no link. Run {!! $run !!} of flow {!! $flow !!}.
@endif

@include('plexus::mail.foot_text', ['why' => 'You get this mail because your address is among those asked to answer waiting runs.'])
