@use('NeuroMomentum\Plexus\Mail\Look')
@php
    // The cards' look, written once in the head: a mail program cuts off a large mail. No value of a run goes in here.
    $rules = implode("\n", [
        '.g,.g table{'.Look::TABLE.'}',
        '.c{border:1px solid #e4e4e7;border-radius:8px;padding:16px}',
        '.n{font:600 14px/1.4 '.Look::FONT.';color:#18181b;word-break:break-word}',
        '.t{padding-left:12px;font:400 13px/1.4 '.Look::FONT.';color:#52525b}',
        // The space between two pills is 3px wide in this font, which the margin makes 8px.
        '.s{padding-top:10px;font:400 12px/1.4 '.Look::FONT.'}',
        '.p{'.Look::PILL.'margin-right:5px}',
        '.l{padding-top:14px;'.Look::LABEL.'}',
        '.b{'.Look::SMALL_BLOCK.'}',
    ]);
@endphp
@component('plexus::mail.layout', ['pill' => 'Weekly digest', 'why' => "You get this mail because your address is in the digest's list.", 'app_name' => $app_name, 'message' => $message ?? null, 'head_rules' => $rules])
<div style="{{ Look::HEADING }}">{{ count($rows) }} {{ count($rows) === 1 ? 'exchange' : 'exchanges' }} that a flow had with a model</div>
<div style="{{ Look::LEAD }}">{{ count($rows) === 1 ? 'It was' : 'They were' }} not mailed before.@if ($of > 1) Mail {{ $part }} of {{ $of }}.@endif</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="g">
@foreach ($rows as $row)
<tr><td height="18"></td></tr>
<tr><td class="c"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">
<tr><td class="n">{{ $row['flow_name'] }}</td><td class="t" align="right">{{ $row['time'] }}</td></tr></table><table role="presentation" width="100%" cellpadding="0" cellspacing="0">
<tr><td class="s"><span class="p">Fixed: {{ $row['fixed'] }}</span> <span class="p">Cost: {{ $row['cost'] }}</span></td></tr>
@foreach (['Input' => $row['input'], 'Output' => $row['output']] as $label => $text)
<tr><td class="l">{{ $label }}</td></tr>
<tr><td class="b" style="white-space:pre-wrap">{{ $text }}</td></tr>
@endforeach
</table></td></tr>
@endforeach
</table>
@endcomponent
