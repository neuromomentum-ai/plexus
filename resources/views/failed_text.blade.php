@use('NeuroMomentum\Plexus\Mail\FailedMail')
@use('NeuroMomentum\Plexus\Mail\Pages')
@use('NeuroMomentum\Plexus\Models\Run')
{!! FailedMail::heading($flow_name, $again) !!}
@if (FailedMail::lead($step, $ended_by_step, $went_on_from, $at_item) !== null)

{!! FailedMail::lead($step, $ended_by_step, $went_on_from, $at_item) !!}
@endif

@include('plexus::mail.facts_text', ['facts' => FailedMail::facts($flow_name, $failed_at, $step, $failure, $tried, $started_by, $run)])
@if ($error !== null)

@if ($error !== Run::NO_ERROR)
{!! FailedMail::label($ended_by_step) !!}
@endif
{!! $error !!}
@if ($cut !== null)

@include('plexus::mail.cut')

@endif
@endif

@if ($link !== null)
{!! $link !!}
@if ($can_go_on)

{!! FailedMail::GO_ON !!}
@endif
@else
{!! Pages::offFor($run, $flow) !!}
@endif

@include('plexus::mail.foot_text', ['why' => FailedMail::WHY])
