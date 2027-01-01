<?php

// What one worker needs for 10,000 small jobs: jobs.php folder-of-the-application. With and without Lens: LENS_ENABLED=false.
// The application is one that sdk/laravel/tests/real-app/make.sh made. Put its database in memory, or the disk is all that is measured:
// cp database/database.sqlite /dev/shm/jobs.sqlite; export DB_DATABASE=/dev/shm/jobs.sqlite LOG_CHANNEL=null

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

DB::table('jobs')->delete();
dispatch(new App\LensTask('done'));
$job = (array) DB::table('jobs')->first();
DB::table('jobs')->delete();
foreach (array_chunk(array_fill(0, 10_000, ['id' => null] + $job), 500) as $jobs) {
    DB::table('jobs')->insert($jobs);
}
unset($jobs);

$ends   = new SplFixedArray(10_000);
$count  = $memory = 0;
app('events')->listen(JobProcessed::class, static function () use ($ends, &$count, &$memory): void {
    if (++$count === 1000) {
        gc_collect_cycles();
        $memory = memory_get_usage();
    }
    $ends[$count - 1] = hrtime(true);
});
Artisan::call('queue:work', ['--stop-when-empty' => true, '--memory' => 1000]);
gc_collect_cycles();
$grew = memory_get_usage() - $memory;

// From the end of one job to the end of the next. The median, because other programs slow some of them down.
$times = [];
for ($i = 1000; $i < $count; $i++) {
    $times[] = ($ends[$i] - $ends[$i - 1]) / 1e6;
}
sort($times);
printf("%-10s %d jobs, median %.3f ms, p95 %.3f ms, memory grew by %d bytes after the first 1000\n", config('lens.enabled') ? 'with Lens' : 'without', $count, $times[intdiv(count($times), 2)], $times[(int) (count($times) * 0.95)], $grew);
