<?php

namespace DevSarto\TelescopeLens\Traits;

use DevSarto\TelescopeLens\Support\JobContent;
use DevSarto\TelescopeLens\Support\EventContent;
use DevSarto\TelescopeLens\Support\MailContent;

/**
 * GeneratesSearchText — per-type search text composers.
 *
 * Each method returns a dense, structured string that is designed to maximise
 * cosine-similarity recall when embedded with a sentence-transformer model
 * (bge-small-en-v1.5 or all-MiniLM-L6-v2). The general approach:
 *
 *  - Lead with the most semantically distinctive tokens (method+URI, class name, job name)
 *  - Include identity anchors (user_id, email) so user-scoped queries land correctly
 *  - Append status / outcome so "failed", "500", "slow" queries work
 *  - Include file:line for exception / query entries so stack-trace queries work
 *  - Never pad with stop words; every token should carry signal
 *
 * HIDDEN_ENTRY_TYPES (query, log, cache, gate, model, redis, view, dump) are secondary
 * entries that only appear inside a batch's search text — they never stand alone.
 */
trait GeneratesSearchText
{
    protected function generateSearchText(object $entry): string
    {
        $decoded = is_string($entry->content)
            ? json_decode($entry->content, true)
            : $entry->content;
        $content = is_array($decoded) ? $decoded : [];

        $type = $entry->type ?? 'unknown';

        $text = match ($type) {
            'request'        => $this->searchTextForRequest($content),
            'query'          => $this->searchTextForQuery($content),
            'exception'      => $this->searchTextForException($content),
            'job'            => $this->searchTextForJob($content),
            'log'            => $this->searchTextForLog($content),
            'cache'          => $this->searchTextForCache($content),
            'command'        => $this->searchTextForCommand($content),
            'gate'           => $this->searchTextForGate($content),
            'model'          => $this->searchTextForModel($content),
            'notification'   => $this->searchTextForNotification($content),
            'event'          => $this->searchTextForEvent($content),
            'mail'           => $this->searchTextForMail($content),
            'schedule'       => $this->searchTextForSchedule($content),
            'redis'          => $this->searchTextForRedis($content),
            'client_request' => $this->searchTextForClientRequest($content),
            default          => $this->searchTextFallback($type, $content),
        };

        return trim($text);
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    /**
     * Safely extract a substring from a content field.
     * Returns '' when the value is absent or not a string (e.g. Telescope
     * records an array instead of a scalar for some entry types).
     */
    private function safeSubstr(mixed $value, int $length): string
    {
        return is_string($value) ? substr($value, 0, $length) : '';
    }

    /**
     * Expand a PascalCase/CamelCase identifier into space-separated words alongside
     * the original, so sentence-transformer models can match natural-language queries.
     *
     * SyncInvoiceWithOdooJob → "Sync Invoice With Odoo Job SyncInvoiceWithOdooJob"
     */
    private function expandCamelCase(string $name): string
    {
        $spaced = preg_replace('/(?<=[a-z\d])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', ' ', $name);
        // Only prepend the spaced version when it actually differs from the original
        return ($spaced !== null && $spaced !== $name)
            ? trim($spaced) . ' ' . $name
            : $name;
    }

    /**
     * Return "user_id=N email=foo@bar.com name=Foo" identity anchor from a content.user block.
     */
    private function userAnchor(array $content): string
    {
        $user = $content['user'] ?? null;
        if (empty($user)) {
            return '';
        }
        $parts = [];
        if (isset($user['id']))    $parts[] = 'user_id=' . $user['id'];
        if (isset($user['email'])) $parts[] = 'email=' . $user['email'];
        if (isset($user['name']))  $parts[] = 'name=' . $user['name'];
        return implode(' ', $parts);
    }

    // ── Per-type composers ─────────────────────────────────────────────────

    private function searchTextForRequest(array $content): string
    {
        $method   = $content['method'] ?? 'GET';
        $uri      = $content['uri'] ?? '/';
        $status   = $content['response_status'] ?? '';
        $duration = isset($content['duration']) ? $content['duration'] . 'ms' : '';
        $ip       = $content['ip_address'] ?? '';
        $action   = $content['controller_action'] ?? '';
        $route    = $content['route_name'] ?? $content['route'] ?? '';
        $slow     = isset($content['duration']) && $content['duration'] > 1000 ? 'slow' : '';

        $parts = array_filter([
            $method,
            $uri,
            $status ? 'status=' . $status : '',
            $route ? 'route=' . $route : '',
            $action,
            $duration,
            $slow,
            $ip,
        ]);
        $text = implode(' ', $parts);

        $userAnchor = $this->userAnchor($content);
        if ($userAnchor) {
            $text .= ' ' . $userAnchor;
        }

        return $text;
    }

    private function searchTextForQuery(array $content): string
    {
        $sql        = $this->safeSubstr($content['sql'] ?? null, 300);
        $connection = $content['connection'] ?? '';
        $time       = isset($content['time']) ? $content['time'] . 'ms' : '';
        $slow       = !empty($content['slow']) ? 'slow query' : '';
        $file       = $content['file'] ?? '';
        $line       = isset($content['line']) ? 'line:' . $content['line'] : '';

        return implode(' ', array_filter([$sql, $connection, $time, $slow, $file, $line]));
    }

    private function searchTextForException(array $content): string
    {
        $class   = $content['class'] ?? 'Exception';
        $expanded = $this->expandCamelCase(class_basename($class));
        $message = $this->safeSubstr($content['message'] ?? null, 300);
        $file    = $content['file'] ?? '';
        $line    = isset($content['line']) ? 'line:' . $content['line'] : '';

        $parts = array_filter([$expanded, $message, $file, $line]);
        $text  = implode(' ', $parts);

        $userAnchor = $this->userAnchor($content);
        if ($userAnchor) {
            $text .= ' ' . $userAnchor;
        }

        return $text;
    }

    private function searchTextForJob(array $content): string
    {
        $name       = JobContent::name($content) ?? 'UnknownJob';
        $shortName  = $this->expandCamelCase(class_basename($name));
        $status     = $content['status'] ?? '';
        $queue      = $content['queue'] ?? '';
        $connection = $content['connection'] ?? '';
        $failure    = JobContent::failureMessage($content);
        $exception  = $failure !== null ? 'exception=' . $this->safeSubstr($failure, 150) : '';
        $tries      = isset($content['tries']) ? 'tries=' . $content['tries'] : '';

        return implode(' ', array_filter([$shortName, $name, $status, $queue, $connection, $tries, $exception]));
    }

    private function searchTextForLog(array $content): string
    {
        $level   = isset($content['level']) ? 'level=' . $content['level'] : '';
        $message = $this->safeSubstr($content['message'] ?? null, 300);
        $context = '';
        if (isset($content['context']) && is_array($content['context'])) {
            $encoded = json_encode($content['context']);
            $context = strlen($encoded) < 400 ? $encoded : substr($encoded, 0, 400);
        }

        return implode(' ', array_filter([$level, $message, $context]));
    }

    private function searchTextForCache(array $content): string
    {
        $type   = $content['type'] ?? '';
        $key    = $this->safeSubstr($content['key'] ?? null, 200);
        $hit    = isset($content['type']) && in_array($content['type'], ['hit', 'miss']) ? $content['type'] : '';

        return implode(' ', array_filter([$type, $hit, $key]));
    }

    private function searchTextForCommand(array $content): string
    {
        $command  = $content['command'] ?? '';
        $exitCode = isset($content['exit_code']) ? 'exit=' . $content['exit_code'] : '';
        $failed   = isset($content['exit_code']) && $content['exit_code'] !== 0 ? 'failed' : '';

        return implode(' ', array_filter([$command, $exitCode, $failed]));
    }

    private function searchTextForGate(array $content): string
    {
        $ability = $content['ability'] ?? '';
        $result  = $content['result'] ?? '';
        $userId  = isset($content['user']['id']) ? 'user_id=' . $content['user']['id'] : '';
        $model   = $content['model'] ?? '';
        $denied  = $result === 'denied' ? 'access denied' : '';

        return implode(' ', array_filter([$ability, $result, $denied, $userId, $model]));
    }

    private function searchTextForModel(array $content): string
    {
        $model      = $content['model'] ?? '';
        $action     = $content['action'] ?? '';
        $shortModel = $this->expandCamelCase(class_basename($model));
        $key        = isset($content['key']) ? 'id=' . $content['key'] : '';

        return implode(' ', array_filter([$shortModel, $action, $key, $model]));
    }

    private function searchTextForNotification(array $content): string
    {
        $notification      = $content['notification'] ?? '';
        $shortNotification = $this->expandCamelCase(class_basename($notification));
        $channel           = $content['channel'] ?? '';
        $notifiable        = $content['notifiable'] ?? '';
        $subject           = $this->safeSubstr($content['subject'] ?? null, 200);
        $queued            = !empty($content['queued']) ? 'queued' : '';

        return implode(' ', array_filter([$shortNotification, $channel, $queued, $notifiable, $subject, $notification]));
    }

    private function searchTextForEvent(array $content): string
    {
        $name      = $content['name'] ?? '';
        $shortName = $this->expandCamelCase(class_basename($name));
        $listeners = implode(' ', array_map(
            fn (string $l) => $this->expandCamelCase(class_basename(strtok($l, '@'))),
            EventContent::listeners($content)
        ));

        return implode(' ', array_filter([$shortName, $name, $listeners]));
    }

    private function searchTextForMail(array $content): string
    {
        $mailable      = $content['mailable'] ?? '';
        $shortMailable = class_basename($mailable);
        $subject       = $this->safeSubstr($content['subject'] ?? null, 200);
        $queued        = !empty($content['queued']) ? 'queued' : '';

        $to = implode(' ', MailContent::addresses($content));

        return implode(' ', array_filter([$shortMailable, $subject, $queued, $to, $mailable]));
    }

    private function searchTextForSchedule(array $content): string
    {
        $command    = $content['command'] ?? '';
        $expression = $content['expression'] ?? '';
        $description = $content['description'] ?? '';
        $status     = $content['status'] ?? '';

        return implode(' ', array_filter([$command, $expression, $description, $status]));
    }

    private function searchTextForRedis(array $content): string
    {
        $command = $this->safeSubstr($content['command'] ?? null, 200);
        $type    = $content['type'] ?? '';
        $time    = isset($content['time']) ? $content['time'] . 'ms' : '';

        return implode(' ', array_filter([$type, $command, $time]));
    }

    private function searchTextForClientRequest(array $content): string
    {
        $method   = $content['method'] ?? '';
        $uri      = $content['uri'] ?? '';
        $status   = $content['response_status'] ?? $content['status'] ?? '';
        $duration = isset($content['duration']) ? $content['duration'] . 'ms' : '';
        $slow     = isset($content['duration']) && $content['duration'] > 2000 ? 'slow' : '';

        return implode(' ', array_filter([$method, $uri, $status ? 'status=' . $status : '', $duration, $slow]));
    }

    private function searchTextFallback(string $type, array $content): string
    {
        $parts = [$type];

        foreach ($content as $key => $value) {
            if (is_string($value) && strlen($value) < 200) {
                $parts[] = $key . '=' . $value;
            } elseif (is_numeric($value)) {
                $parts[] = $key . '=' . $value;
            }
        }

        return implode(' ', $parts);
    }
}
