<?php

namespace DevSarto\TelescopeLens\Http\Controllers;

use DevSarto\TelescopeLens\Http\Concerns\EnforcesRateLimit;
use DevSarto\TelescopeLens\Services\Issues\IssueAnalysisService;
use DevSarto\TelescopeLens\Services\Issues\FailingTestWriter;
use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use DevSarto\TelescopeLens\Services\Issues\IssueRepository;
use DevSarto\TelescopeLens\Services\Issues\IssueWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Schema;

class IssueController extends Controller
{
    use EnforcesRateLimit;

    public function __construct(
        private readonly IssueRepository      $issues,
        private readonly IssueAnalysisService $analysis,
        private readonly IssueWorkflow        $workflow,
        private readonly FailingTestWriter    $failingTests,
    ) {}

    /** Paginated issue list with per-status counts and a 24-hour trend per issue. */
    public function index(Request $request): JsonResponse
    {
        try {
            return response()->json($this->issues->list($this->listFilters($request) + [
                'status'   => (string) $request->query('status', IssueRecorder::STATUS_UNRESOLVED),
                'sort'     => (string) $request->query('sort', 'last_seen'),
                'page'     => (int) $request->query('page', 1),
                'per_page' => (int) $request->query('per_page', 25),
            ]));
        } catch (\Illuminate\Database\QueryException $e) {
            // Only look at the schema once something has gone wrong, not on every request.
            if (! Schema::connection($this->issues->connectionName())->hasTable('telescope_lens_issues')) {
                return response()->json([
                    'error' => 'The issue tables do not exist yet. Run: php artisan migrate',
                ], 503);
            }

            throw $e;
        }
    }

    /** The last 24 hours at a glance, for the panel shown before an issue is picked. */
    public function overview(Request $request): JsonResponse
    {
        return response()->json($this->issues->overview($this->listFilters($request)));
    }

    /**
     * What narrows the list besides its status tab. The overview takes the same ones, so
     * its numbers always describe the list next to it.
     *
     * @return array<string, string>
     */
    private function listFilters(Request $request): array
    {
        $filters = [];
        foreach (['q', 'environment', 'app', 'level', 'type', 'assignee', 'handled', 'tag'] as $key) {
            $filters[$key] = (string) $request->query($key, '');
        }

        return $filters;
    }

    public function show(int $id): JsonResponse
    {
        $issue = $this->issues->find($id);

        return $issue === null
            ? response()->json(['error' => 'Issue not found'], 404)
            : response()->json($issue + [
                'trackers' => app(\DevSarto\TelescopeLens\Services\Integrations\TicketCreator::class)->available(),
                'activity' => $this->workflow->activity($id),
                'merged'   => $this->workflow->mergedFingerprints($id),
            ]);
    }

    /** Releases seen, with the issues each one introduced and the ones still open in it. */
    public function releases(\DevSarto\TelescopeLens\Services\Issues\ReleaseTracker $releases): JsonResponse
    {
        return response()->json(['releases' => $releases->list()]);
    }

    /** Per-route performance over the last N hours, and the scheduled tasks. */
    public function performance(Request $request, \DevSarto\TelescopeLens\Services\Performance\PerformanceReport $report, \DevSarto\TelescopeLens\Services\Performance\CronMonitor $cron): JsonResponse
    {
        $hours    = max(1, min((int) $request->query('hours', 24), 720));
        $overview = $report->overview($hours, (string) $request->query('sort', 'p95'), $request->query('environment') ?: null, $request->query('app'));

        return response()->json([
            'enabled' => \DevSarto\TelescopeLens\Services\Performance\PerformanceRecorder::enabled(),
            'hours'   => $hours,
            'routes'  => $overview['routes'],
            'summary' => $overview['summary'],
            'cron'    => $cron->all(),
        ]);
    }

