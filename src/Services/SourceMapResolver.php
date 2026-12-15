<?php

namespace DevSarto\TelescopeLens\Services;

/**
 * Tokenizes PHP source files to build a map of class/function line ranges.
 *
 * Used by EntryFormatterService to resolve the enclosing class@method for a
 * given file:line without relying on backtraces. Results are cached per-instance
 * so each file is tokenized at most once per request.
 */
class SourceMapResolver
{
    /** @var array<string, array|null> Per-instance cache: absFile → map */
    private array $cache = [];

    /**
     * Return the source map for the given absolute file path, or null if the
     * file cannot be read or tokenized.
     *
     * Each entry in the map is: {kind: 'class'|'function', name: ?string, start: int, end: int}
     *
     * @return list<array{kind: string, name: string|null, start: int, end: int}>|null
     */
    public function resolve(string $absFile): ?array
    {
        if (array_key_exists($absFile, $this->cache)) {
            return $this->cache[$absFile];
        }

        return $this->cache[$absFile] = $this->buildSourceMap($absFile);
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

        $count   = count($tokens);
        $curLine = 1;   // single-character tokens carry no line number, so track it ourselves
        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];
            if (is_array($t)) {
                $curLine = $t[2] + substr_count($t[1], "\n");
            }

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
                $name      = null;
                $sawParen  = false;
                for ($j = $i + 1; $j < $count; $j++) {
                    $tt = $tokens[$j];
                    if ($tt === '(') {
                        // Past the parameter list everything that looks like a name is a
                        // type hint. A closure has no name, and must not borrow one.
                        $sawParen = true;
                    }
                    if (is_array($tt) && $tt[0] === T_STRING && $name === null && ! $sawParen) {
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

            // Track unrelated braces so $depth stays accurate. "{$var}" and "${var}" open with
            // a token of their own but close with a plain "}".
            if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif ($t === '}') {
                // Close any declaration whose depth matches
                if (!empty($stack) && end($stack)['depth'] === $depth) {
                    $closed = array_pop($stack);
                    $map[] = [
                        'kind'  => $closed['kind'],
                        'name'  => $closed['name'],
                        'start' => $closed['start'],
                        'end'   => $curLine,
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
}
