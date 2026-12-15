<?php

namespace DevSarto\TelescopeLens\Services\Issues;

use DevSarto\TelescopeLens\Services\SourceMapResolver;
use DevSarto\TelescopeLens\TelescopeLens;

/**
 * Turns a Telescope exception entry into a stable grouping key.
 *
 * Telescope's own family hash is md5(absolute file + line), which splits one
 * bug into a new group on every deploy to a new release directory and on every
 * edit that shifts a line. This fingerprint is built from things that survive
 * a deploy: the exception class plus the enclosing Class@method of the top
 * application frames, with paths made relative to the application root.
 */
class IssueFingerprinter
{
    /** How many application frames contribute to the fingerprint. */
    private const APP_FRAMES = 3;

    private const APP_ROOT_DIRS = [
        'app', 'src', 'routes', 'database', 'resources', 'bootstrap', 'config', 'tests', 'packages', 'modules',
        'storage', 'public',
    ];

    public function __construct(private readonly SourceMapResolver $sourceMap) {}

    /**
     * @param  array       $content  Decoded Telescope exception entry content (class, message, file, line, trace).
     * @param  array|null  $trace    `Throwable::getTrace()` of the live exception when there is one. Telescope keeps
     *                               only file and line per frame; this supplies the class and function names.
     * @return array{hash: string, frames: list<array{file: string, line: int|null, in_app: bool, symbol: string|null}>}
     */
    public function fingerprint(array $content, ?array $trace = null): array
    {
        $class  = (string) ($content['class'] ?? 'Exception');
        $frames = $this->normaliseFrames($content, $trace);

        $parts = [];

        // An error inside a Blade view is thrown from a compiled file whose name is a hash of
        // the view's absolute path — different in every release directory. The view itself is
        // named in the message, and that is the stable thing to group on.
        if (preg_match('/\(View: ([^)]+)\)/', (string) ($content['message'] ?? ''), $m) === 1) {
            $parts[] = 'view:' . $this->relativePath(trim($m[1]));
        }

        foreach ($frames as $frame) {
            if (! $frame['in_app'] || $this->isCompiledView($frame['file'])) {
                continue;
            }
            // Class@method when the source could be read. Readable code outside any class or
            // function (route closures, config files) has only its position to tell it apart
            // from the next closure in the same file. When the source cannot be read at all
            // (history from another machine), the file alone is the stable part.
            $parts[] = $frame['_key'];
            if (count($parts) >= self::APP_FRAMES) {
                break;
            }
        }

        // No application frame at all (thrown and caught inside vendor code):
        // fall back to the throw site's relative file, without the line number.
        if ($parts === [] && isset($frames[0])) {
            $parts[] = $frames[0]['file'];
        }

        // `_key` is only for building the hash; it is not part of a stored frame.
        $frames = array_map(function (array $frame) {
            unset($frame['_key']);

            return $frame;
        }, $frames);

        $default = sha1($class . "\n" . implode("\n", $parts));
        $hash    = $default;

        if ($resolver = TelescopeLens::fingerprintResolver()) {
            $custom = $resolver($content, $default);
            if (is_string($custom) && $custom !== '') {
                $hash = sha1($custom);
            }
        }

        return ['hash' => $hash, 'frames' => $frames];
    }

    public function isCompiledView(string $relativeFile): bool
    {
        return str_contains($relativeFile, 'storage/framework/views/');
    }

    /** Makes an absolute path relative to the application root where possible. */
    public function relativePath(string $file): string
    {
        $file = str_replace('\\', '/', $file);

        foreach ($this->basePaths() as $base) {
            if ($base !== '' && str_starts_with($file, $base . '/')) {
                return substr($file, strlen($base) + 1);
            }
        }

        // Another release directory or another machine: keep the part that is
        // the same everywhere.
        if (($pos = strrpos($file, '/vendor/')) !== false) {
            return substr($file, $pos + 1);
        }

        if (str_starts_with($file, '/') || preg_match('#^[A-Za-z]:/#', $file) === 1) {
            foreach (self::APP_ROOT_DIRS as $dir) {
                if (($pos = strpos($file, '/' . $dir . '/')) !== false) {
                    return substr($file, $pos + 1);
                }
            }
        }

        return ltrim($file, '/');
    }

