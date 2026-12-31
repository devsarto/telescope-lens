<?php

namespace DevSarto\TelescopeLens\Services;

use DevSarto\TelescopeLens\Services\Alerts\AlertHistory;
use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use DevSarto\TelescopeLens\Services\Issues\ReleaseTracker;
use DevSarto\TelescopeLens\Services\Performance\CronMonitor;
use DevSarto\TelescopeLens\Services\Performance\JobsReport;
use DevSarto\TelescopeLens\Services\Performance\PerformanceRecorder;
use DevSarto\TelescopeLens\Services\Performance\PerformanceReport;
use DevSarto\TelescopeLens\Services\Performance\Period;
use DevSarto\TelescopeLens\Services\Performance\WorkReport;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

/**
 * The Overview page: what needs attention in a period, from every other page's numbers, and
 * nothing that is fine. Each part reads its own tables and is left out when they are missing
 * (not migrated, or performance recording off), so one missing table never blanks the page.
 */
class OverviewReport
{
    use UsesTelescopeDatabase;

    /** Rows shown per kind of problem; the count says how many there are. */
    public const ROWS = 5;

    public function __construct(
        private readonly JobsReport        $jobs,
        private readonly PerformanceReport $routes,
        private readonly WorkReport        $work,
        private readonly CronMonitor       $cron,
        private readonly AlertHistory      $alerts,
        private readonly ReleaseTracker    $releases,
    ) {}

    /** @return array<string, mixed> */
    public function build(int $hours = 24): array
    {
        $hours = Period::hours($hours);
        $since = now()->subHours($hours)->toDateTimeString();
        $perf  = PerformanceRecorder::enabled();

        // Each rollup is read once, and every part that needs it is worked out from that read.
        $routes = $perf ? $this->part(fn () => $this->routes->overview($hours)) : null;
        $jobs   = $perf ? $this->part(fn () => $this->jobs->overview($hours, 'attention')) : null;

        $attention = array_filter([
            'new_issues'       => $this->part(fn () => $this->issues('first_seen_at', $since)),
            'regressed_issues' => $this->part(fn () => $this->issues('regressed_at', $since)),
            'failing_jobs'     => $jobs !== null ? $this->failingJobs($jobs['jobs']) : null,
            'scheduled_tasks'  => $this->part(fn () => $this->scheduledTasks()),
            'failing_routes'   => $routes !== null ? $this->failingRoutes($routes['routes']) : null,
            'slow_routes'      => $routes !== null ? $this->slowRoutes($routes['routes']) : null,
            'failing_hosts'    => $perf ? $this->part(fn () => $this->failingHosts($hours)) : null,
            'failed_alerts'    => $this->part(fn () => $this->failedAlerts($hours)),
        ], fn ($part) => $part !== null && $part['count'] > 0);

        return [
            'hours'       => $hours,
            'performance' => $perf,
            'attention'   => $attention,
            'release'     => $this->part(fn () => $this->releases->list(1)[0] ?? null),
            'health'      => $this->part(fn () => $this->health($hours, $routes['summary'] ?? null, $jobs['summary'] ?? null)),
        ];
    }

    /** The nav's counts, read on every page load and poll: one count each, no histograms. */
    public function badges(): array
    {
        return [
            'jobs'   => PerformanceRecorder::enabled() ? ($this->part(fn () => $this->jobs->failing(24)) ?? 0) : 0,
            'alerts' => $this->part(fn () => $this->alerts->failed(24)) ?? 0,
        ];
    }

    private function issues(string $column, string $since): array
    {
        $query = fn () => $this->telescopeQuery('telescope_lens_issues')
            ->where('status', IssueRecorder::STATUS_UNRESOLVED)->where($column, '>=', $since);

        return [
            'count' => $query()->count(),
            'rows'  => $query()->orderByDesc('occurrences')->limit(self::ROWS)
                ->get(['id', 'exception_class', 'message', 'level', 'occurrences', 'users_affected', 'first_seen_at', 'regressed_at', 'last_seen_at', 'culprit'])
                ->map(fn ($i) => [
                    'id'          => (int) $i->id,
                    'short_class' => class_basename(str_replace('\\', '/', (string) $i->exception_class)),
                    'message'     => mb_substr((string) $i->message, 0, 160),
                    'level'       => $i->level,
                    'culprit'     => $i->culprit,
                    'occurrences' => (int) $i->occurrences,
                    'users'       => (int) $i->users_affected,
                    'at'          => $this->iso($i->{$column}),
                ])->all(),
        ];
    }

