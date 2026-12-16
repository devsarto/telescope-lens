<?php

use DevSarto\TelescopeLens\Services\EntryQueryService;
use DevSarto\TelescopeLens\Services\TelemetryStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Contracts\PrunableRepository;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

beforeEach(function () {
    $this->tmp = sys_get_temp_dir().'/lens-storage-'.bin2hex(random_bytes(8));
    foreach (['config', 'database/migrations', 'storage', 'bootstrap', 'app/Providers', 'resources/views'] as $dir) {
        mkdir($this->tmp.'/'.$dir, 0700, true);
    }
    file_put_contents($this->tmp.'/.env', "APP_NAME=Probe\n");
    file_put_contents($this->tmp.'/bootstrap/providers.php', "<?php\n\nreturn [\n];\n");
    file_put_contents($this->tmp.'/composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/']]]));
    file_put_contents($this->tmp.'/database/migrations/2025_01_01_010101_business.php', '<?php throw new RuntimeException("Unrelated migration executed");');
    $this->originalBase = app()->basePath();
    $this->originalStorage = storage_path();
    app()->setBasePath($this->tmp);
    app()->useStoragePath($this->tmp.'/storage');
    config([
        'database.connections.business' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'database.connections.metrics' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'database.default' => 'business',
        'telescope.storage.database.connection' => 'business',
        'telescope.enabled' => true,
        'telescope.watchers' => [],
        'telescope-lens.storage_connection' => null,
    ]);
    app()->register(Laravel\Telescope\TelescopeServiceProvider::class);
});

afterEach(function () {
    DB::purge(TelemetryStorage::SQLITE);
    app()->setBasePath($this->originalBase);
    app()->useStoragePath($this->originalStorage);
    (new Illuminate\Filesystem\Filesystem())->deleteDirectory($this->tmp);
});

it('installs native Telescope and Lens on a private SQLite file and leaves business tables alone', function () {
    $this->artisan('telescope-lens:install --quick')->assertSuccessful();
    expect(file_get_contents($this->tmp.'/.env'))->toContain('TELESCOPE_DB_CONNECTION=lens_sqlite')
        ->and(is_file(storage_path('app/telescope/telescope.sqlite')))->toBeTrue()
        ->and(is_file(resource_path('views/vendor/telescope/layout.blade.php')))->toBeFalse()
        ->and(is_file(config_path('telescope.php')))->toBeTrue()
        ->and(file_get_contents(base_path('bootstrap/providers.php')))->toContain('TelescopeServiceProvider')
        ->and(app(TelemetryStorage::class)->problems())->toBe([]);
    expect(DB::connection('business')->table('sqlite_master')->where('name', 'like', 'telescope%')->count())->toBe(0);

    $repo = app(EntriesRepository::class);
    $entry = IncomingEntry::make(['uri' => '/probe', 'method' => 'GET', 'response_status' => 200])->type('request')->tags(['probe']);
    Telescope::$entriesQueue = [$entry];
    Telescope::store($repo);
    $repo->monitor(['probe']);
    expect($repo->find($entry->uuid)->id)->toBe($entry->uuid)
        ->and($repo->monitoring())->toContain('probe')
        ->and(app(EntryQueryService::class)->findEntryWithBatch($entry->uuid))->not->toBeNull()
        ->and(DB::connection('lens_sqlite')->table('telescope_entries')->value('search_text'))->not->toBeNull()
        ->and(app(PrunableRepository::class)->prune(now()->addMinute(), false))->toBe(1);
    $this->artisan('telescope-lens:install --quick')->assertSuccessful();
});

