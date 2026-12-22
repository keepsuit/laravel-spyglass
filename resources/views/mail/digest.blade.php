{{-- In HTML blocks, Markdown leaves the text alone: a message cannot add a link or lose its underscores.
     A blank line would end the block. --}}
<x-mail::message>
<h1>{{ $heading }}</h1>

@foreach ($sections as $title => $lines)
<h2>{{ $title }}</h2>
<ul style="margin: 0 0 24px; padding-left: 20px;">
@foreach ($lines as $line)
<li style="margin-bottom: 4px; line-height: 1.5em;">{{ preg_replace('/[\r\n]+/', ' ', $line) }}</li>
@endforeach
</ul>

@endforeach
@if ($muted > 0)
<p style="font-size: 14px;">{{ $muted }} muted {{ $muted === 1 ? 'key' : 'keys' }}, listed on the Alerts page.</p>

@endif
@if ($url !== null)
<x-mail::button :url="$url">
Open the alerts
</x-mail::button>
@endif
</x-mail::message>
