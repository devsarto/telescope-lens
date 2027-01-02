<?php

namespace Lens\Laravel;

use Illuminate\Database\QueryException;
use Lens\Message;
use PDOException;
use Throwable;
use WeakMap;

/** Turns an exception into the `errors` of a message, each exception once. */
final class Errors
{
    private const LINES    = 10;   // before the line, and 9 after it
    private const MAX_FILE = 1_000_000;

    /** @var WeakMap<Throwable, true> it does not keep them alive, so it does not grow in a long process */
    private WeakMap $known;

    public function __construct(private readonly string $base, private readonly bool $withCode = true)
    {
        $this->known = new WeakMap;
    }

    public function knows(Throwable $e): bool
    {
        return isset($this->known[$e]);
    }

    /**
     * The exception and the ones that led to it, without those read before.
     *
     * @return array{errors: list<array>, isCut: bool}
     */
    public function read(Throwable $e): array
    {
        $chain = $this->unknown($e);
        $isCut = count($chain) > Message::MAX_ERRORS;
        if ($isCut) {
            // The first says what failed, the last why.
            $half  = intdiv(Message::MAX_ERRORS, 2);
            $chain = [...array_slice($chain, 0, $half), ...array_slice($chain, -$half)];
        }

        $errors = [];
        foreach ($chain as $i => $e) {
            $errors[] = $this->error($e) + ['cause' => $i > 0];   // of the one before it
        }

        return ['errors' => $errors, 'isCut' => $isCut];
    }

    private function error(Throwable $e): array
    {
        return [
            'class'   => self::className($e::class),
            'message' => $e instanceof QueryException ? Sql::error($e) : Sql::message(self::withoutPlaces($e->getMessage())),
            'frames'  => $this->frames($e),
        ];
    }

    /** @return list<Throwable> */
    private function unknown(?Throwable $e): array
    {
        $chain = [];
        for (; $e !== null && ! $this->knows($e); $e = $e->getPrevious()) {
            $this->known[$e] = true;
            $chain[] = $e;
            // It says the same as the one before it.
            if ($e instanceof QueryException && $e->getPrevious() instanceof PDOException) {
                $e = $e->getPrevious();
                $this->known[$e] = true;
            }
        }

        return $chain;
    }

    /** PHP's trace says for each function where it was called. The format wants each place, and the function it is in. */
    private function frames(Throwable $e): array
    {
        $place  = ['file' => $e->getFile(), 'line' => $e->getLine()];
        $frames = [];
        // One more than is sent, which tells Message that some are missing.
        foreach ([...array_slice($e->getTrace(), 0, Message::MAX_FRAMES), []] as $call) {
            $frames[] = $this->place($place) + ['function' => self::functionName($call)];
            $place    = $call;
        }
        foreach ($frames as $i => $frame) {
            if ($frame['in_app'] ?? false) {
                $frames[$i] += $this->withCode ? $this->code($frame) : [];
                break;
            }
        }

        return $frames;
    }

    /** The lines around it. Not of a view: the line is one of the compiled file. */
    private function code(array $frame): array
    {
        $file = rtrim($this->base, '/\\') . '/' . $frame['file'];
        $line = (int) $frame['line'];
        if ($line < 1 || str_ends_with($file, '.blade.php') || ! is_readable($file) || ! is_file($file) || filesize($file) > self::MAX_FILE) {
            return [];
        }
        $from  = max(1, $line - self::LINES);
        // As PHP counts them. \R would also split inside letters such as the Arabic م, which has the byte 85.
        $lines = array_slice(preg_split('/\r\n|\n|\r/', (string) file_get_contents($file)) ?: [], $from - 1, $line - $from + self::LINES);

        return count($lines) > $line - $from ? ['code' => implode("\n", $lines), 'code_from' => $from] : [];
    }

    /**
     * The place in the application's own code that led to here. What comes before the first code of others is Lens itself,
     * which can lie in the application's folder too.
     *
     * @param list<array> $calls of debug_backtrace
     * @return array{}|array{file: string, line: ?int}
     */
    public function caller(array $calls): array
    {
        $frame = $this->ownFrame($calls);

        return $frame === null ? [] : ['file' => $frame['file'], 'line' => $frame['line']];
    }

    /**
     * A line in the log, as an error.
     *
     * @param list<array> $calls of debug_backtrace
     */
    public function logged(string $level, string $message, array $calls): array
    {
        $frame = $this->ownFrame($calls);

        return [
            'class'   => Message::LOGGED . strtolower($level),
            'message' => Sql::message($message),
            'frames'  => $frame === null ? [] : [$frame + ($this->withCode ? $this->code($frame) : [])],
        ];
    }

    /** @return ?array{file: string, line: ?int, in_app: true, function: ?string} */
    private function ownFrame(array $calls): ?array
    {
        $isPastLens = false;
        foreach ($calls as $i => $call) {
            $place = $this->place($call);
            if ($place === []) {
                continue;
            }
            if ($isPastLens && $place['in_app']) {
                // The line in a view is one of the compiled file.
                $line = str_ends_with($place['file'], '.blade.php') ? null : $place['line'];

                return ['file' => $place['file'], 'line' => $line, 'in_app' => true, 'function' => self::functionName($calls[$i + 1] ?? [])];
            }
            $isPastLens = $isPastLens || ! $place['in_app'];
        }

        return null;
    }

    private function place(array $place): array
    {
        if (! isset($place['file'])) {
            return [];   // built into PHP
        }
        $file = str_replace('\\', '/', $place['file']);
        // A compiled view has a hash for a name, which is another one in each release folder.
        if (preg_match('/\/[0-9a-f]{32,40}\.php$/D', $file) === 1) {
            $file = self::bladeFile($file) ?? $file;
        }
        $base  = rtrim(str_replace('\\', '/', $this->base), '/') . '/';
        $isOwn = str_starts_with($file, $base);
        $file  = $isOwn ? substr($file, strlen($base)) : $file;

        return [
            'file'   => $file,
            'line'   => $place['line'] ?? null,
            'in_app' => $isOwn && ! str_starts_with($file, 'vendor/') && ! str_starts_with($file, 'storage/framework/'),
        ];
    }

    /** Laravel writes it at the end of the compiled file. */
    private static function bladeFile(string $compiled): ?string
    {
        $end = is_file($compiled) ? file_get_contents($compiled, offset: max(0, filesize($compiled) - 1000)) : '';

        return preg_match('/\/\*\*PATH (.+?) ENDPATH\*\*\//', (string) $end, $match) === 1 ? $match[1] : null;
    }

    private static function functionName(array $call): ?string
    {
        $function = $call['function'] ?? '';
        if (in_array($function, ['', 'include', 'include_once', 'require', 'require_once'], true)) {
            return null;   // code outside any function
        }
        // PHP 8.4 puts the file and the line into it.
        if (str_contains($function, '{closure')) {
            $function = '{closure}';
        }

        return isset($call['class']) ? self::className($call['class']) . ($call['type'] ?? '->') . $function : $function;
    }

    /** A message can name an anonymous class or a closure, and PHP puts the file and the line into those names. */
    private static function withoutPlaces(string $message): string
    {
        return preg_replace(['/@anonymous\0[^$]*+\$[0-9a-f]++/', '/(\{closure:(?:[^{}]++|(?1))*+\})/'], ['@anonymous', '{closure}'], $message) ?? $message;
    }

    /** The name of an anonymous class goes on with a zero byte, its file and its line. */
    public static function className(string $class): string
    {
        return explode("\0", $class, 2)[0];
    }
}
