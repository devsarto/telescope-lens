<?php

use DevSarto\TelescopeLens\Services\EntryFormatterService;

/**
 * Verifies the source-file lookup that powers the timeline "Class@method · file:line"
 * label for entries that have no backtrace (queries, logs, dumps).
 */

beforeEach(function () {
    $this->formatter = new EntryFormatterService();
    $this->fixtureFile = sys_get_temp_dir() . '/ts_origin_fixture_' . bin2hex(random_bytes(4)) . '.php';

    file_put_contents($this->fixtureFile, <<<'PHP'
<?php

namespace App\Http\Middleware;

class Authenticate
{
    public function handle($request, $next)
    {
        $user = $request->user();
        return $next($request);
    }

    public function authenticate($request)
    {
        DB::table('users')->where('id', 1)->first();
        return true;
    }
}
PHP);
});

afterEach(function () {
    if (isset($this->fixtureFile) && is_file($this->fixtureFile)) {
        @unlink($this->fixtureFile);
    }
});

it('resolves Class@method for a query entry that only carries source file:line', function () {
    $entry = (object) ['type' => 'query'];
    $content = [
        'source' => [
            'file' => $this->fixtureFile,
            'line' => 15, // inside authenticate()
        ],
    ];

    $origin = $this->formatter->extractOrigin($entry, $content);

    expect($origin)->not->toBeNull()
        ->and($origin['class'])->toBe('App\\Http\\Middleware\\Authenticate')
        ->and($origin['function'])->toBe('authenticate')
        ->and($origin['line'])->toBe(15);
});

it('returns the inner-most enclosing method when the line is inside handle()', function () {
    $entry = (object) ['type' => 'query'];
    $content = [
        'source' => [
            'file' => $this->fixtureFile,
            'line' => 9, // inside handle()
        ],
    ];

    $origin = $this->formatter->extractOrigin($entry, $content);

    expect($origin['class'])->toBe('App\\Http\\Middleware\\Authenticate')
        ->and($origin['function'])->toBe('handle');
});

it('falls back to backtrace class@function for non-query entries', function () {
    $entry = (object) ['type' => 'log'];
    $content = [
        'backtrace' => [
            ['file' => '/app/Services/User.php', 'line' => 30, 'class' => 'App\\Services\\User', 'function' => 'register'],
            ['file' => '/app/Http/Controllers/UserController.php', 'line' => 12, 'class' => 'App\\Http\\Controllers\\UserController', 'function' => 'store'],
        ],
    ];

    // base_path() in the test env is the package root; inject the fixture path
    // that does NOT share the package prefix so the backtrace branch isn't taken.
    // Instead, ensure the explicit file/line on content is used.
    $content['file'] = '/app/Services/User.php';
    $content['line'] = 30;

    $origin = $this->formatter->extractOrigin($entry, $content);

    expect($origin)->not->toBeNull()
        ->and($origin['class'])->toBe('App\\Services\\User')
        ->and($origin['function'])->toBe('register');
});

it('shows a caller as a project-relative path, never a machine path', function () {
    $projectRoot = dirname(__DIR__, 3);
    $entry = (object) ['type' => 'query'];

    $inApp     = $this->formatter->extractOrigin($entry, ['file' => base_path('app/Http/Kernel.php'), 'line' => 3]);
    $inProject = $this->formatter->extractOrigin($entry, ['file' => $projectRoot . '/workbench/routes/web.php', 'line' => 75]);

    expect($inApp['file'])->toBe('app/Http/Kernel.php')
        ->and($inProject['file'])->toBe('workbench/routes/web.php');
});
