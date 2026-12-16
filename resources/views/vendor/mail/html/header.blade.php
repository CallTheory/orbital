@props(['url'])
@php
    // The platform operator's own logo when they've uploaded one
    // (Platform Settings → Branding); otherwise their platform name as
    // text. Never Laravel's logo, and never Orbital's when the site
    // runs under another name.
    $logo = \App\Support\Branding::emailLogoUrl();
@endphp
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
@if ($logo)
<img src="{{ $logo }}" class="logo" alt="{{ config('app.name') }}" style="height: auto; max-height: 48px; width: auto; max-width: 240px;">
@else
{!! $slot !!}
@endif
</a>
</td>
</tr>
