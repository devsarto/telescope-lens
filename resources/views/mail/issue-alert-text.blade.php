{!! $payload['headline'] !!} — {!! $payload['app'] !!} ({!! $payload['environment'] !!})

{!! $issue['exception_class'] !!}
{!! $issue['message'] !== '' ? $issue['message'] : '(no message)' !!}

@if (! empty($issue['culprit']))
While:          {!! $issue['culprit'] !!}
@endif
@if (! empty($issue['file']))
Where:          {!! $issue['file'] !!}{!! $issue['line'] ? ':' . $issue['line'] : '' !!}
@endif
Occurrences:    {{ number_format($issue['occurrences']) }}@if ($issue['occurrences_this_hour'] !== null) ({{ number_format($issue['occurrences_this_hour']) }} this hour)@endif

Users affected: {{ number_format($issue['users_affected']) }}
First seen:     {!! $issue['first_seen_at'] !!}
Last seen:      {!! $issue['last_seen_at'] !!}
@if (! empty($issue['last_release']))
Release:        {!! $issue['last_release'] !!}
@endif

Open issue: {!! $payload['url'] !!}
