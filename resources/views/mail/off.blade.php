@use('NeuroMomentum\Plexus\Mail\Look')
{{-- The text stands between tags, where a quote needs no escaping. --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="{{ Look::TABLE }}">
<tr>
<td style="background:#f4f4f5;border-radius:8px;padding:12px 16px;font:400 13px/1.55 {{ Look::FONT }};color:#52525b;">{!! htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE) !!}</td>
</tr>
</table>
