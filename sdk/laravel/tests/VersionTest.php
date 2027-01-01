<?php

namespace Lens\Laravel\Tests;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Route;

/** Which version of the application a message names. In real processes, with deploys: see real-app/commit.sh. */
final class VersionTest extends TestCase
{
    private const OLD = '3f2a91c0b7de4856a1c09e7f5b3d2468ace01357';
    private const NEW = 'ffffffffffffffffffffffffffffffffffffffff';

    private static ?string $release = null;
    private string $base;

    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);
        $this->base ??= $this->inbox . '-base';
        @mkdir($this->base . '/bootstrap/cache', recursive: true);
        file_put_contents($this->base . '/REVISION', self::OLD);
        $app->setBasePath($this->base);
        $app['config']->set('lens.release', self::$release);
    }

    protected function tearDown(): void
    {
        self::$release = null;
        (new Filesystem)->deleteDirectory($this->base);
        parent::tearDown();
    }

    public function test_it_is_the_one_the_process_started_with(): void
    {
        Route::get('/a', static fn (): string => 'ok');
        file_put_contents($this->base . '/REVISION', self::NEW);
        $this->get('/a')->assertOk();
        self::assertSame(['release' => self::OLD], $this->version());
        self::assertStringNotContainsString(self::OLD, json_encode(config()->all()), 'config:cache would keep it.');
    }

    public function test_a_name_does_not_hide_the_commit(): void
    {
        self::$release = '1.4.0';
        $this->refreshApplication();
        Route::get('/a', static fn (): string => 'ok');
        $this->get('/a')->assertOk();
        self::assertSame(['release' => '1.4.0', 'commit' => self::OLD], $this->version());
    }

    private function version(): array
    {
        return array_intersect_key($this->message()['app'], ['release' => 0, 'commit' => 0]);
    }
}
