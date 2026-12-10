@php
    $inviterLine = $inviter?->name
        ? "{$inviter->name} has invited you"
        : "You've been invited";
    $brand = config('app.name');
@endphp
<x-mail::message>
# You've been invited to {{ $client->name }}

{{ $inviterLine }} to join **{{ $client->name }}** on {{ $brand }}.

Click the button below to accept. If you don't have an account yet, we'll create one for you in the same step — there's no separate signup.

<x-mail::button :url="$acceptUrl">
Accept invitation
</x-mail::button>

This invitation expires {{ $invitation->expires_at?->toFormattedDateString() ?? 'soon' }}. If you weren't expecting this email, you can safely ignore it.

<x-slot:subcopy>
If the button doesn't work, copy this link into your browser: <span class="break-all">[{{ $acceptUrl }}]({{ $acceptUrl }})</span>
</x-slot:subcopy>
</x-mail::message>