    /** Requests and response time over time, for all routes or one. */
    public function performanceSeries(Request $request, \DevSarto\TelescopeLens\Services\Performance\PerformanceReport $report): JsonResponse
    {
        return response()->json($report->series(
            (int) $request->query('hours', 24),
            $request->query('method') ?: null,
            $request->query('route') ?: null,
            $request->query('environment') ?: null,
            $request->query('app'),
        ));
    }

    /** The requests behind one route's numbers: slowest, latest or failed. */
    public function performanceRequests(Request $request, \DevSarto\TelescopeLens\Services\Performance\RouteRequests $requests): JsonResponse
    {
        $method = strtoupper((string) $request->query('method', ''));
        $route  = (string) $request->query('route', '');
        if (! preg_match('/^[A-Z]{3,7}$/', $method) || $route === '' || mb_strlen($route) > 255) {
            return response()->json(['error' => 'Give the route\'s method and pattern, as the Performance tab lists them.'], 422);
        }

        $hours = max(1, min((int) $request->query('hours', 24), 720));
        $order = (string) $request->query('order', 'slowest');

        return response()->json([
            'method' => $method,
            'route'  => $route,
            'hours'  => $hours,
            'order'  => in_array($order, \DevSarto\TelescopeLens\Services\Performance\RouteRequests::ORDERS, true) ? $order : 'slowest',
        ] + $requests->find($method, $route, $hours, $order, (int) $request->query('limit', 20)));
    }

    /** Monitor mode: the applications reporting here and whether they are alive. */
    public function apps(\DevSarto\TelescopeLens\Services\Monitor\AppMonitor $monitor): JsonResponse
    {
        return response()->json([
            'mode' => \DevSarto\TelescopeLens\TelescopeLens::mode(),
            'apps' => array_map(fn ($a) => [
                'app'               => $a->app,
                'environment'       => $a->environment,
                'state'             => $a->state,
                'state_changed_at'  => $this->issues->iso($a->state_changed_at),
                'last_heartbeat_at' => $this->issues->iso($a->last_heartbeat_at),
                'last_event_at'     => $this->issues->iso($a->last_event_at),
                'release'           => $a->release,
                'url'               => $a->url,
                'last_check_at'     => $this->issues->iso($a->last_check_at),
                'last_check_ok'     => $a->last_check_ok === null ? null : (bool) $a->last_check_ok,
                'last_check_ms'     => $a->last_check_ms === null ? null : (int) $a->last_check_ms,
                'last_check_error'  => $a->last_check_error,
            ], $monitor->apps()),
        ]);
    }

    /** Body: {"assignee": "jane@example.com"} — null or empty to unassign. */
    public function assign(Request $request, int $id): JsonResponse
    {
        return $this->workflow->assign($id, $request->input('assignee'), $this->actor($request))
            ? $this->show($id)
            : response()->json(['error' => 'Issue not found'], 404);
    }

    /** Body: {"body": "…"}. */
    public function comment(Request $request, int $id): JsonResponse
    {
        $comment = $this->workflow->comment($id, (string) $request->input('body', ''), $this->actor($request));

        return $comment === null
            ? response()->json(['error' => 'Write a comment for an issue that exists.'], 422)
            : response()->json($comment, 201);
    }

    /** Body: any of {"until": "2026-01-31", "occurrences": 100, "users": 10}. */
    public function snooze(Request $request, int $id): JsonResponse
    {
        $conditions = $request->only(['until', 'occurrences', 'users']);
        if (array_filter($conditions) === []) {
            return response()->json(['error' => 'Give at least one of: until, occurrences, users.'], 422);
        }

        try {
            $found = $this->workflow->snooze($id, $conditions, $this->actor($request));
        } catch (\Throwable) {
            return response()->json(['error' => '"until" is not a date.'], 422);
        }

        return $found ? $this->show($id) : response()->json(['error' => 'Issue not found'], 404);
    }

