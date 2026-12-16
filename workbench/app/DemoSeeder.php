<?php

namespace Workbench\App;

use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use DevSarto\TelescopeLens\Services\Issues\IssueRepository;
use DevSarto\TelescopeLens\Services\Issues\IssueWorkflow;
use DevSarto\TelescopeLens\Services\Issues\ReleaseTracker;
use DevSarto\TelescopeLens\Services\Performance\PerformanceRecorder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fills the demo app with two weeks of believable history, through the package's own
 * recording path, so every screen has something real to show:
 *
 *   issues of every type and level, in two apps and three environments, over four
 *   releases, in every state (open, resolved, ignored, snoozed, regressed, merged),
 *   with users, tags, breadcrumbs, cause chains, assignees and comments;
 *   a week of per-route performance; scheduled tasks in every state with run history.
 *
 * Demo app only: `php vendor/bin/testbench lens:demo-seed --fresh`.
 */
final class DemoSeeder
{
    private const RELEASES = ['v2.3.0', 'v2.3.1', 'v2.4.0', 'v2.4.1'];

    private array $log = [];

    public function __construct(
        private readonly IssueRecorder $recorder,
        private readonly IssueRepository $issues,
        private readonly IssueWorkflow $workflow,
        private readonly ReleaseTracker $releases,
    ) {}

    public function run(bool $fresh): array
    {
        mt_srand(42);
        $db = DB::connection(config('telescope.storage.database.connection'));

        if ($fresh) {
            foreach (['telescope_lens_issue_activity', 'telescope_lens_issue_tags', 'telescope_lens_merged_fingerprints', 'telescope_lens_issue_events',
                'telescope_lens_issue_users', 'telescope_lens_issue_stats', 'telescope_lens_seen_events', 'telescope_lens_alert_log', 'telescope_lens_issues',
                'telescope_lens_releases', 'telescope_lens_perf', 'telescope_lens_cron', 'telescope_lens_cron_runs'] as $table) {
                try {
                    $db->table($table)->delete();
                } catch (\Throwable) {
                }
            }
        }

        // The seed's own queries are not something to record.
        \Laravel\Telescope\Telescope::stopRecording();

        $db->transaction(function () use ($db) {
            $this->deploys();
            $ids = $this->issues();
            $this->workflowFor($ids);
            $this->performance($db);
            $this->scheduledTasks($db);
        });

        return $this->log;
    }

    // ─── Releases ──────────────────────────────────────────────────────────

    private function deploys(): void
    {
        // deployed() always writes; seen() writes once an hour per release, and its cache
        // would outlive a --fresh run.
        $db = DB::connection(config('telescope.storage.database.connection'));
        foreach (self::RELEASES as $i => $version) {
            $at = $this->releaseDate($i)->toDateTimeString();
            foreach (['shop', 'billing'] as $app) {
                foreach (['production', 'staging'] as $env) {
                    $this->releases->deployed($version, $env, $app);
                    $db->table('telescope_lens_releases')->where(['app' => $app, 'environment' => $env, 'version' => $version])
                        ->update(['deployed_at' => $at, 'first_seen_at' => $at]);
                }
            }
        }
        $this->log[] = count(self::RELEASES) . ' releases, deployed to production and staging';
    }

    private function releaseDate(int $i): Carbon
    {
        return now()->subDays([13, 9, 4, 1][$i])->setTime(10, 30);
    }

    private function releaseAt(Carbon $at): string
    {
        $current = self::RELEASES[0];
        foreach (self::RELEASES as $i => $version) {
            if ($at->gte($this->releaseDate($i))) {
                $current = $version;
            }
        }

        return $current;
    }

    // ─── Issues ────────────────────────────────────────────────────────────