it('prepares a named destination independently of existing migration history and leaves the source active', function () {
    config(['telescope.storage.database.connection' => 'testing']);
    $this->artisan('telescope-lens:install --quick --storage=metrics')->assertFailed();
    $this->artisan('telescope-lens:install --storage=metrics --prepare-only')->assertSuccessful();
    expect(Schema::connection('metrics')->hasColumn('telescope_entries', 'search_text'))->toBeTrue()
        ->and(Schema::connection('metrics')->hasTable('telescope_lens_issues'))->toBeTrue()
        ->and(Schema::connection('business')->hasTable('migrations'))->toBeFalse()
        ->and(config('telescope.storage.database.connection'))->toBe('testing')
        ->and(file_get_contents($this->tmp.'/.env'))->toBe("APP_NAME=Probe\n");
    $this->artisan('telescope-lens:install --storage=metrics --prepare-only')->assertFailed();
});

it('rejects invalid storage without falling back to the primary database', function () {
    $this->artisan('telescope-lens:install --storage=invalid --quick')->assertFailed();
    expect(Schema::connection('business')->hasTable('telescope_entries'))->toBeFalse();
});

it('flags inline execution and a shared database queue in strict checks', function () {
    Illuminate\Support\Facades\Http::preventStrayRequests();
    $this->artisan('telescope-lens:install --quick --storage=metrics')->assertSuccessful();
    $this->artisan('telescope-lens:status --strict')->assertFailed();
    config(['telescope-lens.async_events' => true, 'queue.default' => 'jobs',
        'queue.connections.jobs' => ['driver' => 'database', 'connection' => 'business']]);
    $this->artisan('telescope-lens:status --strict')->assertFailed();
    config(['queue.connections.jobs.driver' => 'redis']);
    $this->artisan('telescope-lens:status --strict')->assertSuccessful();
});

it('requires an explicit production choice even with a published but unmigrated Telescope config', function () {
    app()->instance('env', 'production');
    file_put_contents(config_path('telescope.php'), '<?php return [];');
    $this->artisan('telescope-lens:install --quick')->assertFailed();
    expect(Schema::connection('business')->hasTable('telescope_entries'))->toBeFalse()
        ->and(file_get_contents(base_path('.env')))->toBe("APP_NAME=Probe\n");
});

it('persists encrypted issue jobs independently of a rolled back application transaction', function () {
    config([
        'app.key' => 'base64:'.base64_encode(random_bytes(32)),
        'telescope-lens.async_events' => true,
        'telescope-lens.queue.connection' => 'isolated',
        'telescope-lens.event_queue' => 'critical',
        'queue.connections.isolated' => [
            'driver' => 'database', 'connection' => 'metrics', 'table' => 'jobs',
            'queue' => 'default', 'after_commit' => true, 'retry_after' => 90,
        ],
        'telescope.storage.database.connection' => 'testing',
        'telescope-lens.alerts.enabled' => false,
    ]);
    DB::connection('metrics')->statement('CREATE TABLE jobs (id INTEGER PRIMARY KEY, queue TEXT, payload TEXT, attempts INTEGER, reserved_at INTEGER, available_at INTEGER, created_at INTEGER)');
    DB::connection('business')->beginTransaction();
    try {
        expect(DevSarto\TelescopeLens\TelescopeLens::captureMessage('sensitive error detail'))->toBeTrue();
    } finally {
        DB::connection('business')->rollBack();
    }
    $jobs = DB::connection('metrics')->table('jobs');
    expect($jobs->count())->toBe(1)
        ->and($jobs->value('payload'))->not->toContain('sensitive error detail')
        ->and(lensIssues()->count())->toBe(0);
    $job = app('queue')->connection('isolated')->pop('critical');
    $job->fire();
    expect($jobs->count())->toBe(0)->and(lensIssues()->value('message'))->toBe('sensitive error detail');
});

it('rejects a named alias for the primary database before preparing any tables', function () {
    $primary = ['driver' => 'sqlite', 'database' => $this->tmp.'/business.sqlite'];
    config(['database.connections.business' => $primary, 'database.connections.alias' => $primary]);
    $this->artisan('telescope-lens:install --prepare-only --storage=alias')->assertFailed();
    expect(file_exists($primary['database']))->toBeFalse();
});
