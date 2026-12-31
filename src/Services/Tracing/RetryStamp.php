<?php

namespace DevSarto\TelescopeLens\Services\Tracing;

use DevSarto\TelescopeLens\Support\JobContent;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Queue\Events\JobRetryRequested;
use Illuminate\Support\Carbon;
use Laravel\Telescope\Telescope;

/**
 * Stamps a failed job again when it is retried (`queue:retry`).
 *
 * A retry pushes the stored payload back as it was: the job keeps its Telescope entry and the
 * time it was first queued, and the queue counts its attempts from 1 again. Left alone, the
 * retry's first attempt would overwrite the record (and share the tag) of the job's first
 * attempt, and would seem to have waited since the original dispatch, days perhaps.
 *
 * So the payload's stamp (JobTracer::PAYLOAD_KEY) is renewed: queued now, with the number of
 * attempts the job has made already, which JobTracer adds to the queue's count. A job that
 * failed on its 3rd attempt and is retried runs its 4th.
 *
 * Laravel dispatches JobRetryRequested with the failed job's record and then pushes that same
 * record's payload, so the change made here is the payload that is queued. Horizon's own
 * Retry pushes the payload without that event, marked `retry_of`: JobTracer asks here for the
 * attempts made when such a job starts.
 */
final class RetryStamp
{
    use UsesTelescopeDatabase;

    public function apply(JobRetryRequested $event): void
    {
        $job     = $event->job;
        $payload = is_object($job) && is_string($job->payload ?? null) ? json_decode($job->payload, true) : null;
        $uuid    = is_array($payload) ? ($payload['telescope_uuid'] ?? null) : null;
        if (! is_string($uuid) || $uuid === '') {
            return;   // not a job Telescope recorded
        }

        $stamp = is_array($payload[JobTracer::PAYLOAD_KEY] ?? null) ? $payload[JobTracer::PAYLOAD_KEY] : [];
        $payload[JobTracer::PAYLOAD_KEY] = [
            'queued_at' => (float) Carbon::now()->format('U.u'),
            'attempts'  => max((int) ($stamp['attempts'] ?? 0), $this->attemptsMade($uuid)),
        ];

        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if (is_string($encoded)) {
            $job->payload = $encoded;
        }
    }

    /** The attempts the job's entry records so far; none when Telescope no longer holds it. */
    public function attemptsMade(string $uuid): int
    {
        $content = Telescope::withoutRecording(
            fn () => $this->telescopeQuery()->where('uuid', $uuid)->where('type', 'job')->value('content')
        );

        return JobContent::lastAttempt(json_decode((string) $content, true) ?: []);
    }
}
