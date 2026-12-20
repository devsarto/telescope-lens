<?php

namespace DevSarto\TelescopeLens\Http\Controllers;

use DevSarto\TelescopeLens\Services\Alerts\AlertHistory;
use DevSarto\TelescopeLens\Services\Issues\ReleaseTracker;
use DevSarto\TelescopeLens\Services\OverviewReport;
use DevSarto\TelescopeLens\Services\Performance\PerformanceRecorder;
use DevSarto\TelescopeLens\Services\Performance\WorkReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** The read-only pages: Overview, Releases, Outbound HTTP, Queries and Alerts. */
class PagesController extends Controller
{
    public function overview(Request $request, OverviewReport $report): JsonResponse
    {
        return response()->json($report->build($this->hours($request)));
    }

    /** The nav's counts: failing job classes and failed alert deliveries in the last 24 hours. */
    public function badges(OverviewReport $report): JsonResponse
    {
        return response()->json($report->badges());
    }

    public function releaseIssues(Request $request, ReleaseTracker $releases): JsonResponse
    {
        $version = (string) $request->query('version', '');
        if ($version === '' || mb_strlen($version) > 100) {
            return response()->json(['error' => 'Give the release\'s version, as the Releases tab lists it.'], 422);
        }

        return response()->json($releases->issues((string) $request->query('app', ''), (string) $request->query('environment', ''), $version));
    }

    public function http(Request $request, WorkReport $report): JsonResponse
    {
        $hours = $this->hours($request);

        return response()->json(['enabled' => PerformanceRecorder::enabled(), 'hours' => $hours]
            + $report->hosts($hours, (string) $request->query('sort', 'failed'), $request->query('environment') ?: null));
    }

    public function queries(Request $request, WorkReport $report): JsonResponse
    {
        $hours = $this->hours($request);

        return response()->json(['enabled' => PerformanceRecorder::enabled(), 'hours' => $hours]
            + $report->queries($hours, (string) $request->query('sort', 'total_ms'), $request->query('environment') ?: null));
    }

    public function alerts(Request $request, AlertHistory $history): JsonResponse
    {
        $hours     = max(1, min((int) $request->query('hours', 168), 24 * 90));
        $delivered = match ($request->query('delivered')) {
            '1', 'true'  => true,
            '0', 'false' => false,
            default      => null,
        };

        return response()->json(['hours' => $hours, 'enabled' => (bool) config('telescope-lens.alerts.enabled', true)]
            + $history->recent($hours, $request->query('channel') ?: null, $delivered));
    }

    private function hours(Request $request): int
    {
        return max(1, min((int) $request->query('hours', 24), 720));
    }
}
