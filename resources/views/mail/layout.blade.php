{{-- Styles are inline and boxes are tables: mail clients drop the rest. --}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title>{{ $heading }}</title>
</head>
<body style="margin: 0; padding: 0; background: #ffffff; -webkit-text-size-adjust: 100%;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; font-size: 14px; line-height: 1.5; color: #17181a;">
<tr>
<td align="center" style="padding: 16px 8px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width: 600px; border: 1px solid #d5d8dc; border-radius: 4px; text-align: left;">
<tr>
<td style="padding: 20px 28px; border-bottom: 1px solid #e3e5e8;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
<tr>
<td style="font-size: 17px; font-weight: 600; letter-spacing: -0.01em;"><span style="color: #ff4b00;">&#9679;</span>&nbsp;Spyglass</td>
@if ($url !== null)
<td align="right"><a href="{{ $url }}" style="display: inline-block; padding: 7px 14px; border-radius: 4px; background: #cc4308; color: #ffffff; font-size: 13px; font-weight: 600; text-decoration: none; white-space: nowrap;">{{ $button }}</a></td>
@endif
</tr>
</table>
</td>
</tr>
<tr>
<td style="padding: 24px 28px 28px;">
<h1 style="margin: 0; font-size: 19px; line-height: 1.3; font-weight: 600;">{{ $heading }}</h1>
<p style="margin: 4px 0 0; font-size: 13px; color: #55595e;">{{ $context }}</p>
@yield('content')
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top: 28px;">
<tr>
<td style="padding: 12px 14px; border: 1px solid #c9dcec; background: #f4f9fd; font-size: 13px; word-break: break-word;">@yield('note')</td>
</tr>
</table>
</td>
</tr>
</table>
</td>
</tr>
</table>
</body>
</html>
