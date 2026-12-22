@extends('spyglass::mail.layout')

@section('content')
@include('spyglass::mail.label', ['text' => 'Alert'])
<p style="margin: 0; font-size: 15px; font-weight: 600; word-break: break-word;">@if ($url !== null)<a href="{{ $url }}" style="color: #2f6a9a; text-decoration: none;">{{ $alert }}</a>@else{{ $alert }}@endif</p>
@foreach ($text as $line)
<p style="margin: 4px 0 0; font-size: 13px; color: #55595e; word-break: break-word;">{{ $line }}</p>
@endforeach
@if ($detail !== null)
<div style="margin: 14px 0 0; padding: 12px 14px; border-radius: 4px; background: #f1f2f4; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; line-height: 1.6; word-break: break-word;">{{ $detail }}</div>
@endif
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top: 16px; font-size: 13px;">
@foreach ($facts as $label => $value)
<tr>
<td width="34%" style="padding: 5px 12px 5px 0; color: #71767c; vertical-align: top;">{{ $label }}</td>
<td style="padding: 5px 10px; background: #f1f2f4; border-bottom: 3px solid #ffffff; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; line-height: 1.6; word-break: break-word;">{{ $value }}</td>
</tr>
@endforeach
</table>
@endsection

@section('note')
This email was triggered by the condition <strong>{{ $condition }}</strong>.
@if ($promptUrl !== null)
<br><a href="{{ $promptUrl }}" style="color: #17181a;">Report for a coding agent</a> &nbsp;&middot;&nbsp;
@elseif ($alertsUrl !== null)
<br>
@endif
@if ($alertsUrl !== null)
<a href="{{ $alertsUrl }}" style="color: #17181a;">Mute it on the Alerts page</a>
@endif
@endsection
