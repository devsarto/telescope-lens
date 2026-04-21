<?php

namespace DevSarto\TelescopeSarto\Services;

/**
 * Converts raw Telescope entry objects into API-ready arrays.
 *
 * Handles all formatting concerns: field mapping, content decoding, backtrace
 * parsing, origin extraction, and duplicate-query annotation. Stateless — every
 * method is a pure transformation of its inputs.
 */
class EntryFormatterService
{
    /**
     * Format a raw Telescope entry object into an API-ready array.
     *
     * Pass $includeBacktrace = true to append file, line, and stack fields
     * extracted from the entry's content (used by the detail/show view).
     */
    public function formatEntry(object $entry, bool $includeBacktrace = false): array
    {
        $formatted = [
            'uuid'                    => $entry->uuid,
            'sequence'                => $entry->sequence ?? null,
            '_batch_cursor'           => $entry->_batch_cursor ?? null,
            'batch_id'                => $entry->batch_id,
            'family_hash'             => $entry->family_hash ?? null,
            'type'                    => $entry->type,
            'content'                 => json_decode($entry->content, true),
            'created_at'              => $entry->created_at,
            'should_display_on_index' => (bool) ($entry->should_display_on_index ?? 1),
        ];

        if ($includeBacktrace) {
            $formatted = array_merge($formatted, $this->extractExecutionInfo($entry));
        }

        return $formatted;
    }

    /**
     * Format an entry and explicitly include the sequence field for timeline views.
     */
    public function formatEntryWithSequence(object $entry, bool $includeBacktrace = false): array
    {
        return array_merge($this->formatEntry($entry, $includeBacktrace), [
            'sequence' => $entry->sequence ?? null,
        ]);
    }

    /**
     * Format an entry for the batch-tree view, annotating queries with duplicate/N+1 flags.
     *
     * @param array<string, int> $hashCounts  Map of query hash → occurrence count in the batch.
     */
    public function formatEntryForTree(object $entry, array $hashCounts): array
    {
        $content = json_decode($entry->content, true) ?? [];
        $base    = $this->formatEntryWithSequence($entry);

        $base['origin']  = $this->extractOrigin($entry, $content);
        $base['is_slow'] = !empty($content['slow']);

        if ($entry->type === 'query') {
            $hash  = $content['hash'] ?? null;
            $count = $hash ? ($hashCounts[$hash] ?? 1) : 1;
            $base['duplicate_count'] = $count;
            $base['is_n_plus_one']   = $count >= 3;
        }

        return $base;
    }

    /**
     * Extract the entry's own execution duration in milliseconds from its content.
     *
     * Returns null for types that do not record duration (e.g. log, model).
     */
    public function extractOwnDuration(string $type, array $content): ?float
    {
        return match ($type) {
            'query'                    => isset($content['time'])     ? (float) $content['time']     : null,
            'request', 'client_request' => isset($content['duration']) ? (float) $content['duration'] : null,
            default                    => null,
        };
    }

    /**
     * Extract the first app-code file:line from an entry's backtrace or content.
     *
     * Checks content['file'/'line'] first (exceptions), then query 'source',
     * then walks the backtrace for the first non-framework frame.
     * Returns ['file' => '...', 'line' => N] or null when no origin is found.
     */
    public function extractOrigin(object $entry, array $content): ?array
    {
        if (isset($content['file'], $content['line'])) {
            return ['file' => $content['file'], 'line' => (int) $content['line']];
        }

        if ($entry->type === 'query' && isset($content['source']['file'])) {
            return ['file' => $content['source']['file'], 'line' => (int) ($content['source']['line'] ?? 0)];
        }

        $trace = $content['backtrace'] ?? $content['trace'] ?? [];
        if (is_array($trace) && !empty($trace)) {
            foreach ($this->parseBacktrace($trace) as $frame) {
                if (!empty($frame['is_app_code']) && !empty($frame['file'])) {
                    return ['file' => $frame['file'], 'line' => $frame['line'] ?? null];
                }
            }
        }

        return null;
    }

    /**
     * Extract file, line, and parsed stack trace from an entry for the detail view.
     *
     * Handles exceptions (file/line in content), queries (source key), and requests
     * (controller name). Returns an array with 'file', 'line', and 'stack' keys.
     */
    public function extractExecutionInfo(object $entry): array
    {
        $content = json_decode($entry->content, true) ?? [];
        $result  = ['file' => null, 'line' => null, 'stack' => []];

        if (isset($content['file'], $content['line'])) {
            $result['file'] = $content['file'];
            $result['line'] = $content['line'];
        }

        if (isset($content['trace']) && is_array($content['trace'])) {
            $result['stack'] = $this->parseBacktrace($content['trace']);
        } elseif (isset($content['backtrace']) && is_array($content['backtrace'])) {
            $result['stack'] = $this->parseBacktrace($content['backtrace']);
        }

        if ($entry->type === 'request' && isset($content['controller'])) {
            $result['file']       = 'Route Controller';
            $result['controller'] = $content['controller'];
        }

        if ($entry->type === 'query' && isset($content['source']) && is_array($content['source']) && isset($content['source']['file'])) {
            $result['file'] = $content['source']['file'];
            $result['line'] = $content['source']['line'] ?? null;
        }

        return $result;
    }

    /**
     * Parse a raw backtrace array into normalized frames, filtering framework internals.
     *
     * Skips Illuminate and Symfony frames. Annotates each frame with 'is_app_code'
     * (true when the file lives under base_path() but outside vendor/). Returns at
     * most 20 frames to keep payloads manageable.
     */
    public function parseBacktrace(array $backtrace): array
    {
        $stack      = [];
        $appPath    = base_path();
        $vendorPath = base_path('vendor');

        foreach ($backtrace as $frame) {
            if (!is_array($frame)) {
                continue;
            }

            $file = $frame['file'] ?? null;

            if ($file && strpos($file, 'Illuminate') === false && strpos($file, 'Symfony') === false) {
                $isAppCode   = strpos($file, $appPath) === 0 && strpos($file, $vendorPath) === false;
                $displayFile = $isAppCode ? str_replace($appPath . '/', '', $file) : $file;

                $stack[] = [
                    'file'        => $displayFile,
                    'line'        => $frame['line'] ?? null,
                    'function'    => $frame['function'] ?? null,
                    'class'       => $frame['class'] ?? null,
                    'is_app_code' => $isAppCode,
                ];
            }
        }

        return array_slice($stack, 0, 20);
    }
}
