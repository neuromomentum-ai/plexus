@use('NeuroMomentum\Plexus\Mail\Look')
<table role="presentation" class="plexus-button" cellpadding="0" cellspacing="0" border="0" style="{{ Look::TABLE }}">
<tr>
<td style="background:#c8260a;border-radius:8px;">
<a href="{{ $link }}" style="display:block;color:#ffffff;text-decoration:none;font:600 15px/1.3 {{ Look::FONT }};padding:12px 20px;text-align:center;">{{ $text }}</a>
</td>
</tr>
</table>
<div style="{{ Look::NOTE }}padding-top:14px;">Or open this address:</div>
<div style="font:400 12px/1.5 ui-monospace, Menlo, Consolas, monospace;color:#52525b;word-break:break-all;">{{ $link }}</div>
