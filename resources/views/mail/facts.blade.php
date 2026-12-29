@use('NeuroMomentum\Plexus\Mail\Look')
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="{{ Look::TABLE }}">
<tr>
<td style="padding-top:18px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;">
@foreach ($facts as $label => $value)
<tr>
<td width="120" valign="top" style="width:120px;{{ $loop->first ? '' : 'border-top:1px solid #e4e4e7;' }}padding:8px 0;{{ Look::NOTE }}">{{ $label }}</td>
<td valign="top" style="{{ $loop->first ? '' : 'border-top:1px solid #e4e4e7;' }}padding:8px 0;font:400 14px/1.5 {{ Look::FONT }};color:#18181b;word-break:break-word;">{{ $value }}</td>
</tr>
@endforeach
</table>
</td>
</tr>
</table>
