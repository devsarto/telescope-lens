<?php

namespace DevSarto\TelescopeLens\Mcp;

/** Telescope entries as the short text the MCP tools return. */
class EntryText
{
    public static function list(array $entries, string $header): string
    {
        $lines = [$header, str_repeat('─', 60), ''];

        foreach ($entries as $i => $e) {
            $n = $i + 1;
            $type = strtoupper($e['type'] ?? '?');
            $created = $e['created_at'] ?? '';
            $uuid = $e['uuid'] ?? '';

            $summary = static::summary($e);

            $lines[] = "[{$n}] {$type}  {$created}";
            $lines[] = "    UUID: {$uuid}";
            if ($summary) {
                $lines[] = "    {$summary}";
            }
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    public static function summary(array $e): string
    {
        $content = $e['content'] ?? [];
        if (is_string($content)) {
            $content = json_decode($content, true) ?? [];
        }

        return match ($e['type'] ?? '') {
            'exception' => ($content['class'] ?? '') . ': ' . substr($content['message'] ?? '', 0, 120),
            'request' => ($content['method'] ?? '') . ' ' . ($content['uri'] ?? '') . '  ->  ' . ($content['response_status'] ?? ''),
            'query' => substr($content['sql'] ?? '', 0, 120) . '  (' . ($content['time'] ?? '?') . 'ms)',
            'log' => '[' . strtoupper($content['level'] ?? '?') . '] ' . substr($content['message'] ?? '', 0, 120),
            'job' => ($content['status'] ?? '') . '  ' . ($content['displayName'] ?? $content['jobName'] ?? ''),
            'command' => ($content['command'] ?? '') . '  exit:' . ($content['exit_code'] ?? '?'),
            'mail' => 'To: ' . implode(', ', array_column($content['to'] ?? [], 'address')) . '  Subject: ' . ($content['subject'] ?? ''),
            'notification' => ($content['notifiable'] ?? '') . '  ' . ($content['notification'] ?? ''),
            'span' => 'span ' . ($content['name'] ?? '') . '  (' . ($content['duration'] ?? '?') . 'ms'
                . (($content['status'] ?? 'ok') === 'error' ? ', failed: ' . ($content['exception'] ?? 'error') : '')
                . ', ' . count((array) ($content['children'] ?? [])) . ' inside)',
            default => '',
        };
    }
}
