@use('NeuroMomentum\Plexus\Mail\Look')
@component('plexus::mail.layout', ['pill' => 'Approval needed', 'why' => 'You get this mail because your address is among those asked to answer waiting runs.', 'app_name' => $app_name, 'message' => $message ?? null])
<div style="{{ Look::HEADING }}">A run of {{ $flow_name }} waits for your answer</div>
@if ($link !== null && $shown !== null)
<div style="{{ Look::LEAD }}">Read the text below, then answer on the run's page.</div>
@endif
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="{{ Look::TABLE }}">
<tr>
<td style="padding-top:18px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;">
@foreach (\NeuroMomentum\Plexus\Mail\WaitMail::facts($flow_name, $due, $round, $run) as $label => $value)
<tr>
<td width="120" valign="top" style="width:120px;{{ $loop->first ? '' : 'border-top:1px solid #e4e4e7;' }}padding:8px 0;{{ Look::NOTE }}">{{ $label }}</td>
<td valign="top" style="{{ $loop->first ? '' : 'border-top:1px solid #e4e4e7;' }}padding:8px 0;font:400 14px/1.5 {{ Look::FONT }};color:#18181b;word-break:break-word;">{{ $value }}</td>
</tr>
@endforeach
</table>
</td>
</tr>
</table>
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
<table role="presentation" class="plexus-button" cellpadding="0" cellspacing="0" border="0" style="{{ Look::TABLE }}">
<tr>
<td style="background:#c8260a;border-radius:8px;">
<a href="{{ $link }}" style="display:block;color:#ffffff;text-decoration:none;font:600 15px/1.3 {{ Look::FONT }};padding:12px 20px;text-align:center;">Open run {{ $run }}</a>
</td>
</tr>
</table>
<div style="{{ Look::NOTE }}padding-top:14px;">Or open this address:</div>
<div style="font:400 12px/1.5 ui-monospace, Menlo, Consolas, monospace;color:#52525b;word-break:break-all;">{{ $link }}</div>
<div style="{{ Look::NOTE }}padding-top:12px;">Nothing in this mail answers the run. You answer Yes or No on its page.</div>
@else
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="{{ Look::TABLE }}">
<tr>
<td style="background:#f4f4f5;border-radius:8px;padding:12px 16px;font:400 13px/1.55 {{ Look::FONT }};color:#52525b;">This application's Plexus dashboard is off, so this mail has no link. Run {{ $run }} of flow {{ $flow }}.</td>
</tr>
</table>
@endif
</td>
</tr>
</table>
@endcomponent
