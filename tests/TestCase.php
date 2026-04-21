<?php

namespace DevSarto\TelescopeSarto\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use DevSarto\TelescopeSarto\TelescopeSartoServiceProvider;

class TestCase extends OrchestraTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDatabase();
    }

    protected function getPackageProviders($app): array
    {
        return [TelescopeSartoServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver'   => 'sqlite',
            'database' => ':memory:',
            'prefix'   => '',
        ]);
        $app['config']->set('telescope.storage.database.connection', 'testing');
        $app['config']->set('telescope-sarto.qdrant.enabled', false);
        $app['config']->set('telescope-sarto.llm.driver', 'none');
        $app['config']->set('telescope-sarto.route.prefix', 'telescope-sarto');
        $app['config']->set('telescope-sarto.route.middleware', []);
    }

    protected function setUpDatabase(): void
    {
        Schema::connection('testing')->dropIfExists('telescope_entries_tags');
        Schema::connection('testing')->dropIfExists('telescope_entries');
        Schema::connection('testing')->dropIfExists('telescope_monitoring');

        Schema::connection('testing')->create('telescope_entries', function (Blueprint $table) {
            $table->bigIncrements('sequence');
            $table->uuid('uuid');
            $table->uuid('batch_id');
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

        Schema::connection('testing')->create('telescope_entries_tags', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('entry_uuid');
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
    }
}
