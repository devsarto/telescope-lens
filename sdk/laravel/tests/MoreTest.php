<?php

namespace Lens\Laravel\Tests;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/** LENS_SEND: nothing about a person unless it is chosen, only what is chosen, and never a secret. */
final class MoreTest extends TestCase
{
    private const SECRET = 'Tr0ub4dor-and-3';

    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);
        $data = $this->providedData();
        $app['config']->set('lens.send', (array) ($data[0] ?? []));
        $app['config']->set(['session.driver' => 'array', 'cache.default' => 'array', 'mail.default' => 'array', 'queue.default' => 'database', 'logging.default' => 'null']);
    }

    /** One page that does everything there is a choice for. What is private has "jane" in it, what is secret is SECRET. */
    private function page(): array
    {
        Schema::create('jobs', static function ($table): void {
            $table->id();
            $table->string('queue');
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        Schema::create('people', static function ($table): void {
            $table->id();
            $table->string('name');
            $table->string('pass_phrase');
        });
        Http::fake(['*' => Http::response(['answer' => 'jane-of-call', 'token' => self::SECRET])]);
        Route::middleware('web')->post('/page', static function () {
            session(['cart' => 'jane-of-session', 'api_token' => self::SECRET]);
            DB::select('select ? as name', ['jane-of-query']);
            DB::select('select 1 from users where password = ?', [self::SECRET]);
            Cache::put('cart', 'jane-of-cache');
            Cache::put('api_token', self::SECRET);
            Person::create(['name' => 'jane-of-model', 'pass_phrase' => self::SECRET]);
            event(new Happened('jane-of-event', self::SECRET));
            Work::dispatch('jane-of-job', self::SECRET);
            Mail::to('jane-of-mail@example.com')->send(new Letter);
            Http::withToken(self::SECRET)->withHeaders(['X-Name' => 'jane-of-header'])->post('https://api.example.com/a', ['who' => 'jane-of-body', 'password' => self::SECRET]);

            return response()->json(['name' => 'jane-of-answer', 'token' => self::SECRET])->header('X-Name', 'jane-of-answer-header');
        });
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->post('/page', [], ['X-Name' => 'jane-of-request', 'X-Forwarded-For' => '203.0.113.8', 'Authorization' => 'Bearer ' . self::SECRET,
            'Cookie' => 'a=' . self::SECRET, 'User-Agent' => 'Mozilla/5.0 Firefox/140.0'])->assertOk();

        return $this->message();
    }

    public static function choices(): array
    {
        return [
            'nothing'      => [[], []],
            'headers'      => [['headers'], ['jane-of-request', 'jane-of-answer-header']],
            'ip'           => [['ip'], ['203.0.113.7']],
            'session'      => [['session'], ['jane-of-session']],
            'responses'    => [['responses'], ['jane-of-answer"']],
            'query_values' => [['query_values'], ['jane-of-query']],   // not of the model: one of its columns is a secret, and values have no names
            'cache_values' => [['cache_values'], ['jane-of-cache']],
            'mails'        => [['mails'], ['jane-of-mail@example.com', 'jane-of-subject', 'jane-of-letter']],
            'events'       => [['events'], ['jane-of-event']],
            'jobs'         => [['jobs'], ['jane-of-job']],
            'models'       => [['models'], ['jane-of-model']],
            'calls'        => [['calls'], ['jane-of-call', 'jane-of-header', 'jane-of-body']],
            'all'          => [['all'], ['jane-of-request', '203.0.113.7', '203.0.113.8', 'jane-of-session', 'jane-of-answer"', 'jane-of-query', 'jane-of-cache', 'jane-of-mail@example.com', 'jane-of-subject',
                'jane-of-letter', 'jane-of-event', 'jane-of-job', 'jane-of-model', 'jane-of-call', 'jane-of-header', 'jane-of-body', 'jane-of-answer-header']],
            'a typing error' => [['session ', 'everything'], []],
        ];
    }

    #[DataProvider('choices')]
    public function test_only_what_was_chosen_is_sent_and_no_secret(array $chosen, array $expected): void
    {
        $text = json_encode($this->page(), JSON_UNESCAPED_SLASHES);
        self::assertStringNotContainsString(self::SECRET, $text);
        preg_match_all('/jane-of-[a-z-]+(?:@example\.com)?(?:"(?=[,}]))?|203\.0\.113\.\d/', $text, $found);
        $without = static fn (string $one): string => rtrim($one, '"');
        self::assertEqualsCanonicalizing(array_map($without, $expected), array_values(array_unique(array_map($without, $found[0]))));
    }

    public function test_harmless_headers_are_always_there(): void
    {
        $more = $this->page()['more'];
        self::assertSame('Mozilla/5.0 Firefox/140.0', $more['headers']['user-agent']);
        self::assertSame('application/json', $more['response_headers']['content-type']);
        self::assertSame(['headers', 'response_headers'], array_keys($more));
    }

    #[DataProvider('everything')]
    public function test_large_things_do_not_push_the_error_out(array $chosen): void
    {
        Route::get('/large', static function (): string {
            for ($i = 0; $i < 60; $i++) {
                DB::select('select ? as text', [str_repeat("\u{1}é", 20_000)]);
            }

            return str_repeat('<p>jane</p>', 100_000);
        });
        $this->get('/large')->assertOk();
        $m = $this->message();   // which is checked against the limits of the format
        self::assertSame('GET /large', $m['name']);
        self::assertCount(60, $m['timeline']);
        self::assertArrayHasKey('more', $m);
    }

    #[DataProvider('everything')]
    public function test_secrets_that_have_their_name_somewhere_else(array $chosen): void
    {
        Http::fake(['*' => Http::response('ok', 200, ['Content-Type' => 'text/plain'])]);
        Route::get('/login', static function (): string {
            Http::attach('password', self::SECRET)->attach('who', 'jane-of-form')->post('https://api.example.com/a');
            Http::asMultipart()->post('https://api.example.com/b', ['password' => self::SECRET, 'who' => 'jane-of-list']);

            return 'ok';
        });
        $this->withServerVariables(['PHP_AUTH_USER' => 'jane', 'PHP_AUTH_PW' => self::SECRET, 'PHP_AUTH_DIGEST' => 'response="' . self::SECRET . '"'])->get('/login')->assertOk();
        $text = json_encode($this->message(), JSON_UNESCAPED_SLASHES);
        self::assertStringNotContainsString(self::SECRET, $text);
        self::assertStringContainsString('jane-of-form', $text);
        self::assertStringContainsString('jane-of-list', $text);
    }

    #[DataProvider('everything')]
    public function test_the_answer_of_a_call_stays_as_the_application_got_it(array $chosen): void
    {
        $large = new class(\GuzzleHttp\Psr7\Utils::streamFor(str_repeat('a row; ', 50_000))) implements \Psr\Http\Message\StreamInterface
        {
            use \GuzzleHttp\Psr7\StreamDecoratorTrait;

            public int $read = 0;
            private \Psr\Http\Message\StreamInterface $stream;

            public function read($length): string
            {
                $this->read += $length;

                return $this->stream->read($length);
            }

            public function __toString(): string
            {
                throw new \LogicException('All of it was read: a download can be larger than the memory.');
            }
        };
        Http::fake(['*/large' => static fn () => new \GuzzleHttp\Promise\FulfilledPromise(new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'text/csv'], $large)),
            '*' => Http::response('abc', 200, ['Content-Type' => 'text/plain'])]);
        Route::get('/calls', static fn (): string => Http::get('https://api.example.com/a')->toPsrResponse()->getBody()->getContents()
            . Http::get('https://api.example.com/large')->toPsrResponse()->getBody()->tell());
        $this->get('/calls')->assertOk()->assertContent('abc0');
        self::assertLessThan(150_000, $large->read);
        $calls = array_values(array_filter($this->message()['timeline'], static fn (array $step): bool => $step['type'] === 'http'));
        self::assertSame('abc', $calls[0]['more']['response']);
        self::assertStringStartsWith('a row; a row; ', $calls[1]['more']['response'] ?? '');
    }

    #[DataProvider('everything')]
    public function test_large_values_are_not_held_until_the_end(array $chosen): void
    {
        $held = null;
        Route::get('/large-values', static function () use (&$held): string {
            $before = memory_get_usage();
            for ($i = 0; $i < 40; $i++) {
                Cache::put('large', str_repeat("row {$i}; ", 150_000));
                event(new Happened(str_repeat("row {$i}; ", 150_000), 'x'));
            }
            Cache::forget('large');
            $held = memory_get_usage() - $before;

            return 'ok';
        });
        $this->get('/large-values')->assertOk();
        self::assertLessThan(8_000_000, $held);   // of 100 MB
        self::assertNotEmpty(array_column($this->message()['timeline'], 'more'));   // the last ones have room
    }

    #[DataProvider('everything')]
    public function test_the_password_of_redis_is_not_sent(array $chosen): void
    {
        $connection = new class extends \Illuminate\Redis\Connections\Connection
        {
            protected $name = 'default';

            public function createSubscription($channels, \Closure $callback, $method = 'subscribe') {}
        };
        Route::get('/redis', static function () use ($connection): string {
            foreach ([['auth', [self::SECRET]], ['config', ['set', 'requirepass', self::SECRET]], ['set', ['api_token', self::SECRET]], ['set', ['cart', 'jane-of-redis']]] as [$command, $parameters]) {
                event(new \Illuminate\Redis\Events\CommandExecuted($command, $parameters, 0.1, $connection));
            }

            return 'ok';
        });
        $this->get('/redis')->assertOk();
        $text = json_encode($this->message());
        self::assertStringNotContainsString(self::SECRET, $text);
        self::assertStringContainsString('jane-of-redis', $text);
    }

    public static function everything(): array
    {
        return [[['all']]];
    }
}

final class Person extends Model
{
    protected $guarded = [];
    public $timestamps = false;
}

final class Happened
{
    public function __construct(public string $who, private string $password) {}
}

final class Work implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue;

    public function __construct(private string $who, public string $secret) {}
}

final class Letter extends Mailable
{
    public function build(): self
    {
        return $this->subject('jane-of-subject')->html('<p>jane-of-letter, password: Tr0ub4dor-and-3</p>');
    }
}
