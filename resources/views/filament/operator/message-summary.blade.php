@php
    /** @var \App\Models\Message $message */
    $tz = auth()->user()?->displayTimezone() ?? config('app.timezone');
@endphp
<div class="orbital-form-stack">
    <dl class="orbital-card-metrics">
        <dt>Taken</dt>
        <dd>{{ $message->created_at?->timezone($tz)->format('M j, Y g:i a') }}</dd>
        <dt>Caller</dt>
        <dd>{{ $message->caller_name ?: 'Unknown' }}@if ($message->caller_phone) · {{ $message->caller_phone }}@endif</dd>
        <dt>Taken by</dt>
        <dd>{{ $message->createdByUser?->name ?? $message->agentPersona?->name ?? 'Unknown' }}</dd>
        @if ($message->is_partial)
            <dt>Status</dt>
            <dd>Incomplete — missing {{ $message->missingFieldLabels() }}</dd>
        @endif
    </dl>

    <div class="orbital-code-box" style="white-space: pre-wrap; font-size: 0.875rem; line-height: 1.5;">{{ $message->summary ?: $message->reason }}</div>
</div>
