<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $payload['headline'] }}</title>
</head>
<body style="margin:0;padding:24px;background:#f3f4f6;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#111827;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:640px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:8px;">
    <tr>
        <td style="padding:20px 24px;border-bottom:1px solid #e5e7eb;">
            <div style="font-size:12px;color:#6b7280;text-transform:uppercase;letter-spacing:.04em;">{{ $payload['app'] }} · {{ $payload['environment'] }}</div>
            <div style="font-size:18px;font-weight:600;margin-top:4px;color:{{ $payload['reason'] === 'test' ? '#111827' : '#b91c1c' }};">{{ $payload['headline'] }}</div>
        </td>
    </tr>
    <tr>
        <td style="padding:20px 24px;">
            <div style="font-size:15px;font-weight:600;word-break:break-all;">{{ $issue['exception_class'] }}</div>
            <div style="font-size:14px;color:#374151;margin-top:6px;white-space:pre-wrap;word-break:break-word;">{{ $issue['message'] !== '' ? $issue['message'] : '(no message)' }}</div>

            <table role="presentation" cellpadding="0" cellspacing="0" style="margin-top:18px;font-size:13px;width:100%;">
                @if (! empty($issue['culprit']))
                    <tr><td style="padding:4px 12px 4px 0;color:#6b7280;white-space:nowrap;">While</td><td style="padding:4px 0;word-break:break-all;">{{ $issue['culprit'] }}</td></tr>
                @endif
                @if (! empty($issue['file']))
                    <tr><td style="padding:4px 12px 4px 0;color:#6b7280;white-space:nowrap;">Where</td><td style="padding:4px 0;font-family:ui-monospace,Menlo,Consolas,monospace;word-break:break-all;">{{ $issue['file'] }}{{ $issue['line'] ? ':' . $issue['line'] : '' }}</td></tr>
                @endif
                <tr><td style="padding:4px 12px 4px 0;color:#6b7280;white-space:nowrap;">Occurrences</td><td style="padding:4px 0;">{{ number_format($issue['occurrences']) }}@if ($issue['occurrences_this_hour'] !== null) ({{ number_format($issue['occurrences_this_hour']) }} this hour)@endif</td></tr>
                <tr><td style="padding:4px 12px 4px 0;color:#6b7280;white-space:nowrap;">Users affected</td><td style="padding:4px 0;">{{ number_format($issue['users_affected']) }}</td></tr>
                <tr><td style="padding:4px 12px 4px 0;color:#6b7280;white-space:nowrap;">First seen</td><td style="padding:4px 0;">{{ $issue['first_seen_at'] }}</td></tr>
                <tr><td style="padding:4px 12px 4px 0;color:#6b7280;white-space:nowrap;">Last seen</td><td style="padding:4px 0;">{{ $issue['last_seen_at'] }}</td></tr>
                @if (! empty($issue['last_release']))
                    <tr><td style="padding:4px 12px 4px 0;color:#6b7280;white-space:nowrap;">Release</td><td style="padding:4px 0;font-family:ui-monospace,Menlo,Consolas,monospace;">{{ $issue['last_release'] }}</td></tr>
                @endif
            </table>

            <div style="margin-top:22px;">
                <a href="{{ $payload['url'] }}" style="display:inline-block;background:#4f46e5;color:#ffffff;text-decoration:none;font-size:14px;font-weight:600;padding:10px 16px;border-radius:6px;">Open issue</a>
            </div>
        </td>
    </tr>
    <tr>
        <td style="padding:14px 24px;border-top:1px solid #e5e7eb;font-size:12px;color:#6b7280;">
            Sent by Telescope Lens. Change who receives these in <span style="font-family:ui-monospace,Menlo,Consolas,monospace;">config/telescope-lens.php</span> → alerts.
        </td>
    </tr>
</table>
</body>
</html>
