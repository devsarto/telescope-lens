<?php

namespace Lens\Laravel\Tests;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Lens\Inbox;
use Lens\Laravel\Errors;
use Lens\Laravel\Recorder;
use RuntimeException;

final class RecorderTest extends TestCase
{
    public function test_what_began_inside_ends_with_it(): void
    {
        $recorder = new Recorder(new Inbox($this->inbox), new Errors(base_path()));
        $outer    = $recorder->begin(['kind' => 'job', 'name' => 'outer']);
        $inner    = $recorder->begin(['kind' => 'job', 'name' => 'inner']);
        $recorder->finish($outer, 'ok');
        $recorder->finish($inner, 'ok');   // too late
        $recorder->stop();
        self::assertSame('outer', $this->message()['name']);

        $recorder->error(new RuntimeException('after it'));   // and nothing that is over gets it
        self::assertSame('error', $this->message()['kind']);
    }

    public function test_where_a_statement_ran(): void
    {
        // The application's folder is here the one of all of Lens, so its own code is in it too.
        $recorder = new Recorder(new Inbox($this->inbox), new Errors(dirname(__DIR__, 3)));
        $events   = $this->app['events'];
        $events->forget(QueryExecuted::class);
        $events->listen(QueryExecuted::class, static fn (QueryExecuted $event) => Recorder::safely(static fn () => $recorder->query($event)));

        $work = $recorder->begin(['kind' => 'job', 'name' => 'orders']);
        foreach ([1, 2] as $id) {
            DB::select('select ? as first', [$id]); $line = __LINE__;
        }
        DB::query()->selectRaw('2 as second')->get();
        for ($i = 0; $i < 60; $i++) {
            DB::select("select 1 as c{$i}");
        }
        for ($i = 0; $i < 10; $i++) {
            DB::select('select 1 as often');
        }
        $recorder->finish($work, 'ok');

        $queries = array_column($this->message()['queries'], null, 'sql');
        self::assertSame(['sql' => 'select ? as first', 'n' => 2, 'file' => 'sdk/laravel/tests/RecorderTest.php', 'line' => $line, 'connection' => DB::getDefaultConnection()],
            array_diff_key($queries['select ? as first'], ['ms' => 0]));
        self::assertSame($line + 2, $queries['select ? as second']['line'] ?? null);
        // To look costs time: of many different ones only when they run often.
        self::assertArrayHasKey('file', $queries['select ? as c40']);
        self::assertArrayNotHasKey('file', $queries['select ? as c55']);
        self::assertSame($line + 7, $queries['select ? as often']['line']);
    }

    public function test_a_view_has_no_line(): void
    {
        $compiled = $this->inbox . '/' . str_repeat('a', 32) . '.php';
        is_dir($this->inbox) || mkdir($this->inbox, recursive: true);
        file_put_contents($compiled, '<?php echo 1; ?><?php /**PATH /app/resources/views/cart.blade.php ENDPATH**/ ?>');
        $errors = new Errors('/app');
        $lens   = ['file' => '/app/packages/lens/Recorder.php', 'line' => 1];
        $others = ['file' => '/app/vendor/laravel/framework/Connection.php', 'line' => 2];
        self::assertSame(['file' => 'resources/views/cart.blade.php', 'line' => null], $errors->caller([$lens, ['function' => 'x'], $others, ['file' => $compiled, 'line' => 3]]));
        self::assertSame([], $errors->caller([$lens, $others]));
        unlink($compiled);
    }
}
