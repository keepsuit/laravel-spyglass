{!! $heading !!}
{!! $context !!}
@foreach (array_filter(['Open alerts' => $open, 'Last 24 hours' => $counts, 'Resolved since the last digest' => $resolved]) as $title => $rows)

{!! $title !!}
@foreach ($rows as $row)
- {!! $row['title'] !!}{!! $row['note'] === null ? '' : ' ('.$row['note'].')' !!}
@endforeach
@endforeach

@if ($muted > 0)
Muted keys: {!! $muted !!}
@endif
@if ($url !== null)
Open the alerts: {!! $url !!}
@endif
