<?php

namespace DevSarto\TelescopeLens\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use DevSarto\TelescopeLens\TelescopeLensServiceProvider;

class TestCase extends OrchestraTestCase
{
    protected function setUp(): void
    {
        // Hooks are static on Telescope and would pile up, one per booted test application.
        \Laravel\Telescope\Telescope::$afterStoringHooks = [];

        parent::setUp();
        $this->setUpDatabase();
    }

    protected function getPackageProviders($app): array
    {
        return [TelescopeLensServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', $this->testingConnection());
        $app['config']->set('telescope.storage.database.connection', 'testing');
        // Pinned here rather than left to env(): `testbench serve` writes a .env into the
        // shared skeleton app, and the suite must not change behaviour while it is running.
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('mail.default', 'array');
        $app['config']->set('session.driver', 'array');
        $app['config']->set('telescope-lens.embedding.provider', 'none');
        $app['config']->set('telescope-lens.qdrant.enabled', false);
        $app['config']->set('telescope-lens.llm.driver', 'none');
        $app['config']->set('telescope-lens.route.prefix', 'telescope-lens');
        $app['config']->set('telescope-lens.route.middleware', []);
    }

    /**
     * SQLite in memory by default. CI (and anyone locally) runs the same suite on a real
     * server by setting LENS_TEST_DB=pgsql|mysql plus LENS_TEST_DB_HOST / _PORT /
     * _DATABASE / _USERNAME / _PASSWORD — SQLite forgives things those two do not.
     */
    protected function testingConnection(): array
    {
        $driver = strtolower((string) (getenv('LENS_TEST_DB') ?: 'sqlite'));

        if ($driver === 'sqlite') {
            return ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
        }

        $defaults = $driver === 'pgsql'
            ? ['port' => '5432', 'username' => 'postgres', 'charset' => 'utf8']
            : ['port' => '3306', 'username' => 'root', 'charset' => 'utf8mb4'];

        return [
            'driver'    => $driver,
            'host'      => getenv('LENS_TEST_DB_HOST') ?: '127.0.0.1',
            'port'      => getenv('LENS_TEST_DB_PORT') ?: $defaults['port'],
            'database'  => getenv('LENS_TEST_DB_DATABASE') ?: 'lens_test',
            'username'  => getenv('LENS_TEST_DB_USERNAME') ?: $defaults['username'],
            'password'  => getenv('LENS_TEST_DB_PASSWORD') ?: '',
            'charset'   => $defaults['charset'],
            'prefix'    => '',
        ] + ($driver === 'mysql' ? ['collation' => 'utf8mb4_unicode_ci', 'strict' => true, 'engine' => null] : ['search_path' => 'public', 'sslmode' => 'prefer']);
    }

    protected function setUpDatabase(): void
    {
        // A real server keeps tables between tests; in-memory SQLite does not.
        Schema::connection('testing')->dropIfExists('telescope_vectors');
        Schema::connection('testing')->dropIfExists('telescope_entries_tags');
        Schema::connection('testing')->dropIfExists('telescope_entries');
        Schema::connection('testing')->dropIfExists('telescope_monitoring');

        // Telescope declares these as `uuid`. The fixtures use readable ids ("batch-001"),
        // which a native uuid column (PostgreSQL) refuses, so the test schema keeps them as
        // strings there. Native uuid typing is covered by the end-to-end run on the real
        // Telescope migration, not by this suite.
        $uuid = fn (Blueprint $table, string $column) => Schema::connection('testing')->getConnection()->getDriverName() === 'sqlite'
            ? $table->uuid($column)
            : $table->string($column, 36);

        Schema::connection('testing')->create('telescope_entries', function (Blueprint $table) use ($uuid) {
            $table->bigIncrements('sequence');
            $uuid($table, 'uuid');
            $uuid($table, 'batch_id');
            $table->string('family_hash')->nullable();
            $table->boolean('should_display_on_index')->default(true);
            $table->string('type', 20);
            $table->longText('content');
            $table->text('search_text')->nullable();
            $table->dateTime('created_at')->nullable();

            $table->unique('uuid');
            $table->index('batch_id');
            $table->index('family_hash');
            $table->index('created_at');
            $table->index(['type', 'should_display_on_index']);
        });

        Schema::connection('testing')->create('telescope_entries_tags', function (Blueprint $table) use ($uuid) {
            $table->bigIncrements('id');
            $uuid($table, 'entry_uuid');
            $table->string('tag');

            $table->index(['entry_uuid', 'tag']);
            $table->index('tag');

            $table->foreign('entry_uuid')
                ->references('uuid')
                ->on('telescope_entries')
                ->onDelete('cascade');
        });

        Schema::connection('testing')->create('telescope_monitoring', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('tag');
        });

        // Issue tables come from the package's own migration, so the tests exercise the real schema.
        $issues   = require __DIR__ . '/../database/migrations/2024_01_01_000003_create_telescope_lens_issues_tables.php';
        $extended = require __DIR__ . '/../database/migrations/2024_01_01_000004_extend_telescope_lens_issues.php';
        $alertLog = require __DIR__ . '/../database/migrations/2024_01_01_000005_create_telescope_lens_alert_log_table.php';
        $perf     = require __DIR__ . '/../database/migrations/2024_01_01_000006_create_telescope_lens_performance_tables.php';
        $cronRuns = require __DIR__ . '/../database/migrations/2024_01_01_000007_create_telescope_lens_cron_runs_table.php';
        $delivery = require __DIR__ . '/../database/migrations/2024_01_01_000008_track_ticket_deliveries_and_cron_state.php';
        $jobs     = require __DIR__ . '/../database/migrations/2024_01_01_000009_create_telescope_lens_jobs_table.php';
        $work     = require __DIR__ . '/../database/migrations/2024_01_01_000010_create_telescope_lens_http_queries_and_alerts_tables.php';
        $work->down();
        $jobs->down();
        $delivery->down();
        $cronRuns->down();
        $perf->down();
        $alertLog->down();
        $extended->down();
        $issues->down();
        $issues->up();
        $extended->up();
        $alertLog->up();
        $perf->up();
        $cronRuns->up();
        $delivery->up();
        $jobs->up();
        $work->up();
    }
}
