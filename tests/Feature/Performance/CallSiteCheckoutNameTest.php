<?php

use DevSarto\TelescopeLens\Services\Performance\PerformanceRecorder;
use Illuminate\Support\Facades\File;

/**
 * Where a slow query came from is the first frame that is not this package's own. Which files are the
 * package's own must not depend on what the folder it is checked out in is called.
 *
 * The recorder is run from a copy of its shipped source placed in a folder of the test's choosing, in a
 * namespace of its own (so nothing already loaded is touched), and everything is removed afterwards.
 */

/** @return array{0: object, 1: string} A copy of the recorder, and the temporary folder everything lives in. */
function lensRecorderCopy(string $folder): array
{
    $root   = sys_get_temp_dir() . '/lens-callsite-' . bin2hex(random_bytes(4));
    $source = file_get_contents((new ReflectionClass(PerformanceRecorder::class))->getFileName());
    $ns     = 'LensCallSiteProbe' . bin2hex(random_bytes(4));

    $copy = str_replace('namespace DevSarto\TelescopeLens\Services\Performance;', "namespace {$ns};", $source, $replaced);
    expect($replaced)->toBe(1, 'the recorder\'s namespace line changed: update this helper');

    $path = "{$root}/{$folder}/src/Services/Performance/PerformanceRecorder.php";
    mkdir(dirname($path), 0777, true);
    file_put_contents($path, $copy);
    require $path;

    $class = "{$ns}\\PerformanceRecorder";

    return [new $class(), $root];
}

/** Where the recorder says the first slow query it was given came from. */
function lensRecordedCallSite(object $recorder): ?array
{
    return (new ReflectionProperty($recorder, 'slowQueries'))->getValue($recorder)[0]['where'] ?? null;
}

beforeEach(fn () => config()->set('telescope-lens.performance.slow_query_ms', 10));

it('attributes a slow query to the code that ran it, wherever the package is checked out', function (string $folder) {
    [$recorder, $root] = lensRecorderCopy($folder);

    try {
        $recorder->query('select * from orders', 50.0);
        $where = lensRecordedCallSite($recorder);

        expect($where)->not->toBeNull()
            ->and($where['file'])->toEndWith('tests/Feature/Performance/CallSiteCheckoutNameTest.php')
            ->and($where['file'])->not->toContain('PerformanceRecorder.php')
            ->and($where['in_app'])->toBeTrue();
    } finally {
        File::deleteDirectory($root);
    }
})->with([
    'an arbitrary folder name' => 'checkout-7f3',
    'spaces and brackets'      => 'my checkout (copy)',
    'the name it used to need' => 'telescope-lens',
]);

it('does not take application code for the package because of a folder name', function () {
    [$recorder, $root] = lensRecorderCopy('package');

    try {
        // An application whose own folder is called like the package's source folder used to be skipped.
        $caller = "{$root}/telescope-ai/src/OrderService.php";
        mkdir(dirname($caller), 0777, true);
        file_put_contents($caller, "<?php\nreturn function (\$recorder) {\n    \$recorder->query('select * from orders', 50.0);\n};\n");

        (require $caller)($recorder);
        $where = lensRecordedCallSite($recorder);

        expect($where)->not->toBeNull()
            ->and($where['file'])->toEndWith('src/OrderService.php')   // the caller, not the test that called it
            ->and($where['line'])->toBe(3);
    } finally {
        File::deleteDirectory($root);
    }
});
