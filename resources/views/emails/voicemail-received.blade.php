@php
    $status = $transcriptionStatus ?? 'skipped';
    $statusLine = match ($status) {
        'ok' => 'Transcribed via '.ucfirst(str_replace('_', ' ', (string) $transcriptionProvider)).'.',
        'failed' => 'Transcription failed — the audio recording is attached.',
        'skipped' => 'Transcription is disabled for this account. Turn it on from your admin settings to get text transcripts.',
        default => 'Transcription is pending.',
    };
    $from = $voicemail->caller_id_name ?: 'Unknown';
    if ($voicemail->caller_id_num) {
        $from .= ' ('.$voicemail->caller_id_num.')';
    }
    // A pipe in caller ID would split the table cell.
    $from = str_replace('|', '/', $from);
@endphp
<x-mail::message>
# New voicemail for {{ $team->name }}

<x-mail::table>
| | |
|:--|:--|
| **From** | {{ $from }} |
| **Received** | {{ $voicemail->created_at->format('l, F j Y \a\t g:i A T') }} |
| **Duration** | {{ $duration }} |
| **Mailbox** | {{ $voicemail->mailbox }} |
</x-mail::table>

@if($transcript)
## Transcript

<x-mail::panel>
{!! nl2br(e($transcript)) !!}
</x-mail::panel>
@else
<x-mail::panel>
No transcript available for this message.
</x-mail::panel>
@endif

{{ $statusLine }} The audio is attached as `voicemail.wav`.

<x-slot:subcopy>
This message was received by {{ config('app.name') }} on behalf of {{ $team->name }}.
</x-slot:subcopy>
</x-mail::message>