    /**
     * Each template: what happened, where, and its shape over time.
     * pattern: steady | spike | new (last day) | old (stopped days ago) | rising.
     */
    private function catalog(): array
    {
        return [
            ['key' => 'payment-timeout', 'type' => 'exception', 'class' => 'App\\Exceptions\\PaymentGatewayTimeout', 'message' => 'Stripe did not answer within 10 seconds (charge for order #{n})',
                'file' => 'app/Services/Payments/StripeGateway.php', 'line' => 118, 'symbol' => 'StripeGateway::charge', 'route' => 'POST /checkout', 'action' => 'App\\Http\\Controllers\\CheckoutController@store',
                'handled' => false, 'pattern' => 'spike', 'count' => 340, 'users' => 120, 'chain' => [['class' => 'GuzzleHttp\\Exception\\ConnectException', 'message' => 'cURL error 28: Operation timed out after 10001 milliseconds']], 'tags' => ['payment_provider' => 'stripe', 'tenant' => ['acme', 'globex', 'initech']]],
            ['key' => 'null-address', 'type' => 'exception', 'class' => 'ErrorException', 'message' => 'Attempt to read property "postcode" on null',
                'file' => 'app/Services/Shipping/RateCalculator.php', 'line' => 57, 'symbol' => 'RateCalculator::quote', 'route' => 'GET /cart/shipping', 'action' => 'App\\Http\\Controllers\\CartController@shipping',
                'handled' => false, 'pattern' => 'steady', 'count' => 95, 'users' => 61, 'tags' => ['tenant' => ['acme', 'umbrella']]],
            ['key' => 'model-not-found', 'type' => 'exception', 'class' => 'Illuminate\\Database\\Eloquent\\ModelNotFoundException', 'message' => 'No query results for model [App\\Models\\Invoice] {n}',
                'file' => 'app/Http/Controllers/InvoiceController.php', 'line' => 33, 'symbol' => 'InvoiceController::show', 'route' => 'GET /invoices/{invoice}', 'action' => 'App\\Http\\Controllers\\InvoiceController@show',
                'handled' => true, 'pattern' => 'steady', 'count' => 60, 'users' => 22],
            ['key' => 'deadlock', 'type' => 'exception', 'class' => 'Illuminate\\Database\\QueryException', 'message' => 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock (update `stock` set `reserved` = `reserved` + ?)',
                'file' => 'app/Services/Inventory/StockReserver.php', 'line' => 74, 'symbol' => 'StockReserver::reserve', 'route' => 'POST /checkout', 'action' => 'App\\Http\\Controllers\\CheckoutController@store',
                'handled' => false, 'pattern' => 'rising', 'count' => 48, 'users' => 40],
            ['key' => 'mail-transport', 'type' => 'exception', 'class' => 'Symfony\\Component\\Mailer\\Exception\\TransportException', 'message' => 'Connection to "smtp.mailgun.org:587" timed out',
                'file' => 'app/Jobs/SendOrderConfirmation.php', 'line' => 41, 'symbol' => 'SendOrderConfirmation::handle', 'job' => 'SendOrderConfirmation', 'handled' => false, 'pattern' => 'old', 'count' => 75, 'users' => 0],
            ['key' => 'type-error', 'type' => 'exception', 'class' => 'TypeError', 'message' => 'App\\Support\\Money::fromCents(): Argument #1 ($cents) must be of type int, string given',
                'file' => 'app/Support/Money.php', 'line' => 22, 'symbol' => 'Money::fromCents', 'route' => 'POST /api/v1/refunds', 'action' => 'App\\Http\\Controllers\\Api\\RefundController@store',
                'handled' => false, 'pattern' => 'new', 'count' => 14, 'users' => 9, 'app' => 'billing'],
            ['key' => 'webhook-signature', 'type' => 'exception', 'class' => 'App\\Exceptions\\InvalidWebhookSignature', 'message' => 'Signature mismatch for webhook from 34.205.{n}.12',
                'file' => 'app/Http/Middleware/VerifyWebhookSignature.php', 'line' => 29, 'symbol' => 'VerifyWebhookSignature::handle', 'route' => 'POST /webhooks/stripe', 'action' => 'App\\Http\\Controllers\\WebhookController@stripe',
                'handled' => true, 'pattern' => 'steady', 'count' => 30, 'users' => 0, 'app' => 'billing'],
            ['key' => 'pdf-render', 'type' => 'exception', 'class' => 'RuntimeException', 'message' => 'wkhtmltopdf exited with code 1: QXcbConnection: Could not connect to display',
                'file' => 'app/Services/Reports/PdfRenderer.php', 'line' => 88, 'symbol' => 'PdfRenderer::render', 'job' => 'GenerateMonthlyStatement', 'handled' => false, 'pattern' => 'steady', 'count' => 26, 'users' => 0, 'app' => 'billing'],
            ['key' => 'duplicate-payment-1', 'type' => 'exception', 'class' => 'App\\Exceptions\\DuplicatePayment', 'message' => 'Order #{n} was already paid',
                'file' => 'app/Services/Payments/PaymentService.php', 'line' => 61, 'symbol' => 'PaymentService::capture', 'route' => 'POST /checkout', 'action' => 'App\\Http\\Controllers\\CheckoutController@store',
                'handled' => true, 'pattern' => 'steady', 'count' => 18, 'users' => 15],
            ['key' => 'duplicate-payment-2', 'type' => 'exception', 'class' => 'App\\Exceptions\\DuplicatePayment', 'message' => 'Order #{n} was already paid',
                'file' => 'app/Services/Payments/PaymentService.php', 'line' => 97, 'symbol' => 'PaymentService::confirm', 'route' => 'POST /checkout/confirm', 'action' => 'App\\Http\\Controllers\\CheckoutController@confirm',
                'handled' => true, 'pattern' => 'steady', 'count' => 9, 'users' => 8],
            ['key' => 'regressed', 'type' => 'exception', 'class' => 'App\\Exceptions\\CouponExpired', 'message' => 'Coupon SUMMER{n} expired',
                'file' => 'app/Services/Cart/CouponApplier.php', 'line' => 40, 'symbol' => 'CouponApplier::apply', 'route' => 'POST /cart/coupon', 'action' => 'App\\Http\\Controllers\\CartController@coupon',
                'handled' => false, 'pattern' => 'old', 'count' => 40, 'users' => 33],
            ['key' => 'staging-only', 'type' => 'exception', 'class' => 'InvalidArgumentException', 'message' => 'Unknown feature flag "new-checkout-v2"',
                'file' => 'app/Support/Features.php', 'line' => 19, 'symbol' => 'Features::enabled', 'route' => 'GET /checkout', 'action' => 'App\\Http\\Controllers\\CheckoutController@show',
                'handled' => false, 'pattern' => 'new', 'count' => 22, 'users' => 3, 'environment' => 'staging'],
            ['key' => 'critical-log', 'type' => 'log', 'level' => 'critical', 'class' => 'log.critical', 'message' => 'Inventory sync with the ERP failed: {n} SKUs left out of date',
                'file' => 'app/Console/Commands/SyncInventory.php', 'line' => 52, 'symbol' => 'SyncInventory::handle', 'command' => 'inventory:sync', 'handled' => true, 'pattern' => 'steady', 'count' => 12, 'users' => 0],
            ['key' => 'error-log', 'type' => 'log', 'level' => 'error', 'class' => 'log.error', 'message' => 'Customer import skipped {n} rows with an invalid e-mail',
                'file' => 'app/Imports/CustomerImport.php', 'line' => 64, 'symbol' => 'CustomerImport::row', 'job' => 'ImportCustomers', 'handled' => true, 'pattern' => 'steady', 'count' => 35, 'users' => 0],
            ['key' => 'oom', 'type' => 'fatal', 'level' => 'fatal', 'class' => 'PHP\\OutOfMemoryError', 'message' => 'Allowed memory size of 268435456 bytes exhausted (tried to allocate 20480 bytes)',
                'file' => 'vendor/laravel/framework/src/Illuminate/Collections/Arr.php', 'line' => 612, 'route' => 'GET /admin/reports/export', 'action' => 'App\\Http\\Controllers\\Admin\\ReportController@export',
                'handled' => false, 'pattern' => 'steady', 'count' => 7, 'users' => 3, 'context' => ['memory_peak_mb' => 256, 'memory_limit' => '256M', 'time_limit' => '60']],
            ['key' => 'timeout', 'type' => 'fatal', 'level' => 'fatal', 'class' => 'PHP\\TimeLimitExceeded', 'message' => 'Maximum execution time of 30 seconds exceeded',
                'file' => 'app/Services/Search/Reindexer.php', 'line' => 144, 'route' => 'POST /admin/search/reindex', 'action' => 'App\\Http\\Controllers\\Admin\\SearchController@reindex',
                'handled' => false, 'pattern' => 'new', 'count' => 3, 'users' => 1, 'context' => ['memory_peak_mb' => 88, 'memory_limit' => '256M', 'time_limit' => '30']],
            ['key' => 'slow-request', 'type' => 'performance', 'level' => 'warning', 'class' => 'perf.slow_request', 'message' => 'Slow request: GET /admin/reports/sales took {ms} ms',
                'route' => 'GET /admin/reports/sales', 'action' => 'App\\Http\\Controllers\\Admin\\ReportController@sales', 'handled' => null, 'pattern' => 'steady', 'count' => 44, 'users' => 6],
            ['key' => 'slow-query', 'type' => 'performance', 'level' => 'warning', 'class' => 'perf.slow_query', 'message' => 'Slow query (1840 ms): select * from `orders` where `status` = ? and `created_at` > ? order by `total` desc',
                'file' => 'app/Repositories/OrderRepository.php', 'line' => 77, 'symbol' => 'OrderRepository::largestRecent', 'route' => 'GET /admin/orders', 'action' => 'App\\Http\\Controllers\\Admin\\OrderController@index',
                'handled' => null, 'pattern' => 'steady', 'count' => 52, 'users' => 4],
            ['key' => 'n-plus-one', 'type' => 'performance', 'level' => 'warning', 'class' => 'perf.n_plus_one', 'message' => 'N+1 query: ran 48 times in GET /products — select * from `brands` where `brands`.`id` = ? limit 1',
                'file' => 'resources/views/products/index.blade.php', 'line' => 23, 'symbol' => null, 'route' => 'GET /products', 'action' => 'App\\Http\\Controllers\\ProductController@index',
                'handled' => null, 'pattern' => 'steady', 'count' => 210, 'users' => 150],
        ];
    }

