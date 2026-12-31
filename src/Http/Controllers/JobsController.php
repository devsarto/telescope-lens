<?php

namespace DevSarto\TelescopeLens\Http\Controllers;

use DevSarto\TelescopeLens\Http\Concerns\ReadsQueryParameters;
use DevSarto\TelescopeLens\Services\Performance\JobRollup;
use DevSarto\TelescopeLens\Services\Performance\JobRuns;
use DevSarto\TelescopeLens\Services\Performance\JobsReport;
use DevSarto\TelescopeLens\Services\Performance\Period;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** The Jobs page: queued jobs' attempts, failures, run times and queue waits, per job. */
class JobsController extends Controller
{
    use ReadsQueryParameters;

    public function index(Request $request, JobsReport $report): JsonResponse
    {
        $hours    = $this->whole($request, 'hours', 24, 1, Period::MAX_HOURS);
        $overview = $report->overview($hours, $this->text($request, 'sort', 'attention'), $this->filter($request, 'environment'));

        return response()->json([
            'enabled' => JobRollup::enabled(),
            'hours'   => $hours,
            'jobs'    => $overview['jobs'],
            'summary' => $overview['summary'],
        ]);
    }

    /**
     * The runs behind one job's numbers: each attempt of its latest jobs, newest first.
     * `outcome=failed` lists the jobs that failed for good instead of the latest ones.
     */
    public function runs(Request $request, JobRuns $runs): JsonResponse
    {
        $name = $this->text($request, 'name');
        if ($name === '' || mb_strlen($name) > 255) {
            return response()->json(['error' => 'Give the job\'s class, as the Jobs tab lists it.'], 422);
        }
        $hours  = $this->whole($request, 'hours', 24, 1, Period::MAX_HOURS);
        $failed = $this->text($request, 'outcome') === 'failed';

        return response()->json(['name' => $name, 'hours' => $hours, 'outcome' => $failed ? 'failed' : null] + $runs->find(
            $name, $hours, $this->whole($request, 'limit', 30, 1, 100),
            $this->filter($request, 'connection'), $this->filter($request, 'queue'), $failed,
        ));
    }
}
