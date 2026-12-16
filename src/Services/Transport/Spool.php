<?php

namespace DevSarto\TelescopeLens\Services\Transport;

/**
 * Events on disk, waiting for a database or a monitor that was not reachable.
 *
 * One small JSON file per event under storage/telescope-lens/spool. Writing one
 * needs no database, no network and no service container, so it still works in
 * a shutdown handler after a fatal error. Files are written to a temporary name
 * and renamed, so a reader never sees half of one.
 */
class Spool
{
    public function __construct(
        private readonly string $path,
        private readonly int    $maxFiles = 5000,
        private readonly int    $maxAgeHours = 72,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            (string) (config('telescope-lens.spool.path') ?: storage_path('telescope-lens/spool')),
            (int) config('telescope-lens.spool.max_files', 5000),
            (int) config('telescope-lens.spool.max_age_hours', 72),
        );
    }

    public function path(): string
    {
        return $this->path;
    }

    /** Separate quota and retry order so a monitor outage cannot block local recovery. */
    public function forwarded(): self
    {
        return new self($this->path.'/forward', $this->maxFiles, $this->maxAgeHours);
    }

    /** Events the current transport must never deliver. Nothing reads them back; they expire after max_age_hours. */
    public function held(): self
    {
        return new self($this->path.'/held', $this->maxFiles, $this->maxAgeHours);
    }

    /** Moves a spooled file into held(), out of the delivery queue. */
    public function setAside(string $file): bool
    {
        $held = $this->held()->path();

        try {
            if (! is_dir($held) && ! @mkdir($held, 0700, true) && ! is_dir($held)) {
                return false;
            }

            return @rename($file, $held . '/' . basename($file));
        } catch (\Throwable) {
            return false;
        }
    }

    public function write(array $event): bool
    {
        try {
            if (! is_dir($this->path) && ! @mkdir($this->path, 0700, true) && ! is_dir($this->path)) {
                return false;
            }

            // A full spool means something has been wrong for a long time; the newest
            // events are dropped rather than filling the disk.
            if ($this->maxFiles > 0 && $this->count() >= $this->maxFiles) {
                return false;
            }

            $json = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json === false) {
                return false;
            }

            $id   = preg_replace('/[^A-Za-z0-9-]/', '', (string) ($event['id'] ?? '')) ?: bin2hex(random_bytes(8));
            $name = sprintf('%.4F-%s', microtime(true), substr($id, 0, 40));
            $tmp  = $this->path . '/.' . $name . '.tmp';

            if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
                return false;
            }

            if (! @chmod($tmp, 0600)) {
                @unlink($tmp);
                return false;
            }

            return @rename($tmp, $this->path . '/' . $name . '.json');
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<string> Oldest first. */
    public function files(int $limit = 100): array
    {
        $files = @glob($this->path . '/*.json') ?: [];
        sort($files);

        return array_slice($files, 0, max(1, $limit));
    }

    public function count(): int
    {
        return count(@glob($this->path . '/*.json') ?: []);
    }

    public function isEmpty(): bool
    {
        return ! is_dir($this->path) || $this->count() === 0;
    }

    public function read(string $file): ?array
    {
        $json  = @file_get_contents($file);
        $event = is_string($json) ? json_decode($json, true) : null;

        return is_array($event) ? $event : null;
    }

    public function delete(string $file): void
    {
        @unlink($file);
    }

    /** Removes files too old to be worth delivering, and temporary files a crash left behind. */
    public function prune(): int
    {
        $removed = 0;
        $cutoff  = time() - max(1, $this->maxAgeHours) * 3600;

        foreach (array_merge(@glob($this->path . '/*.json') ?: [], @glob($this->path . '/.*.tmp') ?: []) as $file) {
            if ((@filemtime($file) ?: time()) < $cutoff) {
                $removed += @unlink($file) ? 1 : 0;
            }
        }

        return $removed;
    }
}
