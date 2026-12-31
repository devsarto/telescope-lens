<?php

namespace DevSarto\TelescopeLens\Http\Controllers;

use DevSarto\TelescopeLens\Http\Concerns\ReadsQueryParameters;
use DevSarto\TelescopeLens\Services\Alerts\AlertHistory;
use DevSarto\TelescopeLens\Services\Issues\ReleaseTracker;
use DevSarto\TelescopeLens\Services\OverviewReport;
use DevSarto\TelescopeLens\Services\Performance\PerformanceRecorder;
use DevSarto\TelescopeLens\Services\Performance\Period;
use DevSarto\TelescopeLens\Services\Performance\WorkReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** The read-only pages: Overview, Releases, Outbound HTTP, Queries and Alerts. */
class PagesController extends Controller
{
    use ReadsQueryParameters;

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
        $version = $this->text($request, 'version');
        if ($version === '' || mb_strlen($version) > 100) {
            return response()->json(['error' => 'Give the release\'s version, as the Releases tab lists it.'], 422);
        }

        return response()->json($releases->issues($this->text($request, 'app'), $this->text($request, 'environment'), $version));
    }

    public function http(Request $request, WorkReport $report): JsonResponse
    {
        $hours = $this->hours($request);

        return response()->json(['enabled' => PerformanceRecorder::enabled(), 'hours' => $hours]
            + $report->hosts($hours, $this->text($request, 'sort', 'failed'), $this->filter($request, 'environment')));
    }

    public function queries(Request $request, WorkReport $report): JsonResponse
    {
        $hours = $this->hours($request);

        return response()->json(['enabled' => PerformanceRecorder::enabled(), 'hours' => $hours]
            + $report->queries($hours, $this->text($request, 'sort', 'total_ms'), $this->filter($request, 'environment'), 100, $this->text($request, 'dir') === 'asc'));
    }

    public function alerts(Request $request, AlertHistory $history): JsonResponse
    {
        $hours     = $this->whole($request, 'hours', 168, 1, 24 * 90);
        $delivered = match ($this->text($request, 'delivered')) {
            '1', 'true'  => true,
            '0', 'false' => false,
            default      => null,
        };

        return response()->json(['hours' => $hours, 'enabled' => (bool) config('telescope-lens.alerts.enabled', true)]
            + $history->recent($hours, $this->filter($request, 'channel'), $delivered));
    }

    private function hours(Request $request): int
    {
        return $this->whole($request, 'hours', 24, 1, Period::MAX_HOURS);
    }
}