    /** @return array<string, int> template key → issue id */
    private function issues(): array
    {
        $ids    = [];
        $events = 0;

        foreach (array_merge($this->catalog(), $this->background()) as $t) {
            foreach ($this->timestamps($t['pattern'], $t['count']) as $n => $at) {
                $event = $this->event($t, $at, $n);
                $events += (int) $this->recorder->recordEvent($event, alert: false);
            }

            // The recorder keeps each application's issues apart by mixing its name in.
            $app = $t['app'] ?? 'shop';
            $row = DB::connection(config('telescope.storage.database.connection'))->table('telescope_lens_issues')
                ->whereIn('fingerprint', [sha1($app . "\n" . $this->fingerprint($t)), $this->fingerprint($t)])
                ->orderByRaw("case when environment = 'production' then 0 else 1 end")->first();
            if ($row) {
                $ids[$t['key']] = (int) $row->id;
            }
        }

        $this->log[] = count($ids) . ' issues from ' . $events . ' occurrences over 14 days';

        return $ids;
    }

    /**
     * The everyday noise of a real app, on top of the hand-written stories above: missing
     * records, failing jobs, third parties having a bad day. Some fixed, some ignored.
     */
    private function background(): array
    {
        $out = [];

        foreach (['Order', 'Product', 'Customer', 'Coupon', 'Shipment', 'Refund'] as $i => $model) {
            $out[] = ['key' => "missing-{$model}", 'type' => 'exception', 'class' => 'Illuminate\\Database\\Eloquent\\ModelNotFoundException',
                'message' => "No query results for model [App\\Models\\{$model}] {n}", 'file' => "app/Http/Controllers/{$model}Controller.php", 'line' => 30 + $i,
                'symbol' => "{$model}Controller::show", 'route' => 'GET /' . strtolower($model) . 's/{id}', 'action' => "App\\Http\\Controllers\\{$model}Controller@show",
                'handled' => true, 'pattern' => $i % 3 === 0 ? 'old' : 'steady', 'count' => 6 + $i * 4, 'users' => 3 + $i * 2, 'state' => $i % 3 === 0 ? 'resolved' : null];
        }

        $jobs = [
            ['SyncCustomerToCrm', 'HubSpot answered 429 Too Many Requests', 'app/Jobs/SyncCustomerToCrm.php', 'GuzzleHttp\\Exception\\ClientException'],
            ['ResizeProductImage', 'Unable to read image from path (s3://shop-media/raw/{n}.heic)', 'app/Jobs/ResizeProductImage.php', 'Intervention\\Image\\Exceptions\\DecoderException'],
            ['PushOrderToErp', 'ERP rejected order #{n}: unknown VAT code "EU-OSS"', 'app/Jobs/PushOrderToErp.php', 'App\\Exceptions\\ErpRejected'],
            ['SendSmsReceipt', 'Twilio: The \'To\' number +4479{n} is not a valid phone number', 'app/Jobs/SendSmsReceipt.php', 'Twilio\\Exceptions\\RestException'],
            ['RefreshExchangeRates', 'ECB feed returned an empty document', 'app/Jobs/RefreshExchangeRates.php', 'UnexpectedValueException'],
            ['RebuildSearchIndex', 'Algolia: Record at the position 0 objectID={n} is too big size=21000/10000 bytes', 'app/Jobs/RebuildSearchIndex.php', 'Algolia\\AlgoliaSearch\\Exceptions\\BadRequestException'],
            ['ExpireAbandonedCarts', 'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded', 'app/Jobs/ExpireAbandonedCarts.php', 'Illuminate\\Database\\QueryException'],
            ['GenerateSitemap', 'file_put_contents(/var/www/public/sitemap.xml): Failed to open stream: Permission denied', 'app/Jobs/GenerateSitemap.php', 'ErrorException'],
        ];
        foreach ($jobs as $i => [$job, $message, $file, $class]) {
            $out[] = ['key' => "job-{$job}", 'type' => 'exception', 'class' => $class, 'message' => $message, 'file' => $file, 'line' => 40 + $i * 3,
                'symbol' => "{$job}::handle", 'job' => $job, 'handled' => false, 'pattern' => ['steady', 'old', 'rising', 'new'][$i % 4],
                'count' => 5 + $i * 3, 'users' => 0, 'app' => $i % 3 === 2 ? 'billing' : 'shop',
                'state' => [1 => 'resolved', 4 => 'ignored', 6 => 'resolved'][$i] ?? null];
        }

        $logs = [
            ['warning', 'Feature flag service slow to answer (1.8 s), using cached flags'],
            ['error', 'Payment webhook arrived for unknown intent pi_{n}'],
            ['critical', 'Disk usage on /var/www at 94%'],
            ['error', 'Could not release stock reservation #{n}: already released'],
            ['warning', 'Mail queue has {n} messages waiting'],
            ['error', 'Address lookup failed for postcode, falling back to manual entry'],
        ];
        foreach ($logs as $i => [$level, $message]) {
            $out[] = ['key' => "log-{$i}", 'type' => 'log', 'level' => $level, 'class' => "log.{$level}", 'message' => $message,
                'file' => 'app/Support/Health.php', 'line' => 20 + $i * 7, 'symbol' => 'Health::report', 'command' => 'health:check',
                'handled' => true, 'pattern' => $i % 2 ? 'steady' : 'old', 'count' => 4 + $i * 5, 'users' => 0,
                'state' => [0 => 'ignored', 4 => 'ignored', 2 => 'resolved'][$i] ?? null];
        }

        $routes = [['GET /search', 'SearchController@index'], ['GET /admin/customers', 'Admin\\CustomerController@index'], ['GET /api/v1/orders', 'Api\\OrderController@index'],
            ['POST /cart/items', 'CartController@add'], ['GET /account/orders', 'AccountController@orders'], ['GET /admin/dashboard', 'Admin\\DashboardController@index']];
        foreach ($routes as $i => [$route, $action]) {
            $out[] = ['key' => "perf-{$i}", 'type' => 'performance', 'level' => 'warning', 'class' => $i % 2 ? 'perf.n_plus_one' : 'perf.slow_request',
                'message' => $i % 2 ? "N+1 query: ran 25 times in {$route} — select * from `variants` where `product_id` = ?" : "Slow request: {$route} took {ms} ms",
                'route' => $route, 'action' => "App\\Http\\Controllers\\{$action}", 'handled' => null, 'pattern' => 'steady',
                'count' => 8 + $i * 6, 'users' => 4 + $i * 3, 'environment' => $i === 5 ? 'staging' : null, 'state' => $i === 3 ? 'resolved' : null];
        }

        return $out;
    }

