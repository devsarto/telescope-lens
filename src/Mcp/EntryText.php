<?php

namespace DevSarto\TelescopeLens\Mcp;

use DevSarto\TelescopeLens\Support\JobContent;
use DevSarto\TelescopeLens\Support\MailContent;
use DevSarto\TelescopeLens\Support\Text;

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
            'exception' => ($content['class'] ?? '') . ': ' . Text::cut((string) ($content['message'] ?? ''), 120),
            'request' => ($content['method'] ?? '') . ' ' . ($content['uri'] ?? '') . '  ->  ' . ($content['response_status'] ?? ''),
            'query' => Text::cut((string) ($content['sql'] ?? ''), 120) . '  (' . ($content['time'] ?? '?') . 'ms)',
            'log' => '[' . strtoupper($content['level'] ?? '?') . '] ' . Text::cut((string) ($content['message'] ?? ''), 120),
            'job' => ($content['status'] ?? '') . '  ' . (JobContent::name($content) ?? ''),
            'command' => ($content['command'] ?? '') . '  exit:' . ($content['exit_code'] ?? '?'),
            'mail' => 'To: ' . implode(', ', MailContent::addresses($content)) . '  Subject: ' . ($content['subject'] ?? ''),
            'notification' => ($content['notifiable'] ?? '') . '  ' . ($content['notification'] ?? ''),
            'span' => 'span ' . ($content['name'] ?? '') . '  (' . ($content['duration'] ?? '?') . 'ms'
                . (($content['status'] ?? 'ok') === 'error' ? ', failed: ' . ($content['exception'] ?? 'error') : '')
                . ', ' . count((array) ($content['children'] ?? [])) . ' inside)',
            default => '',
        };
    }

    /**
     * Where a job ran and how its attempts went, from its entry's content (JobTracer).
     *
     * @return list<string>
     */
    public static function jobRun(array $content, ?string $dispatchBatchId): array
    {
        $lines = [];
        $ranIn = $content['updated_batch_id'] ?? null;
        if (is_string($ranIn) && $ranIn !== '' && $ranIn !== $dispatchBatchId) {
            $lines[] = "Ran in:  {$ranIn}  (the worker's batch: pass it to get_sequence)";
        }
        if (isset($content['attempt'])) {
            $lines[] = 'Attempt: ' . $content['attempt'];
        }
        if (($wait = JobContent::queueWaitMs($content)) !== null) {
            $lines[] = "Queued:  waited {$wait}ms";
        }

        return [...$lines, ...self::attemptLines(JobContent::attempts($content))];
    }

    /**
     * One line per recorded attempt (JobContent::attempts()).
     *
     * @param  list<array<string, mixed>>  $attempts
     * @return list<string>
     */
    public static function attemptLines(array $attempts): array
    {
        return array_map(fn (array $attempt) => sprintf(
            '  #%d %s after %sms%s%s%s',
            $attempt['attempt'] ?? 0,
            $attempt['outcome'] ?? '?',
            $attempt['duration_ms'] ?? '?',
            isset($attempt['exception']) ? " ({$attempt['exception']})" : '',
            isset($attempt['backoff_s']) ? ", retry in {$attempt['backoff_s']}s" : '',
            isset($attempt['wait_ms']) ? ", had waited {$attempt['wait_ms']}ms" : '',
        ), $attempts);
    }
}
