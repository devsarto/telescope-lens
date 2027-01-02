<?php

namespace Lens\Laravel\Tests;

use DateInterval;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as Notifications;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Lens\Laravel\Jobs;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class JobTest extends TestCase
{
    private const ID = '4bf92f3577b34da6a3ce929d0e0e4736';

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database', 'queue.connections.database.connection' => 'testing', 'queue.batching.database' => 'testing', 'queue.failed.driver' => 'null', 'cache.default' => 'array']);
        Schema::create('jobs', static function ($table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        Schema::create('job_batches', static function ($table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });
    }

    /** What the worker of a server does, until no job is left. */
    private function work(string $queue = 'default'): void
    {
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1, '--queue' => $queue]);
    }

    private static function texts(array $message, string $type): array
    {
        return array_column(array_filter($message['timeline'] ?? [], static fn (array $step): bool => $step['type'] === $type), 'text');
    }

    public function test_hundreds_of_new_jobs_push_nothing_else_out(): void
    {
        Route::get('/import', static function (): string {
            Log::info('it begins');
            Queue::bulk(array_fill(0, 700, new Task(static fn () => null)));

            return 'ok';
        });
        $this->get('/import')->assertOk();
        $m = $this->message();
        self::assertSame(array_fill(0, 50, Task::class . ', queued on default'), self::texts($m, 'job'));
        self::assertTrue($m['details_dropped']);
    }

    public function test_a_job_is_one_message_with_the_trace_of_its_request(): void
    {
        Route::get('/order', static function (): string {
            Task::dispatch(static function (): void {
                DB::table('users')->where('email', 'jane@example.com')->get();
                Log::info('invoice for jane@example.com');
            })->onQueue('mails');

            return 'ok';
        });
        $this->get('/order', ['traceparent' => '00-' . self::ID . '-00f067aa0ba902b7-01']);
        $this->work('mails');

        [$request, $job] = $this->messages();
        self::assertSame(['job', Task::class, 'ok', self::ID], [$job['kind'], $job['name'], $job['outcome'], $job['trace']]);
        self::assertSame(self::ID, $request['trace']);
        self::assertSame([Task::class . ', queued on mails'], self::texts($request, 'job'));
        // And not that Laravel takes it from its queue.
        self::assertSame(['select * from "users" where "email" = ?'], array_column($job['queries'], 'sql'));
        self::assertStringStartsWith('insert into "jobs"', $request['queries'][0]['sql']);
        $waited = $job['facts']['wait_ms'];
        self::assertTrue($waited >= 0 && $waited < 10_000);
        self::assertSame(['queue' => 'mails', 'connection' => 'database', 'attempt' => 1, 'max_tries' => 1, 'wait_ms' => $waited], $job['facts']);
        self::assertSame([], self::texts($job, 'job'));
        self::assertSame(['info: invoice for [email]'], self::texts($job, 'log'));
        self::assertGreaterThan(0, $job['ms']);
        self::assertGreaterThanOrEqual($request['time'], $job['time']);
        self::assertArrayNotHasKey('errors', $job);
    }

    public function test_each_attempt_is_a_message_with_its_error(): void
    {
        Task::dispatch(static fn () => throw new RuntimeException('no paper'), tries: 2);
        $this->work();
        [$first, $second] = $this->messages();   // and no third one, of the error alone
        foreach ([$first, $second] as $m) {
            self::assertSame(['job', 'failed', ['no paper']], [$m['kind'], $m['outcome'], array_column($m['errors'], 'message')]);
        }
        self::assertSame($first['trace'], $second['trace']);
        self::assertSame(['released, to be tried again'], self::texts($first, 'job'));
        self::assertSame([], self::texts($second, 'job'));
        self::assertTrue($first['facts']['released']);
        self::assertArrayNotHasKey('released', $second['facts']);   // given up
        self::assertArrayNotHasKey('wait_ms', $second['facts']);   // nobody knows since when
        self::assertSame([[1, 2], [2, 2]], array_map(static fn (array $m): array => [$m['facts']['attempt'], $m['facts']['max_tries']], [$first, $second]));
    }

    public function test_a_job_that_does_not_say_how_often_it_may_be_tried(): void
    {
        Queue::push(Old::class . '@handle', ['a' => 1]);
        $this->work();
        self::assertSame(['queue' => 'default', 'connection' => 'database', 'attempt' => 1], array_diff_key($this->message()['facts'], ['wait_ms' => 0]));
    }

    public function test_the_address_of_an_amazon_queue_is_cut_to_its_name(): void
    {
        Task::dispatch(static fn () => null)->onQueue($queue = 'https://sqs.eu-west-1.amazonaws.com/123456789012/mails');
        $this->work($queue);
        self::assertSame('mails', $this->message()['facts']['queue']);
    }

    public function test_an_error_that_is_not_reported_is_not_in_it(): void
    {
        Task::dispatch(static fn () => throw new class('quiet') extends RuntimeException implements ShouldntReport {});
        Task::dispatch(static fn () => throw new RuntimeException('loud'));
        $this->work();
        [$quiet, $loud] = $this->messages();
        self::assertSame('failed', $quiet['outcome']);
        self::assertArrayNotHasKey('errors', $quiet);
        self::assertSame(['loud'], array_column($loud['errors'], 'message'));
    }

    public function test_a_job_that_releases_deletes_or_fails_itself(): void
    {
        Task::dispatch(static fn (Task $job) => $job->attempts() === 1 ? $job->release() : null, tries: 2);
        $this->work();
        [$released, $done] = $this->messages();
        self::assertSame(['ok', 'ok'], [$released['outcome'], $done['outcome']]);
        self::assertSame(['released, to be tried again'], self::texts($released, 'job'));
        self::assertSame([], self::texts($done, 'job'));
        self::assertSame([1, 2], [$released['facts']['attempt'], $done['facts']['attempt']]);

        Task::dispatch(static fn (Task $job) => $job->delete());
        Task::dispatch(static fn (Task $job) => $job->fail(new RuntimeException('no such customer')));
        $this->work();
        [$deleted, $failed] = $this->messages();
        self::assertSame('ok', $deleted['outcome']);
        self::assertSame(['failed', ['no such customer']], [$failed['outcome'], array_column($failed['errors'], 'message')]);
    }

    public function test_a_job_whose_own_failed_method_throws(): void
    {
        $messages = [];
        BrokenTask::dispatch(static fn () => throw new RuntimeException('no paper'));
        Task::dispatch(function () use (&$messages): void {
            $messages = $this->messages();   // the worker goes on, and the message of the first is there
            DB::table('users')->count();
        });
        $this->work();
        self::assertCount(1, $messages);
        self::assertSame(['failed', ['failed() has failed']], [$messages[0]['outcome'], array_column($messages[0]['errors'], 'message')]);
        self::assertSame([], self::texts($messages[0], 'job'), 'It is not tried again.');
        self::assertSame('ok', $this->message()['outcome']);
    }

    public function test_a_job_that_has_no_tries_left_did_not_run(): void
    {
        Task::dispatch(static fn () => Log::info('never'));
        DB::table('jobs')->update(['attempts' => 1]);   // the worker was killed
        $this->work();
        $m = $this->message();
        self::assertSame('failed', $m['outcome']);
        self::assertSame('Illuminate\Queue\MaxAttemptsExceededException', $m['errors'][0]['class']);
    }

    public function test_a_job_that_takes_too_long(): void
    {
        // The signal of the worker's clock comes in the middle of the job, and then the worker kills itself.
        $messages = [];
        Task::dispatch(function (Task $job) use (&$messages): void {
            DB::table('users')->count();
            event(new JobTimedOut('database', $job->job));
            $messages = $this->messages();
        });
        $this->work();
        self::assertSame([], $this->messages());
        self::assertCount(1, $messages);
        self::assertSame(['failed', 'Illuminate\Queue\TimeoutExceededException'], [$messages[0]['outcome'], $messages[0]['errors'][0]['class']]);
        self::assertStringContainsString('JobTest', json_encode($messages[0]['errors'][0]['frames']));
        self::assertCount(1, $messages[0]['queries']);
        self::assertSame([true, true], [$messages[0]['facts']['timed_out'], $messages[0]['facts']['released']]);
    }

    public function test_a_delay_is_not_a_wait(): void
    {
        foreach ([60, now()->addMinute(), new DateInterval('PT1M')] as $delay) {
            Task::dispatch(static fn () => null)->delay($delay);
            DB::table('jobs')->update(['available_at' => time()]);
            $this->work();
            self::assertSame(0, (int) $this->message()['facts']['wait_ms']);
        }
        if (version_compare(app()->version(), '12', '>=')) {   // before it, the payload does not say what later() was given
            Queue::later(60, new Task(static fn () => null));
            usleep(20_000);
            DB::table('jobs')->update(['available_at' => time()]);
            $this->work();
            self::assertSame(0, (int) $this->message()['facts']['wait_ms']);
        }
    }

    public function test_a_job_that_runs_at_once_is_a_message_inside_the_request(): void
    {
        config(['queue.default' => 'sync']);
        Route::get('/order', static function (): string {
            DB::table('users')->count();
            Task::dispatch(static function (): void {
                DB::table('users')->find(1);
                Task::dispatch(static fn () => Log::info('innermost'));
                Log::info('after the innermost');
            });
            DB::table('users')->max('id');

            return 'ok';
        });
        $this->get('/order')->assertOk();
        [$inner, $outer, $request] = $this->messages();
        self::assertSame(['log'], array_column($inner['timeline'], 'type'));
        self::assertSame(['query', 'job', 'log'], array_column($outer['timeline'], 'type'));
        self::assertSame(['query', 'job', 'query'], array_column($request['timeline'], 'type'));
        self::assertSame([Task::class], self::texts($request, 'job'));
        self::assertCount(2, $request['queries']);
        self::assertCount(1, $outer['queries']);
        self::assertSame([$request['trace'], $request['trace']], [$inner['trace'], $outer['trace']]);
        self::assertSame(['sync', 1], [$outer['facts']['connection'], $outer['facts']['attempt']]);
        self::assertSame(['memory_mb', 'browser', 'os'], array_keys($request['facts']));
    }

    public function test_the_error_of_a_job_that_runs_at_once_is_the_requests(): void
    {
        config(['queue.default' => 'sync']);
        Route::get('/order', static function (): string {
            Task::dispatch(static fn () => throw new RuntimeException('no paper'));

            return 'ok';
        });
        $this->get('/order')->assertStatus(500);
        [$job, $request] = $this->messages();
        self::assertSame('failed', $job['outcome']);
        self::assertArrayNotHasKey('errors', $job);
        self::assertSame(['no paper'], array_column($request['errors'], 'message'));
        self::assertSame([Task::class . ' (failed)'], self::texts($request, 'job'));
    }

    public function test_a_job_after_the_response(): void
    {
        Route::get('/order', static function (): string {
            Task::dispatchAfterResponse(static fn () => DB::table('users')->find(1));
            Bus::dispatchAfterResponse(new Task(static fn () => report(new RuntimeException('later'))));

            return 'ok';
        });
        $callbacks = (fn (): array => $this->terminatingCallbacks)->call($this->app);
        for ($i = 0; $i < 2; $i++) {
            $this->get('/order')->assertOk();
            [$first, $second, $request] = $this->messages();
            self::assertSame(['job', 'job', 'request'], [$first['kind'], $second['kind'], $request['kind']]);
            self::assertSame([$request['trace'], $request['trace']], [$first['trace'], $second['trace']]);
            self::assertCount(1, $first['queries']);
            self::assertArrayNotHasKey('queries', $request);
            self::assertArrayNotHasKey('errors', $request);
            self::assertSame(['later'], array_column($second['errors'], 'message'));
            (fn () => $this->terminatingCallbacks = $callbacks)->call($this->app);   // Octane has a new application for each
        }
    }

    public static function oddTraces(): array
    {
        return [[null], ['x'], [[1]], [str_repeat('0', 32)], [7], [strtoupper(self::ID)]];
    }

    #[DataProvider('oddTraces')]
    public function test_a_payload_without_a_usable_trace(mixed $trace): void
    {
        Task::dispatch(static fn () => null);
        $payload = json_decode(DB::table('jobs')->value('payload'), true);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $payload['lens_trace']);
        DB::table('jobs')->update(['payload' => json_encode(['lens_trace' => $trace] + $payload)]);
        $this->work();
        $m = $this->message();
        self::assertSame('ok', $m['outcome']);
        self::assertNotSame($payload['lens_trace'], $m['trace']);
    }

    public function test_names(): void
    {
        config(['mail.default' => 'array']);
        Task::dispatch(static fn () => null);
        SecretTask::dispatch(static fn () => null);
        NamedTask::dispatch(static fn () => null);
        dispatch(static fn () => null);
        Event::listen('paid', Listener::class);
        event('paid');
        Mail::to('jane@example.com')->queue(new Invoice);
        Notifications::route('mail', 'jane@example.com')->notify(new Paid);
        Queue::push(Old::class . '@handle', ['a' => 1]);
        $this->work();
        $names = array_column($this->messages(), 'name');
        self::assertMatchesRegularExpression('/^Closure \(JobTest\.php:\d+\)$/', $names[3]);
        unset($names[3]);
        self::assertSame([Task::class, SecretTask::class, NamedTask::class, Listener::class, Invoice::class, Paid::class, Old::class], array_values($names));
    }

    public function test_chains_and_batches_keep_the_trace(): void
    {
        Route::get('/order', static function (): string {
            Bus::chain([new Task(static fn () => null), new SecretTask(static fn () => null)])->dispatch();
            Bus::batch([new Task(static fn () => null), new NamedTask(static fn () => null)])->then(static fn () => Log::info('all done'))->dispatch();

            return 'ok';
        });
        $this->get('/order')->assertOk();
        $this->work();
        $messages = $this->messages();
        self::assertSame(['request', 'job', 'job', 'job', 'job'], array_column($messages, 'kind'));
        self::assertCount(1, array_unique(array_column($messages, 'trace')));
        self::assertSame(['ok'], array_values(array_unique(array_column($messages, 'outcome'))));
    }

    public function test_jobs_to_ignore(): void
    {
        IgnoredTask::dispatch(static fn () => DB::table('users')->count());
        IgnoredTask::dispatch(static fn () => throw new RuntimeException('still sent'));
        $this->work();
        $m = $this->message();
        self::assertSame(['error', 'still sent'], [$m['kind'], $m['errors'][0]['message']]);
    }

    public function test_lens_never_fails_a_job(): void
    {
        $this->app->bind(Jobs::class, static fn () => throw new RuntimeException('Lens is broken'));
        $ran = 0;
        Task::dispatch(static function () use (&$ran): void {});
        Task::$last = static function () use (&$ran): void {
            $ran++;
        };
        $this->work();
        Task::$last = null;
        self::assertSame([1, 0], [$ran, DB::table('jobs')->count()]);
        self::assertSame([], $this->messages());
    }

    public function test_memory_does_not_grow(): void
    {
        config(['logging.default' => 'null']);
        Task::dispatch(static fn () => DB::table('users')->count());
        Task::dispatch(static fn () => throw new RuntimeException('no paper'), tries: 2);
        Task::dispatch(static fn (Task $job) => $job->attempts() === 1 ? $job->release() : null, tries: 2);
        Task::dispatch(static fn (Task $job) => $job->fail(new RuntimeException('given up')));
        $jobs = DB::table('jobs')->get()->map(static fn (object $job): array => ['id' => null] + (array) $job)->all();
        $run  = function (int $times) use ($jobs): int {
            for ($i = 0; $i < $times; $i++) {
                DB::table('jobs')->insert($jobs);
            }
            $this->work();
            $this->messages();
            gc_collect_cycles();

            return memory_get_usage();
        };
        $this->app['events']->forget(\Illuminate\Log\Events\MessageLogged::class);   // Laravel's test helper keeps every exception
        $run(20);
        $before = $run(20);
        // Without Lens it is 100 kB for these 500 attempts. One kept message for each would be 1 MB.
        self::assertLessThan(200_000, $run(100) - $before);
    }
}