    /** Body: {"ids": [4, 9]} — the issues to fold into this one. */
    public function merge(Request $request, int $id): JsonResponse
    {
        $merged = $this->workflow->merge($id, array_slice((array) $request->input('ids', []), 0, 50), $this->actor($request));

        return $merged === 0
            ? response()->json(['error' => 'Nothing was merged. Issues must exist and share an environment and application.'], 422)
            : response()->json(['merged' => $merged] + (array) $this->issues->find($id));
    }

    /** Body: {"target": "github" | "jira"}. Opens a ticket and links it to the issue. */
    public function ticket(Request $request, int $id, \DevSarto\TelescopeLens\Services\Integrations\TicketCreator $tickets): JsonResponse
    {
        $target = (string) $request->input('target', '');
        if (! in_array($target, $tickets->available(), true)) {
            return response()->json(['error' => 'target must be one of the configured trackers: ' . (implode(', ', $tickets->available()) ?: 'none is configured')], 422);
        }

        try {
            $url = $tickets->create($id, $target, $this->actor($request));
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getMessage() === 'Issue not found.' ? 404 : 502);
        }

        return response()->json(['url' => $url], 201);
    }

    /** Body: {"fingerprint": "…"}. */
    public function unmerge(Request $request, int $id): JsonResponse
    {
        return $this->workflow->unmerge($id, (string) $request->input('fingerprint', ''), $this->actor($request))
            ? $this->show($id)
            : response()->json(['error' => 'That fingerprint is not merged into this issue.'], 404);
    }

    /** Resolve, ignore or reopen. Body: {"status": "resolved" | "ignored" | "unresolved"}. */
    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $status = (string) $request->input('status', '');
        if (! in_array($status, IssueRecorder::STATUSES, true)) {
            return response()->json([
                'error' => 'status must be one of: ' . implode(', ', IssueRecorder::STATUSES),
            ], 422);
        }

        $issue = $this->issues->setStatus($id, $status, $this->actor($request), $request->boolean('in_next_release'));

        return $issue === null
            ? response()->json(['error' => 'Issue not found'], 404)
            : response()->json($issue);
    }

    /** Body: {"ids": [1, 2, 3], "action": "resolved" | "ignored" | "unresolved" | "delete"}. */
    public function bulk(Request $request): JsonResponse
    {
        $action = (string) $request->input('action', '');
        $ids    = array_slice((array) $request->input('ids', []), 0, 500);

        if (! in_array($action, [...IssueRecorder::STATUSES, 'delete'], true)) {
            return response()->json([
                'error' => 'action must be one of: ' . implode(', ', [...IssueRecorder::STATUSES, 'delete']),
            ], 422);
        }

        return response()->json([
            'affected' => $this->issues->bulk($ids, $action, $this->actor($request)),
            'counts'   => $this->issues->counts(),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        return $this->issues->delete([$id]) === 0
            ? response()->json(['error' => 'Issue not found'], 404)
            : response()->json(['deleted' => true, 'counts' => $this->issues->counts()]);
    }

    private function actor(Request $request): string
    {
        $user = $request->user();

        return (string) ($user?->email ?? $user?->name ?? ($user ? 'user:' . $user->getAuthIdentifier() : 'dashboard'));
    }

    /** A Pest test that replays the issue and fails while its exception is reported. Read-only. */
    public function failingTest(int $id): JsonResponse
    {
        $source = $this->failingTests->write($id);

        return $source === null
            ? response()->json(['error' => 'Issue not found'], 404)
            : response()->json(['source' => $source]);
    }

    /** AI root-cause analysis. Stored on the issue; pass refresh=1 to regenerate. */
    public function analyse(Request $request, int $id): JsonResponse
    {
        if ($limited = $this->enforceRateLimit($request, 'ai_explain')) {
            return $limited;
        }

        $result = $this->analysis->analyse($id, $request->boolean('refresh'));

        if (! $result['found']) {
            return response()->json(['error' => 'Issue not found'], 404);
        }

        unset($result['found']);

        return response()->json($result);
    }
}
