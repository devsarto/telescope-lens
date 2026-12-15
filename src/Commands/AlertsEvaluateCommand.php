<?php

namespace DevSarto\TelescopeLens\Commands;

use DevSarto\TelescopeLens\Services\Alerts\AlertDispatcher;
use DevSarto\TelescopeLens\Services\Issues\IssueWorkflow;
use Illuminate\Console\Command;

class AlertsEvaluateCommand extends Command
{
    protected $signature = 'telescope-lens:alerts:evaluate';

    protected $description = 'Time-based work: escalation rules, expired snoozes, and scheduled tasks that did not run';

    public function handle(AlertDispatcher $dispatcher, IssueWorkflow $workflow): int
    {
        $woke = $workflow->wakeExpiredSnoozes();
        $sent = $dispatcher->evaluateScheduled();

        $missed = [];
        if (\DevSarto\TelescopeLens\Services\Performance\CronMonitor::enabled()) {
            $missed = app(\DevSarto\TelescopeLens\Services\Performance\CronMonitor::class)
                ->checkMissed(app(\Illuminate\Console\Scheduling\Schedule::class)->events());
        }

        $this->line("Snoozes ended: {$woke}. Escalation alerts queued: {$sent}. Scheduled tasks that did not run: " . (count($missed) ?: 'none') . '.');

        return self::SUCCESS;
    }
}