    /**
     * Throw site first, then the stack. Each frame carries a relative path, an
     * in-app flag and, for application frames whose source is readable, the
     * enclosing Class@method.
     *
     * @return list<array{file: string, line: int|null, in_app: bool, symbol: string|null}>
     */
    private function normaliseFrames(array $content, ?array $trace = null): array
    {
        // In a PHP trace, entry N names the function that was *called* from file:line N. So the
        // code at the throw site runs inside trace[0]'s function, and the code at trace[N]'s
        // file:line runs inside trace[N + 1]'s function.
        $raw = [];
        if (! empty($content['file'])) {
            $raw[] = ['file' => $content['file'], 'line' => $content['line'] ?? null, 'within' => $trace[0] ?? null];
        }
        foreach (array_values((array) ($content['trace'] ?? [])) as $index => $frame) {
            if (is_array($frame) && ! empty($frame['file'])) {
                $raw[] = ['file' => $frame['file'], 'line' => $frame['line'] ?? null, 'within' => $trace[$index + 1] ?? null];
            }
        }

        $frames = [];
        foreach ($raw as $i => $frame) {
            // The throw site is usually repeated as the first stack frame's caller; drop exact repeats.
            if ($i > 0 && $frame['file'] === $raw[$i - 1]['file'] && $frame['line'] === $raw[$i - 1]['line']) {
                continue;
            }

            $absolute = (string) $frame['file'];
            $relative = $this->relativePath($absolute);
            $line     = is_numeric($frame['line']) ? (int) $frame['line'] : null;
            $inApp    = ! str_starts_with($relative, 'vendor/') && ! str_contains($relative, '/vendor/');

            // Grouping is built from the source alone, never from the live trace: history
            // replayed from Telescope has no trace, and the same exception must land on the
            // same issue whichever way it arrives. The trace only names frames for display —
            // vendor frames, and application frames the parser could not place.
            $parsed   = $inApp && $line !== null ? $this->enclosingSymbol($absolute, $relative, $line) : null;
            $readable = $inApp && $line !== null && (is_file($absolute) || is_file(base_path($relative)));

            $frames[] = [
                'file'   => $relative,
                'line'   => $line,
                'in_app' => $inApp,
                'symbol' => $parsed ?? $this->traceSymbol($frame['within']),
                '_key'   => $parsed ?? ($readable ? $relative . ':' . $line : $relative),
            ];
        }

        return $frames;
    }

    /** Class@function from a live trace entry, for display. */
    private function traceSymbol(mixed $entry): ?string
    {
        $function = is_array($entry) ? (string) ($entry['function'] ?? '') : '';

        // File-level code is "inside" the include that loaded it, which says nothing about it.
        if ($function === '' || in_array($function, ['include', 'include_once', 'require', 'require_once', 'eval'], true)) {
            return null;
        }

        $class = isset($entry['class']) && is_string($entry['class']) ? $entry['class'] : null;
        // Anonymous classes carry a path and a null byte in their name.
        if ($class !== null && str_contains($class, '@anonymous')) {
            $class = 'class@anonymous';
        }

        // PHP 8.4 writes the file and line into a closure's name.
        if (str_contains($function, '{closure')) {
            $function = '{closure}';
        }

        return $class !== null ? $class . '@' . $function : $function . '()';
    }

    private function enclosingSymbol(string $absolute, string $relative, int $line): ?string
    {
        $path = is_file($absolute) ? $absolute : base_path($relative);
        if (! is_file($path)) {
            return null;
        }

        $map = $this->sourceMap->resolve($path);
        if ($map === null) {
            return null;
        }

        $class = null;
        $function = null;
        foreach ($map as $node) {
            if ($node['start'] > $line || $node['end'] < $line || empty($node['name'])) {
                continue;
            }
            if ($node['kind'] === 'class' && ($class === null || $node['start'] > $class['start'])) {
                $class = $node;
            }
            if ($node['kind'] === 'function' && ($function === null || $node['start'] > $function['start'])) {
                $function = $node;
            }
        }

        if ($class === null && $function === null) {
            return null;
        }

        return ($class['name'] ?? $relative) . '@' . ($function['name'] ?? '{main}');
    }

    /** @return list<string> */
    private function basePaths(): array
    {
        $base = rtrim(str_replace('\\', '/', base_path()), '/');
        $real = realpath(base_path());
        $real = $real === false ? $base : rtrim(str_replace('\\', '/', $real), '/');

        return array_values(array_unique([$base, $real]));
    }
}
