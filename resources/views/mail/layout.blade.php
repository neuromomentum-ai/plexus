@use('NeuroMomentum\Plexus\Mail\Look')
<!DOCTYPE html>
<html lang="en" style="color-scheme:light;">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<style>
@media (max-width: 480px) {
.plexus-ground { padding: 24px 12px !important }
.plexus-button { width: 100% !important }
}
{{ $head_rules ?? '' }}
</style>
</head>
<body style="margin:0;padding:0;background:#fafafa;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="{{ Look::TABLE }}">
<tr>
<td class="plexus-ground" style="background:#fafafa;padding:24px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="{{ Look::TABLE }}width:100%;max-width:600px;background:#ffffff;border:1px solid #e4e4e7;border-radius:12px;margin:0 auto;">
<tr>
<td style="padding:20px 28px;border-bottom:1px solid #e4e4e7;background:#ffffff;border-radius:11px 11px 0 0;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="{{ Look::TABLE }}">
<tr>
@isset($message)
<td width="28" style="width:28px;padding-right:10px;"><img src="{{ $message->embed(\NeuroMomentum\Plexus\Mail\Mark::PNG) }}" width="28" height="28" alt="" style="display:block;"></td>
@endisset
<td style="font:600 18px/28px {{ Look::FONT }};color:#18181b;">Plexus</td>
<td align="right">@include('plexus::mail.pill', ['text' => $pill])</td>
</tr>
</table>
</td>
</tr>
<tr>
<td style="padding:28px;">
{{ $slot }}
</td>
</tr>
<tr>
<td style="padding:16px 28px;border-top:1px solid #e4e4e7;background:#fafafa;border-radius:0 0 11px 11px;font:400 12px/1.6 {{ Look::FONT }};color:#52525b;">
<div>Sent by Plexus in {{ $app_name }}.</div>
<div>{{ $why }}</div>
</td>
</tr>
</table>
</td>
</tr>
</table>
</body>
</html>
