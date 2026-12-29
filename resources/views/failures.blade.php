@use('NeuroMomentum\Plexus\Mail\FailuresMail')
@use('NeuroMomentum\Plexus\Mail\Look')
@use('NeuroMomentum\Plexus\Mail\Pages')
@php($cell = 'border-bottom:1px solid #e4e4e7;padding:8px 8px 8px 0;font:400 13px/1.5 '.Look::FONT.';color:#18181b;word-break:break-word;')
@component('plexus::mail.layout', ['pill' => 'Runs failed', 'why' => FailuresMail::WHY, 'app_name' => $app_name, 'message' => $message ?? null])
<div style="{{ Look::HEADING }}">{{ FailuresMail::title($count, $flow_name) }}</div>
<div style="{{ Look::LEAD }}">{{ $lead }}</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="{{ Look::TABLE }}">
<tr>
<td style="padding-top:22px;">
<table width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;">
<tr>
@foreach (FailuresMail::COLUMNS as $column)
<th align="left" valign="top" style="border-bottom:1px solid #a1a1aa;padding:8px 8px 8px 0;font:600 13px/1.5 {{ Look::FONT }};color:#52525b;">{{ $column }}</th>
@endforeach
</tr>
@foreach ($rows as $row)
<tr>
<td valign="top" style="{{ $cell }}">@if ($row['link'] !== null)<a href="{{ $row['link'] }}" style="color:#18181b;text-decoration:underline;">{{ $row['run'] }}</a>@else{{ $row['run'] }}@endif</td>
<td valign="top" style="{{ $cell }}">{{ $row['step'] }}</td>
<td valign="top" style="{{ $cell }}">{{ $row['failure'] }}</td>
<td valign="top" style="{{ $cell }}">{{ $row['failed_at'] }}</td>
</tr>
@endforeach
</table>
@if ($more > 0)
<div style="{{ Look::NOTE }}padding-top:12px;">{{ FailuresMail::capped($shown, $more, $link !== null) }}</div>
@endif
</td>
</tr>
</table>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="{{ Look::TABLE }}">
<tr>
<td style="padding-top:24px;">
@if ($link !== null)
@include('plexus::mail.button', ['text' => 'Open the runs that failed'])
@else
@include('plexus::mail.off', ['text' => Pages::OFF])
@endif
</td>
</tr>
</table>
@endcomponent
