<?php

namespace DevSarto\TelescopeLens\Services\Tracing;

use Laravel\Telescope\EntryUpdate;

/**
 * An update that records one attempt of a job that was released to be tried again.
 *
 * Telescope stamps every update with the batch it is stored in (`updated_batch_id`): the
 * job's link to its run, which Telescope's own job page follows. That link names the run that
 * finished the job, processed or failed; a released attempt's run is found by its tag (JobTag)
 * instead. So this update keeps only its attempt record and never moves the link: a job waiting
 * for its retry is not shown as done by a run that was not its last.
 */
final class AttemptUpdate extends EntryUpdate
{
    public function change(array $changes)
    {
        unset($changes['updated_batch_id']);

        return parent::change($changes);
    }
}