class Task implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable;

    /** @var list<\Closure> closures of a test use what cannot be written into a payload */
    private static array $work = [];
    public static ?\Closure $last = null;
    private int $number;

    public function __construct(\Closure $work, public int $tries = 1)
    {
        self::$work[] = $work;
        $this->number = array_key_last(self::$work);
    }

    public function handle(): void
    {
        (self::$work[$this->number])($this);
        self::$last !== null && (self::$last)();
    }
}

final class SecretTask extends Task implements ShouldBeEncrypted {}

final class IgnoredTask extends Task {}

final class BrokenTask extends Task
{
    public function failed(): void
    {
        throw new RuntimeException('failed() has failed');
    }
}

final class NamedTask extends Task
{
    public function displayName(): string
    {
        return 'Invoice 1234';
    }
}

final class Listener implements ShouldQueue
{
    public function handle(): void {}
}

final class Invoice extends Mailable implements ShouldQueue
{
    public function build(): self
    {
        return $this->html('hello');
    }
}

final class Paid extends Notification implements ShouldQueue
{
    use Queueable;

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): \Illuminate\Notifications\Messages\MailMessage
    {
        return new \Illuminate\Notifications\Messages\MailMessage;
    }
}

final class Old
{
    public function handle($job): void
    {
        $job->delete();
    }
}
