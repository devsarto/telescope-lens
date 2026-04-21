<?php

namespace DevSarto\TelescopeSarto\Traits;

trait GeneratesSearchText
{
    protected function generateSearchText(object $entry): string
    {
        $content = is_string($entry->content)
            ? (json_decode($entry->content, true) ?? [])
            : ($entry->content ?? []);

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

    private function searchTextForRequest(array $content): string
    {
        $method  = $content['method'] ?? 'GET';
        $uri     = $content['uri'] ?? '/';
        $status  = $content['response_status'] ?? '';
        $duration = isset($content['duration']) ? $content['duration'] . 'ms' : '';
        $ip      = $content['ip_address'] ?? '';
        $action  = $content['controller_action'] ?? '';

        $parts = array_filter([$method, $uri, (string) $status, $duration, $ip, $action]);
        $text  = implode(' ', $parts);

        // User info only present on authenticated web requests
        if (isset($content['user']['email'])) {
            $text .= ' [User: ' . $content['user']['email'] . ']';
        } elseif (isset($content['user']['name'])) {
            $text .= ' [User: ' . $content['user']['name'] . ']';
        } elseif (isset($content['user']['id'])) {
            $text .= ' [User: ' . $content['user']['id'] . ']';
        }

        return $text;
    }

    private function searchTextForQuery(array $content): string
    {
        $sql        = $content['sql'] ?? '';
        $connection = $content['connection'] ?? '';
        $time       = isset($content['time']) ? $content['time'] . 'ms' : '';
        $slow       = !empty($content['slow']) ? 'SLOW' : '';
        $file       = $content['file'] ?? '';

        return implode(' ', array_filter([$sql, $connection, $time, $slow, $file]));
    }

    private function searchTextForException(array $content): string
    {
        $class   = $content['class'] ?? 'Exception';
        $message = $content['message'] ?? '';
        $file    = $content['file'] ?? '';
        $line    = isset($content['line']) ? 'line:' . $content['line'] : '';

        return implode(' ', array_filter([$class, $message, $file, $line]));
    }

    private function searchTextForJob(array $content): string
    {
        $name       = $content['displayName'] ?? $content['job'] ?? 'UnknownJob';
        $status     = $content['status'] ?? '';
        $queue      = $content['queue'] ?? '';
        $connection = $content['connection'] ?? '';
        $exception  = isset($content['exception']) ? '[Exception: ' . $content['exception'] . ']' : '';

        // Jobs run in worker process — content.user is never present
        return implode(' ', array_filter([$name, $status, $queue, $connection, $exception]));
    }

    private function searchTextForLog(array $content): string
    {
        $level   = isset($content['level']) ? '[' . $content['level'] . ']' : '';
        $message = $content['message'] ?? '';
        $context = isset($content['context']) && is_array($content['context'])
            ? json_encode($content['context'])
            : '';

        return implode(' ', array_filter([$level, $message, $context]));
    }

    private function searchTextForCache(array $content): string
    {
        $type = $content['type'] ?? '';
        $key  = $content['key'] ?? '';

        return implode(' ', array_filter([$type, $key]));
    }

    private function searchTextForCommand(array $content): string
    {
        $command  = $content['command'] ?? '';
        $exitCode = isset($content['exit_code']) ? 'exit:' . $content['exit_code'] : '';

        // Commands run in CLI — content.user is never present
        return implode(' ', array_filter([$command, $exitCode]));
    }

    private function searchTextForGate(array $content): string
    {
        $ability = $content['ability'] ?? '';
        $result  = $content['result'] ?? '';
        $userId  = isset($content['user']['id']) ? 'user:' . $content['user']['id'] : '';

        return implode(' ', array_filter([$ability, $result, $userId]));
    }

    private function searchTextForModel(array $content): string
    {
        $model  = $content['model'] ?? '';
        $action = $content['action'] ?? '';

        $shortModel = class_basename($model);

        return implode(' ', array_filter([$shortModel, $action, $model]));
    }

    private function searchTextForNotification(array $content): string
    {
        $notification = $content['notification'] ?? '';
        $channel      = $content['channel'] ?? '';
        $notifiable   = $content['notifiable'] ?? '';
        $subject      = $content['subject'] ?? '';

        $shortNotification = class_basename($notification);

        return implode(' ', array_filter([$shortNotification, $channel, $notifiable, $subject]));
    }

    private function searchTextForEvent(array $content): string
    {
        $name      = $content['name'] ?? '';
        $shortName = class_basename($name);
        $listeners = implode(' ', (array) ($content['listeners'] ?? []));

        return implode(' ', array_filter([$shortName, $name, $listeners]));
    }

    private function searchTextForMail(array $content): string
    {
        $mailable = $content['mailable'] ?? '';
        $subject  = $content['subject'] ?? '';

        $to = collect($content['to'] ?? [])
            ->pluck('address')
            ->implode(' ');

        return implode(' ', array_filter([class_basename($mailable), $subject, $to]));
    }

    private function searchTextForSchedule(array $content): string
    {
        $command    = $content['command'] ?? '';
        $expression = $content['expression'] ?? '';

        return implode(' ', array_filter([$command, $expression]));
    }

    private function searchTextForRedis(array $content): string
    {
        $command = $content['command'] ?? '';
        $type    = $content['type'] ?? '';

        return implode(' ', array_filter([$command, $type]));
    }

    private function searchTextForClientRequest(array $content): string
    {
        $method = $content['method'] ?? '';
        $uri    = $content['uri'] ?? '';
        $status = $content['response_status'] ?? '';

        return implode(' ', array_filter([$method, $uri, (string) $status]));
    }

    private function searchTextFallback(string $type, array $content): string
    {
        $parts = [$type];

        foreach ($content as $key => $value) {
            if (is_string($value) && strlen($value) < 200) {
                $parts[] = $key . ':' . $value;
            } elseif (is_numeric($value)) {
                $parts[] = $key . ':' . $value;
            }
        }

        return implode(' ', $parts);
    }
}
