<?php

namespace Lens\Laravel\Tests;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Schema;
use Lens\Inbox;
use Lens\Laravel\LensServiceProvider;
use Lens\Tests\Format;
use Orchestra\Testbench\TestCase as Testbench;

abstract class TestCase extends Testbench
{
    protected string $inbox;

    protected function getPackageProviders($app): array
    {
        return [LensServiceProvider::class];
    }

    /** Not in defineEnvironment(): Testbench calls that after the providers have read their settings. */
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);
        $this->inbox = sys_get_temp_dir() . '/lens-laravel-' . bin2hex(random_bytes(6));
        $app['config']->set('lens', ['enabled' => true, 'inbox' => $this->inbox, 'ignore_paths' => ['up', 'admin/*'], 'ignore_jobs' => ['*Ignored*'], 'ignore_commands' => ['ignored:*']]);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('users', static function ($table): void {
            $table->id();
            $table->string('email')->unique();
            $table->string('password');
        });
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->inbox);
        parent::tearDown();
    }

    /** @return list<array> the messages since the last call, each checked against the format */
    protected function messages(): array
    {
        $file = $this->inbox . '/' . Inbox::FILE;
        self::assertFileDoesNotExist($this->inbox . '/' . Inbox::DROPPED);
        if (! is_file($file)) {
            return [];
        }
        // As the core takes it: a program in the background may be writing at this moment, and holds the lock then.
        rename($file, $file . '.taken');
        $taken = fopen($file . '.taken', 'r');
        flock($taken, LOCK_EX);
        $lines = array_values(array_filter(explode("\n", stream_get_contents($taken))));
        unlink($file . '.taken');
        fclose($taken);
        if (($all = getenv('LENS_MESSAGES')) !== false) {
            file_put_contents($all, implode("\n", $lines) . "\n", FILE_APPEND);   // for the core, see parse-with-core.sh
        }

        return array_map(Format::check(...), $lines);
    }

    protected function message(): array
    {
        $messages = $this->messages();
        self::assertCount(1, $messages);

        return $messages[0];
    }
}
