<?php

namespace DevSarto\TelescopeLens;

use DevSarto\TelescopeLens\Services\Tracing\SpanRecorder;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * A timed section of application code, shown in the request's timeline in Explore with
 * the queries, HTTP calls and jobs that ran inside it.
 *
 *     $span = TelescopeLens::startSpan('stripe.charge', ['order' => $order->id]);
 *     ...
 *     $span->finish();
 *
 * When Telescope is not recording, a span measures nothing and records nothing.
 */
final class Span
{
    private bool $finished = false;

    /** @param  array<string, mixed>  $attributes */
    private function __construct(
        public readonly string $name,
        private array $attributes,
        private readonly int $startedNs,
        private readonly ?int $position,
        private readonly ?Carbon $startedAt,
    ) {}

    /** @param  array<string, mixed>  $attributes */
    public static function start(string $name, array $attributes = []): self
    {
        $recording = false;
        try {
            $recording = SpanRecorder::recording();
        } catch (Throwable) {
            // Telescope not booted: a span that records nothing.
        }

        return $recording
            ? new self($name, $attributes, hrtime(true), SpanRecorder::position(), now())
            : new self($name, $attributes, hrtime(true), null, null);
    }

    /** Add a value to show with the span, such as a row count or an id. */
    public function attribute(string $key, mixed $value): self
    {
        $this->attributes[$key] = $value;

        return $this;
    }

    /** Ends the span and records it. Only the first call counts. */
    public function finish(?Throwable $error = null): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;

        if ($this->position === null || $this->startedAt === null) {
            return;
        }

        try {
            SpanRecorder::recordSpan(array_filter([
                'name'       => $this->name,
                'duration'   => round((hrtime(true) - $this->startedNs) / 1e6, 2),
                'status'     => $error ? 'error' : 'ok',
                'exception'  => $error ? $error::class : null,
                'attributes' => $this->attributes ?: null,
            ], fn ($value) => $value !== null), $this->position, $this->startedAt);
        } catch (Throwable) {
            // Monitoring must never break the code it measures.
        }
    }

    public function isFinished(): bool
    {
        return $this->finished;
    }
}