    /** @param  list<array<string, mixed>>  $jobs  the Jobs page's rows, failing first */
    private function failingJobs(array $jobs): array
    {
        $failing = array_values(array_filter($jobs, fn ($j) => $j['failed'] > 0 || $j['timed_out'] > 0));

        return ['count' => count($failing), 'rows' => array_map(fn ($j) => array_intersect_key($j, array_flip(
            ['name', 'queue', 'connection', 'failed', 'timed_out', 'attempts', 'failure_rate', 'last_failed_at'],
        )), array_slice($failing, 0, self::ROWS))];
    }

    private function scheduledTasks(): array
    {
        $broken = array_values(array_filter($this->cron->all(), fn ($t) => in_array($t['state'], ['failing', 'missed'], true)));

        return ['count' => count($broken), 'rows' => array_map(fn ($t) => array_intersect_key($t, array_flip(
            ['label', 'expression', 'state', 'state_changed_at', 'last_error', 'failures_in_row'],
        )), array_slice($broken, 0, self::ROWS))];
    }

    /** @param  list<array<string, mixed>>  $routes  the Performance page's rows */
    private function failingRoutes(array $routes): array
    {
        $routes = array_values(array_filter($routes, fn ($r) => $r['error_rate'] > 0));
        usort($routes, fn ($a, $b) => [$b['error_rate'], $b['count']] <=> [$a['error_rate'], $a['count']]);

        return ['count' => count($routes), 'rows' => array_map(fn ($r) => array_intersect_key($r, array_flip(
            ['method', 'route', 'count', 'error_rate', 'p95'],
        )), array_slice($routes, 0, self::ROWS))];
    }

    /** Routes whose p95 is past the slow-request threshold that raises performance issues. */
    private function slowRoutes(array $routes): array
    {
        $threshold = (int) config('telescope-lens.performance.slow_request_ms', 3000);
        $routes    = $threshold > 0 ? array_values(array_filter($routes, fn ($r) => $r['p95'] >= $threshold)) : [];
        usort($routes, fn ($a, $b) => $b['p95'] <=> $a['p95']);

        return ['count' => count($routes), 'threshold_ms' => $threshold, 'rows' => array_map(fn ($r) => array_intersect_key($r, array_flip(
            ['method', 'route', 'count', 'p95', 'max_ms'],
        )), array_slice($routes, 0, self::ROWS))];
    }

    private function failingHosts(int $hours): array
    {
        $hosts = array_values(array_filter($this->work->hosts($hours, 'failed')['hosts'], fn ($h) => $h['failed'] > 0));

        return ['count' => count($hosts), 'rows' => array_map(fn ($h) => array_intersect_key($h, array_flip(
            ['host', 'calls', 'failed', 'failure_rate', 'last_failed_at'],
        )), array_slice($hosts, 0, self::ROWS))];
    }

    private function failedAlerts(int $hours): array
    {
        $failed = $this->alerts->recent($hours, null, false, self::ROWS);

        return ['count' => $failed['summary']['failed'], 'rows' => array_map(fn ($a) => array_intersect_key($a, array_flip(
            ['id', 'issue_id', 'headline', 'channel', 'type', 'error', 'sent_at'],
        )), $failed['sent'])];
    }

    /** The period's totals: the summaries of the Performance and Jobs pages, null when not recorded. */
    private function health(int $hours, ?array $requests, ?array $jobs): array
    {
        $events = $this->part(fn () => (int) $this->telescopeQuery('telescope_lens_issue_stats')
            ->where('bucket', '>=', Period::since($hours)->toDateTimeString())->sum('count'));

        return [
            'requests'       => $requests['count'] ?? null,
            'request_errors' => $requests['error_rate'] ?? null,
            'request_p95'    => $requests['p95'] ?? null,
            'job_attempts'   => $jobs['attempts'] ?? null,
            'job_failures'   => $jobs['failure_rate'] ?? null,
            'issue_events'   => $events,
            'open_issues'    => $this->part(fn () => $this->telescopeQuery('telescope_lens_issues')->where('status', IssueRecorder::STATUS_UNRESOLVED)->count()),
        ];
    }

    private function part(\Closure $read): mixed
    {
        try {
            return $read();
        } catch (\Throwable) {
            return null;   // a table not migrated yet, or a lost connection: this part only
        }
    }

    private function iso($value): ?string
    {
        return $value ? \Carbon\Carbon::parse($value, config('app.timezone'))->toIso8601String() : null;
    }
}
