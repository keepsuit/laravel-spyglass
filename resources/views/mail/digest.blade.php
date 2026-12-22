@extends('spyglass::mail.layout')

@section('content')
@foreach (array_filter(['Open alerts' => $open, 'Last 24 hours' => $counts, 'Resolved since the last digest' => $resolved]) as $title => $rows)
@include('spyglass::mail.label', ['text' => $title.' ('.count($rows).')'])
@if ($title === 'Last 24 hours')
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; line-height: 1.6;">
@foreach ($rows as $row)
<tr>
<td style="padding: 5px 10px; background: #f1f2f4; border-bottom: 3px solid #ffffff; word-break: break-word;">{{ $row['title'] }}</td>
<td align="right" style="padding: 5px 10px; background: #f1f2f4; border-bottom: 3px solid #ffffff; color: #55595e; white-space: nowrap; vertical-align: top;">{{ $row['note'] }}</td>
</tr>
@endforeach
</table>
@else
@foreach ($rows as $row)
<p style="margin: 0 0 10px; word-break: break-word;">@if ($row['url'] !== null)<a href="{{ $row['url'] }}" style="font-weight: 600; color: #2f6a9a; text-decoration: none;">{{ $row['title'] }}</a>@else<strong style="font-weight: 600;">{{ $row['title'] }}</strong>@endif
@if ($row['note'] !== null)
<br><span style="font-size: 12px; color: #55595e;">{{ $row['note'] }}</span>
@endif
</p>
@endforeach
@endif
@endforeach
@endsection

@section('note')
@if ($muted > 0)
<strong>{{ $muted }} muted {{ $muted === 1 ? 'key' : 'keys' }}</strong>, never sent on a channel.<br>
@endif
This email was triggered by <strong>spyglass:digest</strong>, sent once a day when there is something to report.
@endsection
