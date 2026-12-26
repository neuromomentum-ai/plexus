{!! count($rows) !!} {!! count($rows) === 1 ? 'exchange' : 'exchanges' !!} that a flow had with a model

{!! (count($rows) === 1 ? 'It was' : 'They were').' not mailed before.'.($of > 1 ? " Mail {$part} of {$of}." : '') !!}
@foreach ($rows as $row)

{!! $row['flow_name'] !!}
{!! $row['time'] !!}
Fixed: {!! $row['fixed'] !!}
Cost: {!! $row['cost'] !!}
Input
{!! $row['input'] !!}
Output
{!! $row['output'] !!}
@endforeach

@include('plexus::mail.foot_text', ['why' => "You get this mail because your address is in the digest's list."])
