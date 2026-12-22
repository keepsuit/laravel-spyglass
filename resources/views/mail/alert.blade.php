{{-- In HTML blocks, Markdown leaves the text alone: a message cannot add a link or lose its underscores. --}}
<x-mail::message>
<h1>{{ $heading }}</h1>

@if ($lines !== [])
<p>
@foreach ($lines as $line)
{{ $line }}<br>
@endforeach
</p>
@endif

@if ($url !== null)
<x-mail::button :url="$url" color="error">
Open in Spyglass
</x-mail::button>

@if ($promptUrl !== null)
[Report for a coding agent]({{ $promptUrl }}) ·
@endif
[Mute it on the Alerts page]({{ $alertsUrl }})
@endif
</x-mail::message>
