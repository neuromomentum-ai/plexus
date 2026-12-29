@use('NeuroMomentum\Plexus\Mail\Look')
@component('plexus::mail.layout', ['pill' => 'Approval needed', 'why' => 'You get this mail because your address is among those asked to answer waiting runs.', 'app_name' => $app_name, 'message' => $message ?? null])
<div style="{{ Look::HEADING }}">A run of {{ $flow_name }} waits for your answer</div>
@if ($link !== null && $shown !== null)
<div style="{{ Look::LEAD }}">Read the text below, then answer on the run's page.</div>
@endif
@include('plexus::mail.facts', ['facts' => \NeuroMomentum\Plexus\Mail\WaitMail::facts($flow_name, $due, $round, $run)])
@if ($question !== null)
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="{{ Look::TABLE }}">
<tr>
<td style="padding-top:22px;">
@include('plexus::mail.label', ['text' => 'Question'])
<div style="font:600 17px/1.4 {{ Look::FONT }};color:#18181b;word-break:break-word;">{{ $question }}</div>
</td>
</tr>
</table>
@endif
@if ($shown !== null)
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="{{ Look::TABLE }}">
<tr>
<td style="padding-top:22px;">
@include('plexus::mail.label', ['text' => 'What you are asked to read'])
@include('plexus::mail.block', ['text' => $shown])
@if ($cut !== null)
<div style="{{ Look::NOTE }}padding-top:8px;">@include('plexus::mail.cut')</div>
@endif
</td>
</tr>
</table>
@endif
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="{{ Look::TABLE }}">
<tr>
<td style="padding-top:24px;">
@if ($link !== null)
@include('plexus::mail.button', ['text' => \NeuroMomentum\Plexus\Mail\Pages::openRun($run)])
<div style="{{ Look::NOTE }}padding-top:12px;">Nothing in this mail answers the run. You answer Yes or No on its page.</div>
@else
@include('plexus::mail.off', ['text' => \NeuroMomentum\Plexus\Mail\Pages::offFor($run, $flow)])
@endif
</td>
</tr>
</table>
@endcomponent
