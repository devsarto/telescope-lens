<?php

namespace Lens\Laravel;

use Illuminate\Database\QueryException;
use PDOException;
use Throwable;
use WeakMap;

/** Turns an exception into the `errors` of a message, each exception once. */
final class Errors
{
    private const MAX_PREVIOUS = 10;
    private const MAX_FRAMES   = 101;   // one more than is sent, which tells Message that some are missing

    /** @var WeakMap<Throwable, true> it does not keep them alive, so it does not grow in a long process */
    private WeakMap $known;

    public function __construct(private readonly string $base)
    {
        $this->known = new WeakMap;
    }

    public function knows(Throwable $e): bool
    {
        return isset($this->known[$e]);
    }

    /** @return list<array> the exception and the ones that led to it, without those read before */
    public function read(Throwable $e): array
    {
        $errors = [];
        for (; $e !== null && ! $this->knows($e) && count($errors) < self::MAX_PREVIOUS; $e = $e->getPrevious()) {
            $this->known[$e] = true;
            $errors[] = [
                'class'   => self::className($e::class),
                'message' => $e instanceof QueryException ? Sql::error($e) : Sql::message($e->getMessage()),
                'frames'  => $this->frames($e),
            ];
            // It says the same as the one before it.
            if ($e instanceof QueryException && $e->getPrevious() instanceof PDOException) {
                $e = $e->getPrevious();
                $this->known[$e] = true;
            }
        }

        return $errors;
    }

    /** PHP's trace says for each function where it was called. The format wants each place, and the function it is in. */
    private function frames(Throwable $e): array
    {
        $place  = ['file' => $e->getFile(), 'line' => $e->getLine()];
        $frames = [];
        foreach ([...array_slice($e->getTrace(), 0, self::MAX_FRAMES - 1), []] as $call) {
            $frames[] = $this->place($place) + ['function' => self::functionName($call)];
            $place    = $call;
        }

        return $frames;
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

    /** The name of an anonymous class goes on with a zero byte, its file and its line. */
    private static function className(string $class): string
    {
        return explode("\0", $class, 2)[0];
    }
}
