{!! $heading !!}: {!! $alert !!}
{!! $context !!}

@foreach (array_filter([$detail, ...$text]) as $line)
{!! $line !!}
@endforeach
@foreach ($facts as $label => $value)
{!! $label !!}: {!! $value !!}
@endforeach

@foreach (array_filter(['Open in Spyglass' => $url, 'Report for a coding agent' => $promptUrl, 'Mute it on the Alerts page' => $alertsUrl]) as $label => $link)
{!! $label !!}: {!! $link !!}
@endforeach
