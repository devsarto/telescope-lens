<?php

namespace Lens\Laravel\Tests;

use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Redis\Connector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/** Changed models, what gates answered, and the commands for Redis, in the timeline. */
final class ChangesTest extends TestCase
{
    /** @return array{array, list<string>} the message, and the texts of its steps of one type */
    private function steps(string $type, callable $page): array
    {
        Route::get('/page', static function () use ($page): string {
            $page();

            return 'ok';
        });
        $this->get('/page')->assertOk();
        $message = $this->message();

        return [$message, array_column(array_filter($message['timeline'] ?? [], static fn (array $step): bool => $step['type'] === $type), 'text')];
    }

    private function parcels(): void
    {
        Schema::create('parcels', static function ($table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->integer('weight')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function test_a_changed_model_says_which_one_and_which_columns_and_no_value(): void
    {
        $this->parcels();
        [$m, $steps] = $this->steps('model', static function (): void {
            $parcel = Parcel::create(['name' => 'for jane doe']);
            Parcel::find($parcel->id)->update(['name' => 'for john doe', 'weight' => 471_147_114_711]);
            $parcel->delete();
            Parcel::all();
        });
        self::assertSame(['created ' . Parcel::class . ' 1', 'updated ' . Parcel::class . ' 1 (name, weight)', 'deleted ' . Parcel::class . ' 1'], $steps);
        self::assertStringNotContainsString(' doe', json_encode($m));
        self::assertStringNotContainsString('471147114711', json_encode($m));
    }

    public function test_a_model_without_a_key_breaks_nothing(): void
    {
        $this->parcels();
        Parcel::create(['name' => 'a']);
        Model::preventAccessingMissingAttributes();
        try {
            [, $steps] = $this->steps('model', static fn () => event('eloquent.updated: ' . Parcel::class, [Parcel::query()->select('name')->first()]));
        } finally {
            Model::preventAccessingMissingAttributes(false);
        }
        self::assertSame(['updated ' . Parcel::class], $steps);
    }

    public function test_a_gate_says_what_it_answered_and_about_what(): void
    {
        Gate::define('ship', static fn (?object $user, Parcel $parcel): Response => Response::deny('too heavy'));
        Gate::define('see', static fn (?object $user, mixed ...$more): bool => true);
        [$m, $steps] = $this->steps('gate', static function (): void {
            $parcel = new Parcel;
            $parcel->id = 7;
            Gate::allows('ship', $parcel);
            Gate::allows('see', [Parcel::class, 'jane-secret', 12]);
            Gate::allows('see');
        });
        self::assertSame(['denied ship on ' . Parcel::class . ' 7', 'allowed see on ' . Parcel::class . ', string, int', 'allowed see'], $steps);
        self::assertStringNotContainsString('jane-secret', json_encode($m));
    }

    private function redis(): void
    {
        config(['database.redis' => ['client' => 'fake', 'default' => [], 'cache' => []], 'cache.stores.redis' => ['driver' => 'redis', 'connection' => 'cache']]);
        Redis::extend('fake', fn (): Connector => new FakeRedis);   // not static: Laravel 12 binds it
    }

    public function test_a_command_for_redis_has_its_key_and_no_value(): void
    {
        $this->redis();
        [$m, $steps] = $this->steps('redis', static function (): void {
            Redis::set('stock:7', 'jane-secret');
            Redis::mget(['stock:7', 'stock:8']);
            Redis::mset(['stock:9' => 'jane-secret']);
            Redis::eval('return "jane-secret"', 0);
            Redis::get('reset:jane@example.com');
        });
        self::assertSame(['set stock:7', 'mget stock:7 stock:8', 'mset stock:9', 'eval', 'get reset:[email]'], $steps);
        self::assertStringNotContainsString('jane', json_encode($m));
    }

    public function test_the_cache_in_redis_is_not_told_twice(): void
    {
        $this->redis();
        [$m, $steps] = $this->steps('redis', static fn () => Cache::store('redis')->get('settings'));
        self::assertSame([], $steps);
        self::assertSame(['missed settings'], array_column(array_filter($m['timeline'], static fn (array $step): bool => $step['type'] === 'cache'), 'text'));
    }

    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);
        if ($this->name() === 'test_without_keys_only_the_names_of_the_commands_are_sent') {
            $app['config']->set('lens.cache_keys', false);
        }
    }

    public function test_without_keys_only_the_names_of_the_commands_are_sent(): void
    {
        $this->redis();
        [, $steps] = $this->steps('redis', static fn () => Redis::set('stock:7', '1'));
        self::assertSame(['set'], $steps);
    }

    public function test_hundreds_of_them_push_nothing_else_out(): void
    {
        $this->redis();
        Gate::define('see', static fn (?object $user = null): bool => true);
        [$m, $steps] = $this->steps('gate', static function (): void {
            event('it begins');
            for ($i = 0; $i < 300; $i++) {
                Gate::allows('see');
                Redis::get("key{$i}");
            }
        });
        self::assertCount(50, $steps);
        self::assertContains('it begins', array_column($m['timeline'], 'text'));
        self::assertTrue($m['details_dropped']);
    }
}

final class Parcel extends Model
{
    use SoftDeletes;

    protected $table = 'parcels';
    protected $guarded = [];
}

final class FakeRedis implements Connector
{
    public function connect(array $config, array $options): Connection
    {
        return new class extends Connection
        {
            public function __construct()
            {
                $this->client = new class
                {
                    public function __call(string $command, array $parameters): mixed
                    {
                        return null;
                    }
                };
            }

            public function createSubscription($channels, \Closure $callback, $method = 'subscribe'): void {}
        };
    }

    public function connectToCluster(array $config, array $clusterOptions, array $options): Connection
    {
        return $this->connect($config, $options);
    }
}
