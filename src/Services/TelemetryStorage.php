<?php

namespace DevSarto\TelescopeLens\Services;

use Illuminate\Support\Facades\Schema;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Storage\DatabaseEntriesRepository;

/** Telescope is the source of truth for both the native repository and Lens queries. */
final class TelemetryStorage
{
    public const SQLITE = 'lens_sqlite';
    public const CORE = ['telescope_entries', 'telescope_entries_tags', 'telescope_monitoring'];

    public static function configure(?string $connection): void
    {
        if ($connection === null || $connection === '') {
            return;
        }

        if ($connection === self::SQLITE && ! config('database.connections.'.self::SQLITE)) {
            config(['database.connections.'.self::SQLITE => [
                'driver' => 'sqlite',
                'database' => storage_path('app/telescope/telescope.sqlite'),
                'foreign_key_constraints' => true,
                'busy_timeout' => 250,
                'journal_mode' => 'WAL',
                'synchronous' => 'NORMAL',
            ]]);
        }

        config(['telescope.storage.database.connection' => $connection]);
    }

    public function current(): string
    {
        return config('telescope.storage.database.connection') ?: config('database.default');
    }

    /** Catch direct aliases. Network proxies and other aliases still need operator verification. */
    public function sharesPrimary(string $name): bool
    {
        $default = config('database.default');
        if ($name === $default) {
            return true;
        }

        $primary = config("database.connections.{$default}", []);
        $candidate = config("database.connections.{$name}", []);
        if (! $candidate || ($candidate['database'] ?? null) === ':memory:') {
            return false;
        }
        if (! empty($candidate['url']) && $candidate['url'] === ($primary['url'] ?? null)) {
            return true;
        }
        foreach (['driver', 'host', 'port', 'database', 'unix_socket', 'url'] as $key) {
            if (($primary[$key] ?? null) !== ($candidate[$key] ?? null)) {
                return false;
            }
        }

        return true;
    }

    public function provision(string $name): void
    {
        if (! preg_match('/^[a-zA-Z0-9_-]+$/D', $name) || ($name !== self::SQLITE && ! config("database.connections.{$name}"))) {
            throw new \RuntimeException('Use a configured database connection or lens_sqlite.');
        }

        self::configure($name);
        if ($name === self::SQLITE) {
            $path = config("database.connections.{$name}.database");
            if ($path !== storage_path('app/telescope/telescope.sqlite')) {
                throw new \RuntimeException('The lens_sqlite connection name is reserved for managed local storage.');
            }
            if (! is_file($path)) {
                $dir = dirname($path);
                if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                    throw new \RuntimeException('Cannot create the private telemetry directory.');
                }
                $handle = @fopen($path, 'xb');
                if (! $handle) {
                    throw new \RuntimeException('Cannot create the telemetry SQLite file.');
                }
                fclose($handle);
                chmod($path, 0600);
            }
        }
    }

    public function nativeTables(string $name): array
    {
        $schema = Schema::connection($name);
        return array_values(array_filter(self::CORE, fn ($table) => $schema->hasTable($table)));
    }

    public function problems(): array
    {
        $problems = [];
        if (! app()->bound(EntriesRepository::class)) {
            $problems[] = 'Telescope repository is unbound. Check package discovery and TELESCOPE_DRIVER.';
        } elseif (! app(EntriesRepository::class) instanceof DatabaseEntriesRepository) {
            $problems[] = 'Lens requires the standard Telescope SQL schema. Verify your custom repository.';
        }
        if (! config('telescope.enabled')) {
            $problems[] = 'Telescope is disabled. No new Telescope entries will be recorded.';
        }

        $name = $this->current();
        $schema = Schema::connection($name);
        $required = array_merge(self::CORE, [
            'telescope_lens_issues', 'telescope_lens_issue_events', 'telescope_lens_issue_users',
            'telescope_lens_issue_stats', 'telescope_lens_issue_tags', 'telescope_lens_issue_activity',
            'telescope_lens_seen_events', 'telescope_lens_merged_fingerprints', 'telescope_lens_releases',
            'telescope_lens_apps', 'telescope_lens_alert_log', 'telescope_lens_perf', 'telescope_lens_jobs', 'telescope_lens_http', 'telescope_lens_queries', 'telescope_lens_alerts_sent', 'telescope_lens_cron',
            'telescope_lens_cron_runs', 'telescope_lens_ticket_deliveries',
        ]);
        $missing = array_filter($required, fn ($table) => ! $schema->hasTable($table));
        if ($missing) {
            $problems[] = 'Missing tables on '.$name.' — '.implode(', ', $missing);
        }
        if (! $schema->hasColumn('telescope_entries', 'search_text')) {
            $problems[] = 'Missing telescope_entries.search_text.';
        }
        $vectors = config('telescope-lens.pgvector.connection') ?: $name;
        if (! Schema::connection($vectors)->hasTable('telescope_vectors')) {
            $problems[] = "Missing telescope_vectors on {$vectors}.";
        }

        return $problems;
    }
}
