<?php

namespace DevSarto\TelescopeLens\Services\Monitor;

use Carbon\Carbon;

/**
 * An event that arrived over the network is somebody else's data: this keeps
 * the fields the recorder knows, in the shapes and sizes it expects, and drops
 * everything else.
 */
class EventNormalizer
{
    public function normalise(mixed $event, string $app, string $environment): ?array
    {
        if (! is_array($event)) {
            return null;
        }

        $class       = $this->text($event['class'] ?? null, 255);
        $fingerprint = strtolower((string) ($event['fingerprint'] ?? ''));

        if ($class === null || preg_match('/^[a-f0-9]{40}$/', $fingerprint) !== 1) {
            return null;
        }

        $request = is_array($event['request'] ?? null) ? [
            'method'     => $this->text($event['request']['method'] ?? null, 10),
            'uri'        => $this->text($event['request']['uri'] ?? null, 500),
            'status'     => isset($event['request']['status']) ? (int) $event['request']['status'] : null,
            'action'     => $this->text($event['request']['action'] ?? null, 255),
            'user_agent' => $this->text($event['request']['user_agent'] ?? null, 200),
        ] : null;

        return [
            'id'           => $this->text($event['id'] ?? null, 64) ?? sha1(json_encode($event) ?: uniqid('', true)),
            'type'         => $this->text($event['type'] ?? null, 20) ?? 'exception',
            'level'        => $this->text($event['level'] ?? null, 20) ?? 'error',
            'handled'      => isset($event['handled']) ? (bool) $event['handled'] : null,
            'class'        => $class,
            'message'      => $this->text($event['message'] ?? null, 2000) ?? '',
            'fingerprint'  => $fingerprint,
            'frames'       => $this->frames($event['frames'] ?? []),
            'file'         => $this->text($event['file'] ?? null, 500),
            'line'         => isset($event['line']) && (int) $event['line'] > 0 ? (int) $event['line'] : null,
            'line_preview' => $this->preview($event['line_preview'] ?? []),
            'chain'        => $this->chain($event['chain'] ?? []),
            'context'      => $this->bounded($event['context'] ?? null, 6000),
            // Never taken from the payload: the token decides which application this is.
            'app'          => $app,
            'environment'  => $this->text($event['environment'] ?? null, 50) ?? $environment,
            'release'      => $this->text($event['release'] ?? null, 100),
            'occurred_at'  => $this->time($event['occurred_at'] ?? null),
            'culprit'      => $this->text($event['culprit'] ?? null, 255),
            'request'      => $request,
            'hostname'     => $this->text($event['hostname'] ?? null, 150),
            'user_key'     => $this->text($event['user_key'] ?? null, 100),
            'entry_uuid'   => $this->text($event['entry_uuid'] ?? null, 36),
            'batch_id'     => $this->text($event['batch_id'] ?? null, 36),
            'tags'         => $this->tags($event['tags'] ?? []),
            'breadcrumbs'  => $this->breadcrumbs($event['breadcrumbs'] ?? []),
        ];
    }

    private function text(mixed $value, int $max): ?string
    {
        if (! is_scalar($value) || (string) $value === '') {
            return null;
        }

        return mb_substr(mb_scrub((string) $value), 0, $max);
    }

    private function frames(mixed $frames): array
    {
        $out = [];
        foreach (array_slice(is_array($frames) ? $frames : [], 0, 60) as $frame) {
            if (is_array($frame) && ($file = $this->text($frame['file'] ?? null, 500)) !== null) {
                $out[] = [
                    'file'   => $file,
                    'line'   => isset($frame['line']) && (int) $frame['line'] > 0 ? (int) $frame['line'] : null,
                    'in_app' => ! empty($frame['in_app']),
                    'symbol' => $this->text($frame['symbol'] ?? null, 255),
                ];
            }
        }

        return $out;
    }

    private function preview(mixed $preview): array
    {
        $out = [];
        foreach (array_slice(is_array($preview) ? $preview : [], 0, 30, true) as $line => $code) {
            if (is_numeric($line) && is_scalar($code)) {
                $out[(int) $line] = mb_substr(mb_scrub((string) $code), 0, 300);
            }
        }

        return $out;
    }

    private function chain(mixed $chain): array
    {
        $out = [];
        foreach (array_slice(is_array($chain) ? $chain : [], 0, 5) as $link) {
            if (is_array($link) && ($class = $this->text($link['class'] ?? null, 255)) !== null) {
                $out[] = [
                    'class'   => $class,
                    'message' => $this->text($link['message'] ?? null, 500) ?? '',
                    'file'    => $this->text($link['file'] ?? null, 500),
                    'line'    => isset($link['line']) ? (int) $link['line'] : null,
                ];
            }
        }

        return $out;
    }

    private function tags(mixed $tags): array
    {
        $out = [];
        foreach (array_slice(is_array($tags) ? $tags : [], 0, 30, true) as $key => $value) {
            $key = substr(preg_replace('/[^A-Za-z0-9_.-]/', '_', (string) $key) ?? '', 0, 50);
            if ($key !== '' && ($value = $this->text($value, 150)) !== null) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    private function breadcrumbs(mixed $crumbs): array
    {
        $out = [];
        foreach (array_slice(is_array($crumbs) ? $crumbs : [], -50) as $crumb) {
            if (is_array($crumb) && ($message = $this->text($crumb['message'] ?? null, 300)) !== null) {
                $out[] = array_filter([
                    't'       => isset($crumb['t']) ? (int) $crumb['t'] : null,
                    'type'    => $this->text($crumb['type'] ?? null, 20) ?? 'app',
                    'message' => $message,
                    'data'    => $this->bounded($crumb['data'] ?? null, 500),
                ], fn ($v) => $v !== null);
            }
        }

        return $out;
    }

    private function bounded(mixed $value, int $max): mixed
    {
        if ($value === null) {
            return null;
        }

        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return null;
        }

        return strlen($json) > $max ? mb_substr($json, 0, $max) . '…' : json_decode($json, true);
    }

    /** The sender's clock is not ours: a time in the future or long past is replaced by now. */
    private function time(mixed $value): string
    {
        try {
            // Stored as every time here is: in the application's timezone. `…10:00Z` and
            // `…12:00+02:00` are one instant and must be one stored value.
            $time = is_string($value) && $value !== '' ? Carbon::parse($value)->setTimezone(config('app.timezone')) : now();
        } catch (\Throwable) {
            $time = now();
        }

        if ($time->gt(now()->addMinutes(5)) || $time->lt(now()->subDays(7))) {
            $time = now();
        }

        return $time->toDateTimeString();
    }
}
