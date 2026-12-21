<?php

namespace DevSarto\TelescopeLens\Http\Controllers;

use DevSarto\TelescopeLens\Services\Performance\JobRollup;
use DevSarto\TelescopeLens\Services\Performance\JobRuns;
use DevSarto\TelescopeLens\Services\Performance\JobsReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** The Jobs page: queued jobs' attempts, failures, run times and queue waits, per job. */
class JobsController extends Controller
{
    public function index(Request $request, JobsReport $report): JsonResponse
    {
        $hours    = max(1, min((int) $request->query('hours', 24), 720));
        $overview = $report->overview($hours, (string) $request->query('sort', 'attention'), $request->query('environment') ?: null);

        return response()->json([
            'enabled' => JobRollup::enabled(),
            'hours'   => $hours,
            'jobs'    => $overview['jobs'],
            'summary' => $overview['summary'],
        ]);
    }

    /** The runs behind one job's numbers: each attempt of its latest jobs, newest first. */
    public function runs(Request $request, JobRuns $runs): JsonResponse
    {
        $name = (string) $request->query('name', '');
        if ($name === '' || mb_strlen($name) > 255) {
            return response()->json(['error' => 'Give the job\'s class, as the Jobs tab lists it.'], 422);
        }
        $hours = max(1, min((int) $request->query('hours', 24), 720));

        return response()->json(['name' => $name, 'hours' => $hours] + $runs->find(
            $name, $hours, (int) $request->query('limit', 30),
            $request->query('connection') ?: null, $request->query('queue') ?: null,
        ));
    }
}
