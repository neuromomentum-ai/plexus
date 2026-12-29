A run of {!! $flow_name !!} waits for your answer
@if ($link !== null && $shown !== null)

Read the text below, then answer on the run's page.
@endif

@include('plexus::mail.facts_text', ['facts' => \NeuroMomentum\Plexus\Mail\WaitMail::facts($flow_name, $due, $round, $run)])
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
{!! \NeuroMomentum\Plexus\Mail\Pages::offFor($run, $flow) !!}
@endif

@include('plexus::mail.foot_text', ['why' => 'You get this mail because your address is among those asked to answer waiting runs.'])
