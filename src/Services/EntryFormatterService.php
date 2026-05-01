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
     * Per-request cache of file → [{name, kind, start, end}] method/class maps.
     * Built lazily by lookupEnclosing() via PHP's tokenizer so query origins
     * (which only carry file:line, no backtrace) can still resolve the
     * containing Class@method without reading the file repeatedly.
     */
    private array $methodMapCache = [];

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
            'search_text'             => $entry->search_text ?? null,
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
     * Extract the origin of an operation from an entry — the **exact line in user
     * code that triggered it** plus the **containing method** that was running.
     *
     * In PHP `debug_backtrace`:
     *   frame[i]['file'/'line']  = where frame[i]['function'] was *called from*
     *   frame[i]['class'/'fn']   = the function that ran at this stack level
     *
     * So the call-site of the operation is `frame[i].file:line` for the innermost
     * app-code frame `i`, and the **containing method** is `frame[j].class@function`
     * for the first frame `j ≥ i` whose class is user-defined (not Illuminate/
     * Symfony/Laravel). This combination gives debugger-grade output like:
     *
     *     App\Http\Controllers\OrderController@store · app/Services/User.php:30
     *
     * Resolution order for file/line:
     *   1. content.file/line                (exceptions — throw site)
     *   2. content.source.file/line         (queries — Telescope's pre-computed source)
     *   3. innermost app-code backtrace frame
     */
    public function extractOrigin(object $entry, array $content): ?array
    {
        $trace      = $content['backtrace'] ?? $content['trace'] ?? [];
        $appPath    = base_path();
        $vendorPath = base_path('vendor');

        $isAppCode = function (?string $file) use ($appPath, $vendorPath): bool {
            return $file
                && strpos($file, $appPath) === 0
                && strpos($file, $vendorPath) !== 0
                && strpos($file, $vendorPath . DIRECTORY_SEPARATOR) === false;
        };
        $isFrameworkClass = fn (?string $cls): bool => $cls !== null
            && preg_match('#^(Illuminate|Symfony|Laravel|Composer|PHPUnit|Mockery)\\\\#', $cls) === 1;

        // 1) Pin call-site file/line ────────────────────────────────────────
        $file = null;
        $line = null;

        if (isset($content['file'], $content['line'])) {
            $file = (string) $content['file'];
            $line = (int) $content['line'];
        } elseif ($entry->type === 'query' && isset($content['source']['file'])) {
            $file = (string) $content['source']['file'];
            $line = (int) ($content['source']['line'] ?? 0);
        } elseif (is_array($trace)) {
            foreach ($trace as $frame) {
                if (!is_array($frame) || empty($frame['file'])) {
                    continue;
                }
                if ($isAppCode($frame['file'])) {
                    $file = (string) $frame['file'];
                    $line = isset($frame['line']) ? (int) $frame['line'] : null;
                    break;
                }
            }
        }

        if ($file === null) {
            return null;
        }

        // 2) Find the containing method — first user-defined class on the stack ─
        $class    = null;
        $function = null;

        if (is_array($trace)) {
            foreach ($trace as $frame) {
                if (!is_array($frame)) {
                    continue;
                }
                $cls = $frame['class'] ?? null;
                if (!$cls || $isFrameworkClass($cls)) {
                    continue;
                }
                $class    = $cls;
                $function = $frame['function'] ?? null;
                break;
            }
        }

        // 3) Backtrace was empty (queries, logs, dumps) — parse the source file
        //    and look up which class/method spans the call-site line. This is
        //    what gives query rows a real "Class@method" label even though
        //    Telescope only stores file/line for them.
        if (($class === null || $function === null) && $line !== null) {
            $absFile = is_file($file)
                ? $file
                : rtrim($appPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . ltrim($file, DIRECTORY_SEPARATOR);

            $found = $this->lookupEnclosing($absFile, $line);
            if ($found !== null) {
                $class    = $class    ?? $found['class'];
                $function = $function ?? $found['function'];
            }
        }

        // Last-resort fallback: exception's own class/function fields
        if ($class === null && isset($content['class'])) {
            $class    = (string) $content['class'];
            $function = $content['function'] ?? null;
        }

        // Normalise the file path so the SPA can render a clean basename
        $displayFile = strpos($file, $appPath) === 0
            ? ltrim(substr($file, strlen($appPath)), DIRECTORY_SEPARATOR)
            : $file;

        return [
            'file'     => $displayFile,
            'line'     => $line,
            'class'    => $class,
            'function' => $function,
        ];
    }

    /**
     * Resolve the enclosing class/function for a given file:line by tokenizing
     * the source. Returns ['class' => ?string, 'function' => ?string] or null
     * when the file cannot be read.
     *
     * Uses PHP's built-in tokenizer (not regex) so anonymous classes, traits,
     * and nested closures don't poison the lookup. Cached per-request.
     */
    private function lookupEnclosing(string $absFile, int $line): ?array
    {
        if (!isset($this->methodMapCache[$absFile])) {
            $this->methodMapCache[$absFile] = $this->buildSourceMap($absFile);
        }
        $map = $this->methodMapCache[$absFile];
        if ($map === null) {
            return null;
        }

        // Pick the inner-most class/function whose [start, end] line range covers $line.
        $bestClass = null;
        $bestFn    = null;
        foreach ($map as $entry) {
            if ($entry['start'] > $line || $entry['end'] < $line) {
                continue;
            }
            if ($entry['kind'] === 'class') {
                if ($bestClass === null || $entry['start'] > $bestClass['start']) {
                    $bestClass = $entry;
                }
            } elseif ($entry['kind'] === 'function') {
                if ($bestFn === null || $entry['start'] > $bestFn['start']) {
                    $bestFn = $entry;
                }
            }
        }

        if ($bestClass === null && $bestFn === null) {
            return null;
        }

        return [
            'class'    => $bestClass['name'] ?? null,
            'function' => $bestFn['name']    ?? null,
        ];
    }

    /**
     * Tokenize a PHP file into a list of [{kind, name, start, end}] records
     * for every class and function declaration. `end` is inferred from the
     * matching `}` via brace depth counting on the tokens themselves so it's
     * resilient to nested closures and string-literal braces.
     *
     * Returns null if the file can't be read or token_get_all fails.
     */
    private function buildSourceMap(string $absFile): ?array
    {
        if (!is_file($absFile) || !is_readable($absFile)) {
            return null;
        }
        try {
            $src = @file_get_contents($absFile);
            if ($src === false) {
                return null;
            }
            $tokens = @token_get_all($src);
        } catch (\Throwable) {
            return null;
        }

        $map       = [];
        $namespace = '';
        $stack     = [];   // open declarations awaiting their closing brace
        $depth     = 0;

        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];

            // Namespace declaration ─ collect until ; or {
            if (is_array($t) && $t[0] === T_NAMESPACE) {
                $ns = '';
                for ($j = $i + 1; $j < $count; $j++) {
                    $tt = $tokens[$j];
                    if ($tt === ';' || $tt === '{') {
                        $i = $j;
                        break;
                    }
                    if (is_array($tt) && in_array($tt[0], [T_STRING, T_NS_SEPARATOR, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                        $ns .= $tt[1];
                    }
                }
                $namespace = trim($ns);
                continue;
            }

            // Class / interface / trait / enum
            if (is_array($t) && in_array($t[0], [T_CLASS, T_INTERFACE, T_TRAIT, defined('T_ENUM') ? T_ENUM : -1], true)) {
                // Skip ::class
                $prev = $tokens[$i - 1] ?? null;
                if (is_array($prev) && $prev[0] === T_DOUBLE_COLON) {
                    continue;
                }
                // Find name then opening { — anonymous classes have ( before {
                $name = null;
                for ($j = $i + 1; $j < $count; $j++) {
                    $tt = $tokens[$j];
                    if (is_array($tt) && $tt[0] === T_STRING && $name === null) {
                        $name = $tt[1];
                    }
                    if ($tt === '{') {
                        $stack[] = [
                            'kind'  => 'class',
                            'name'  => $name ? trim($namespace . '\\' . $name, '\\') : null,
                            'start' => $t[2],
                            'depth' => $depth + 1,
                        ];
                        $depth++;
                        $i = $j;
                        continue 2;
                    }
                    if ($tt === ';') {
                        // forward decl / use; abandon
                        $i = $j;
                        continue 2;
                    }
                }
            }

            // Function / method
            if (is_array($t) && $t[0] === T_FUNCTION) {
                $name = null;
                for ($j = $i + 1; $j < $count; $j++) {
                    $tt = $tokens[$j];
                    if (is_array($tt) && $tt[0] === T_STRING && $name === null) {
                        $name = $tt[1];
                    }
                    if ($tt === '{') {
                        if ($name !== null) {
                            $stack[] = [
                                'kind'  => 'function',
                                'name'  => $name,
                                'start' => $t[2],
                                'depth' => $depth + 1,
                            ];
                        }
                        $depth++;
                        $i = $j;
                        continue 2;
                    }
                    if ($tt === ';') {
                        // abstract method declaration — no body
                        $i = $j;
                        continue 2;
                    }
                }
            }

            // Track unrelated braces so $depth stays accurate
            if ($t === '{') {
                $depth++;
            } elseif ($t === '}') {
                // Close any declaration whose depth matches
                if (!empty($stack) && end($stack)['depth'] === $depth) {
                    $closed = array_pop($stack);
                    $map[] = [
                        'kind'  => $closed['kind'],
                        'name'  => $closed['name'],
                        'start' => $closed['start'],
                        'end'   => $t[2] ?? PHP_INT_MAX,
                    ];
                }
                $depth--;
            }
        }

        // Any unclosed declarations get an open-ended range so we still resolve them.
        foreach ($stack as $open) {
            $map[] = [
                'kind'  => $open['kind'],
                'name'  => $open['name'],
                'start' => $open['start'],
                'end'   => PHP_INT_MAX,
            ];
        }

        return $map;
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