    /** @return list<Carbon> */
    private function timestamps(string $pattern, int $count): array
    {
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $hoursAgo = match ($pattern) {
                'new'    => mt_rand(0, 20),
                'old'    => mt_rand(4 * 24, 13 * 24),
                'rising' => (int) (13 * 24 * (mt_rand() / mt_getrandmax()) ** 2.5),
                'spike'  => $i < $count * 0.7 ? mt_rand(1, 5) : mt_rand(6, 13 * 24),
                default  => mt_rand(0, 13 * 24),
            };
            $out[] = now()->subHours($hoursAgo)->subMinutes(mt_rand(0, 59))->subSeconds(mt_rand(0, 59));
        }
        usort($out, fn ($a, $b) => $a <=> $b);

        return $out;
    }

    private function event(array $t, Carbon $at, int $n): array
    {
        // Most problems are production's; a few also show up on staging.
        $env   = $t['environment'] ?? (in_array($t['key'], ['payment-timeout', 'null-address', 'type-error'], true) && mt_rand(1, 7) === 1 ? 'staging' : 'production');
        $users = (int) $t['users'];
        $user  = $users > 0 ? (mt_rand(1, 4) === 1 ? 'guest:' . substr(sha1('ip' . mt_rand(1, $users)), 0, 16) : (string) mt_rand(1000, 1000 + $users)) : null;
        $route = $t['route'] ?? null;
        [$method, $uri] = $route ? explode(' ', $route, 2) : [null, null];
        $uri   = $uri ? preg_replace('/\{[a-z]+\}/', (string) mt_rand(100, 999), $uri) : null;
        $ms    = mt_rand(3100, 9800);

        $tags = [
            'runtime' => $route ? 'http' : (isset($t['job']) ? 'queue' : 'cli'),
            'browser' => $route ? ['Chrome', 'Chrome', 'Chrome', 'Safari', 'Firefox', 'Edge'][mt_rand(0, 5)] : null,
            'os'      => $route ? ['macOS', 'Windows', 'Windows', 'iOS', 'Android', 'Linux'][mt_rand(0, 5)] : null,
            'server'  => 'web-' . mt_rand(1, 3),
            'php'     => '8.3',
            'laravel' => '12.56',
            'method'  => $method,
            'route'   => $route ? explode(' ', $route, 2)[1] : null,
            'status'  => $route ? ($t['type'] === 'performance' ? '200' : ($t['handled'] ? '404' : '500')) : null,
            'job'     => $t['job'] ?? null,
            'command' => $t['command'] ?? null,
            'level'   => $t['level'] ?? 'error',
            'handled' => $t['handled'] === null ? null : ($t['handled'] ? 'yes' : 'no'),
        ];
        foreach (($t['tags'] ?? []) as $key => $value) {
            $tags[$key] = is_array($value) ? $value[mt_rand(0, count($value) - 1)] : $value;
        }

        $file = $t['file'] ?? null;

        return [
            'id'           => (string) Str::uuid(),
            'type'         => $t['type'],
            'level'        => $t['level'] ?? 'error',
            'handled'      => $t['handled'],
            'class'        => $t['class'],
            'message'      => str_replace(['{n}', '{ms}'], [(string) mt_rand(1000, 99999), (string) $ms], $t['message']),
            'fingerprint'  => $this->fingerprint($t),
            'frames'       => $file ? $this->frames($t) : [],
            'file'         => $file,
            'line'         => $t['line'] ?? null,
            'line_preview' => $file ? $this->preview($t) : [],
            'chain'        => $t['chain'] ?? [],
            'context'      => $t['context'] ?? ($t['type'] === 'performance' ? ['duration_ms' => $ms, 'queries' => mt_rand(8, 60)] : null),
            'app'          => $t['app'] ?? 'shop',
            'environment'  => $env,
            'release'      => $this->releaseAt($at),
            'occurred_at'  => $at->toDateTimeString(),
            'culprit'      => $route ?? (isset($t['job']) ? 'App\\Jobs\\' . $t['job'] : ($t['command'] ?? null)),
            'request'      => $route ? ['method' => $method, 'uri' => $uri, 'status' => (int) $tags['status'], 'action' => $t['action'] ?? null,
                'user_agent' => 'Mozilla/5.0 (' . $tags['os'] . ') ' . $tags['browser']] : null,
            'hostname'     => $tags['server'],
            'user_key'     => $user,
            'entry_uuid'   => null,
            'batch_id'     => null,
            'tags'         => array_filter($tags, fn ($v) => $v !== null && $v !== ''),
            'breadcrumbs'  => $this->breadcrumbs($t, $at),
        ];
    }

    private function fingerprint(array $t): string
    {
        return sha1('demo-seed:' . $t['key']);
    }

    private function frames(array $t): array
    {
        return [
            ['file' => $t['file'], 'line' => $t['line'], 'in_app' => ! str_starts_with($t['file'], 'vendor/'), 'symbol' => $t['symbol'] ?? null],
            ['file' => 'app/Http/Controllers/Controller.php', 'line' => 14, 'in_app' => true, 'symbol' => 'Controller::callAction'],
            ['file' => 'vendor/laravel/framework/src/Illuminate/Routing/ControllerDispatcher.php', 'line' => 46, 'in_app' => false, 'symbol' => 'ControllerDispatcher::dispatch'],
            ['file' => 'vendor/laravel/framework/src/Illuminate/Routing/Route.php', 'line' => 265, 'in_app' => false, 'symbol' => 'Route::runController'],
            ['file' => 'vendor/laravel/framework/src/Illuminate/Pipeline/Pipeline.php', 'line' => 169, 'in_app' => false, 'symbol' => 'Pipeline::{closure}'],
            ['file' => 'public/index.php', 'line' => 17, 'in_app' => true, 'symbol' => null],
        ];
    }

    private function preview(array $t): array
    {
        $line = (int) ($t['line'] ?? 1);
        $code = [
            $line - 3 => '        $attempt = 0;',
            $line - 2 => '',
            $line - 1 => '        // ' . ($t['symbol'] ?? 'handler'),
            $line     => '        throw new \\' . ltrim($t['class'], '\\') . '(...);',
            $line + 1 => '    }',
            $line + 2 => '',
        ];

        return $code;
    }

    private function breadcrumbs(array $t, Carbon $at): array
    {
        $ms   = $at->getTimestampMs();
        $out  = [];
        $out[] = ['t' => $ms - 420, 'type' => 'request', 'message' => $t['route'] ?? ($t['job'] ?? $t['command'] ?? 'run')];
        $out[] = ['t' => $ms - 380, 'type' => 'query', 'message' => 'select * from `users` where `id` = ? limit 1'];
        $out[] = ['t' => $ms - 300, 'type' => 'cache', 'message' => 'cache hit: settings.v3'];
        if (str_contains($t['key'], 'payment')) {
            $out[] = ['t' => $ms - 220, 'type' => 'http', 'message' => 'POST https://api.stripe.com/v1/payment_intents'];
        }
        $out[] = ['t' => $ms - 120, 'type' => 'query', 'message' => 'select * from `orders` where `id` = ? limit 1'];
        $out[] = ['t' => $ms - 40, 'type' => 'log', 'message' => 'warning: retrying after a slow response'];

        return $out;
    }

    // ─── Work done on the issues ───────────────────────────────────────────

    private function workflowFor(array $ids): void
    {
        $team = ['maya@shop.test', 'omar@shop.test', 'lina@shop.test'];
        $done = [];

        foreach (['payment-timeout', 'deadlock', 'null-address', 'type-error'] as $i => $key) {
            if (isset($ids[$key])) {
                $this->workflow->assign($ids[$key], $team[$i % 3], 'seed');
                $done[] = 'assigned';
            }
        }

        $this->comment($ids, 'payment-timeout', 'maya@shop.test', 'Stripe status page shows degraded API latency in eu-west. Adding a retry with backoff.');
        $this->comment($ids, 'payment-timeout', 'omar@shop.test', 'Retry is in #482, deploying with v2.4.1.');
        $this->comment($ids, 'deadlock', 'lina@shop.test', 'Two checkouts reserving the same SKUs in a different order. Sorting the SKU ids before locking should fix it.');

        // Fixed and stayed fixed.
        if (isset($ids['mail-transport'])) {
            $this->issues->setStatus($ids['mail-transport'], 'resolved', 'omar@shop.test');
        }

        // Fixed, then came back.
        if (isset($ids['regressed'])) {
            $this->issues->setStatus($ids['regressed'], 'resolved', 'maya@shop.test');
            $t = collect($this->catalog())->firstWhere('key', 'regressed');
            foreach ([now()->subMinutes(50), now()->subMinutes(12)] as $n => $at) {
                $this->recorder->recordEvent($this->event($t, $at, $n), alert: false);
            }
        }

        // Known and accepted.
        if (isset($ids['webhook-signature'])) {
            $this->issues->setStatus($ids['webhook-signature'], 'ignored', 'lina@shop.test');
        }

        // Snoozed in each of the three ways.
        if (isset($ids['model-not-found'])) {
            $this->workflow->snooze($ids['model-not-found'], ['until' => now()->addDays(3)->toDateTimeString()], 'omar@shop.test');
        }
        if (isset($ids['error-log'])) {
            $this->workflow->snooze($ids['error-log'], ['occurrences' => 100], 'lina@shop.test');
        }
        if (isset($ids['slow-request'])) {
            $this->workflow->snooze($ids['slow-request'], ['users' => 25], 'maya@shop.test');
        }

        // Waiting for the next deploy.
        if (isset($ids['pdf-render'])) {
            $this->issues->setStatus($ids['pdf-render'], 'resolved', 'omar@shop.test', inNextRelease: true);
        }

        // Two halves of the same bug.
        if (isset($ids['duplicate-payment-1'], $ids['duplicate-payment-2'])) {
            $this->workflow->merge($ids['duplicate-payment-1'], [$ids['duplicate-payment-2']], 'maya@shop.test');
        }

        // The background noise: some fixed long ago, some accepted.
        foreach ($this->background() as $t) {
            if (isset($t['state'], $ids[$t['key']])) {
                $this->issues->setStatus($ids[$t['key']], $t['state'], ['maya@shop.test', 'omar@shop.test', 'lina@shop.test'][crc32($t['key']) % 3]);
            }
        }

        $this->log[] = 'issues assigned, commented, resolved, ignored, snoozed (3 ways), regressed and merged';
    }

    private function comment(array $ids, string $key, string $by, string $body): void
    {
        if (isset($ids[$key])) {
            $this->workflow->comment($ids[$key], $body, $by);
        }
    }

    // ─── Performance ───────────────────────────────────────────────────────

    private function performance($db): void
    {
        // route => [requests per hour at peak, typical ms, spread, error %, queries per request]
        $routes = [
            'GET /'                       => [900, 45, 0.5, 0.05, 4],
            'GET /products'               => [700, 380, 0.6, 0.2, 52],
            'GET /products/{product}'     => [650, 90, 0.5, 0.1, 9],
            'GET /cart'                   => [300, 70, 0.5, 0.1, 6],
            'GET /cart/shipping'          => [160, 140, 0.6, 2.5, 11],
            'POST /cart/coupon'           => [60, 110, 0.5, 1.2, 7],
            'GET /checkout'               => [140, 160, 0.5, 0.3, 14],
            'POST /checkout'              => [90, 950, 0.9, 4.0, 22],
            'GET /invoices/{invoice}'     => [80, 120, 0.5, 1.5, 8],
            'GET /account'                => [120, 85, 0.4, 0.1, 5],
            'GET /admin/orders'           => [25, 1700, 0.5, 0.5, 30],
            'GET /admin/reports/sales'    => [8, 3900, 0.4, 1.0, 140],
            'POST /api/v1/refunds'        => [15, 260, 0.6, 3.0, 12],
            'POST /webhooks/stripe'       => [70, 60, 0.4, 0.8, 5],
            'GET /health'                 => [60, 8, 0.3, 0.0, 1],
        ];

        $rows   = 0;
        $bounds = PerformanceRecorder::BUCKETS;

        foreach ($routes as $route => [$peak, $typical, $spread, $errorPct, $queries]) {
            [$method, $uri] = explode(' ', $route, 2);
            for ($h = 7 * 24 - 1; $h >= 0; $h--) {
                $hour  = now()->startOfHour()->subHours($h);
                $daily = 0.25 + 0.75 * max(0, sin(M_PI * (($hour->hour - 6) / 18)));   // quiet at night
                $slowdown = ($route === 'POST /checkout' && $h <= 5) ? 2.6 : 1.0;          // today's incident
                $count = max(1, (int) round($peak * $daily * (0.85 + mt_rand(0, 30) / 100)));

                $hist = array_fill(0, 16, 0);
                $total = 0;
                $max = 0;
                for ($i = 0; $i < $count; $i++) {
                    $ms = (int) round($typical * $slowdown * exp($spread * $this->gauss()));
                    $total += $ms;
                    $max = max($max, $ms);
                    $b = 15;
                    foreach ($bounds as $k => $bound) {
                        if ($ms <= $bound) {
                            $b = $k;
                            break;
                        }
                    }
                    $hist[$b]++;
                }

                $errors = (int) round($count * ($errorPct * ($slowdown > 1 ? 4 : 1)) / 100 * (0.5 + mt_rand(0, 100) / 100));
                $row = [
                    'app' => '', 'environment' => 'production', 'method' => $method, 'route' => $uri,
                    'bucket' => $hour->toDateTimeString(), 'count' => $count, 'errors' => $errors,
                    'total_ms' => $total, 'max_ms' => $max, 'queries' => $count * $queries,
                ];
                foreach ($hist as $k => $v) {
                    $row['h' . $k] = $v;
                }
                $db->table('telescope_lens_perf')->insertOrIgnore($row);
                $rows++;
            }
        }

        $this->log[] = count($routes) . ' routes with 7 days of hourly timings (' . $rows . ' rows)';
    }

    private function gauss(): float
    {
        $u = max(1e-9, mt_rand() / mt_getrandmax());
        $v = mt_rand() / mt_getrandmax();

        return sqrt(-2 * log($u)) * cos(2 * M_PI * $v);
    }

    // ─── Scheduled tasks ───────────────────────────────────────────────────

    private function scheduledTasks($db): void
    {
        $tasks = [
            ['artisan inventory:sync', '*/15 * * * *', 'ok', 15, 42000, 0.04],
            ['artisan reports:daily', '0 6 * * *', 'ok', 1440, 185000, 0.0],
            ['App\\Jobs\\PruneCarts', '0 * * * *', 'ok', 60, 3100, 0.0],
            ['artisan feeds:import', '*/30 * * * *', 'failing', 30, 9000, 0.25],
            ['artisan backup:run', '30 2 * * *', 'missed', 1440, 640000, 0.0],
            ['artisan horizon:snapshot', '*/5 * * * *', 'ok', 5, 380, 0.0],
        ];

        foreach ($tasks as [$label, $cron, $state, $every, $typical, $failRate]) {
            $key  = sha1($cron . "\n" . $label);
            $runs = [];
            $n    = min(50, (int) floor(3 * 24 * 60 / $every));
            for ($i = $n; $i >= 1; $i--) {
                if ($state === 'missed' && $i <= 1) {
                    continue;   // the last one never happened
                }
                $at     = now()->subMinutes($i * $every + mt_rand(0, 2));
                $failed = ($state === 'failing' && $i <= 3) || (mt_rand() / mt_getrandmax() < $failRate);
                $runs[] = [
                    'task_key' => $key, 'started_at' => $at->toDateTimeString(),
                    'duration_ms' => (int) round($typical * (0.7 + mt_rand(0, 60) / 100)),
                    'status' => $failed ? 'failed' : 'ok',
                    'error' => $failed ? 'RuntimeException: Feed provider returned HTTP 503' : null,
                ];
            }
            foreach (array_chunk($runs, 50) as $chunk) {
                $db->table('telescope_lens_cron_runs')->insert($chunk);
            }

            $last  = end($runs);
            $fails = 0;
            foreach (array_reverse($runs) as $r) {
                if ($r['status'] !== 'failed') {
                    break;
                }
                $fails++;
            }
            $db->table('telescope_lens_cron')->insertOrIgnore([
                'task_key' => $key, 'label' => $label, 'expression' => $cron, 'timezone' => null,
                'last_started_at' => $last['started_at'], 'last_finished_at' => $last['started_at'],
                'last_duration_ms' => $last['duration_ms'], 'last_status' => $last['status'], 'last_exit_code' => $last['status'] === 'ok' ? 0 : 1,
                'last_error' => $last['error'], 'runs' => count($runs) + 300, 'failures_in_row' => $fails,
                'state' => $state, 'state_changed_at' => now()->subMinutes($state === 'ok' ? 3000 : 70)->toDateTimeString(),
                'seen_in_schedule_at' => now()->toDateTimeString(),
            ]);
        }

        $this->log[] = count($tasks) . ' scheduled tasks (ok, failing, did not run) with run history';
    }
}
