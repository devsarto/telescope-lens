<?php

namespace DevSarto\TelescopeLens\Dtos;

/** A queued job's Telescope entry and which of its attempts a batch is the run of. */
final class JobRun
{
    public function __construct(
        /** The job's Telescope entry row (uuid, batch_id = where it was queued, content). */
        public readonly object $job,
        /** The attempt this batch ran; null for runs recorded before attempts were tagged. */
        public readonly ?int   $attempt,
    ) {}
}
