@use('NeuroMomentum\Plexus\Mail\FailedMail')
@use('NeuroMomentum\Plexus\Mail\Look')
@use('NeuroMomentum\Plexus\Mail\Pages')
@use('NeuroMomentum\Plexus\Models\Run')
@component('plexus::mail.layout', ['pill' => 'Run failed', 'why' => FailedMail::WHY, 'app_name' => $app_name, 'message' => $message ?? null])
<div style="{{ Look::HEADING }}">{{ FailedMail::heading($flow_name, $again) }}</div>
@if (FailedMail::lead($step, $ended_by_step, $went_on_from, $at_item) !== null)
<div style="{{ Look::LEAD }}">{{ FailedMail::lead($step, $ended_by_step, $went_on_from, $at_item) }}</div>
@endif
@include('plexus::mail.facts', ['facts' => FailedMail::facts($flow_name, $failed_at, $step, $failure, $tried, $started_by, $run)])
@if ($error !== null)
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="{{ Look::TABLE }}">
<tr>
<td style="padding-top:22px;">
@if ($error === Run::NO_ERROR)
<div style="{{ Look::NOTE }}">{{ $error }}</div>
@else
@include('plexus::mail.label', ['text' => FailedMail::label($ended_by_step)])
@include('plexus::mail.block', ['text' => $error])
@if ($cut !== null)
<div style="{{ Look::NOTE }}padding-top:8px;">@include('plexus::mail.cut')</div>
@endif
@endif
</td>
</tr>
</table>
@endif
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="{{ Look::TABLE }}">
<tr>
<td style="padding-top:24px;">
@if ($link !== null)
@include('plexus::mail.button', ['text' => Pages::openRun($run)])
@if ($can_go_on)
<div style="{{ Look::NOTE }}padding-top:12px;">{{ FailedMail::GO_ON }}</div>
@endif
@else
@include('plexus::mail.off', ['text' => Pages::offFor($run, $flow)])
@endif
</td>
</tr>
</table>
@endcomponent
