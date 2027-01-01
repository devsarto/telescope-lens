<?php

namespace Lens\Laravel;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Log\Events\MessageLogged;
use Lens\Inbox;
use Lens\Message;
use Lens\Signals;
use Throwable;

/**
 * Keeps what happens between begin() and end(), and puts messages in the inbox. It does not know what
 * kind of work it is. An error outside any work is a message of its own, written at once.
 *
 * Work can run inside other work: a request dispatches a job that runs at once, and that job calls a command. What
 * happens belongs to the innermost one. The one around it goes on afterwards, with one step that says what ran.
 */
final class Recorder
{
    private const SDK = ['name' => 'lens-laravel', 'version' => '2.0.0-dev'];

    /** The environment variable that hands the trace to a command that is started as a program of its own. */
    public const TRACE = 'LENS_TRACE';

    /** @var list<Work> what is running, the innermost last. Empty: nothing is kept */
    private array $running = [];

    /** It failed a moment ago, and its error is still to come: Laravel reports an exception after it said that the work failed. */
    private ?Work $failed = null;

    public function __construct(private readonly Inbox $inbox, private readonly Errors $errors) {}

    /** Monitoring never becomes the application's problem. */
    public static function safely(Closure $work): void
    {
        Signals::later(static function () use ($work): void {
            try {
                $work();
            } catch (Throwable) {
            }
        });
    }

    /** @param array $about what is known of it: kind, name, trace. Without a usable trace it gets the one of the work around it */
    public function begin(array $about = [], ?float $startedAt = null): Work
    {
        $this->settle();
        $about['trace'] = self::isTrace($about['trace'] ?? null) ? $about['trace'] : $this->trace();

        return $this->running[] = new Work($about, $startedAt ?? microtime(true));
    }

    /**
     * From here on nothing is kept for it, so describing it afterwards is not recorded. Nor for what
     * began inside it and never ended.
     *
     * @return bool false when it was over already
     */
    public function end(Work $work): bool
    {
        $place = array_search($work, $this->running, true);
        if ($place === false) {
            return false;
        }
        array_splice($this->running, $place);

        return true;
    }

    /**
     * The end of a job, a command or a cron run, and its message.
     *
     * @param ?string $outcome null: what its errors say
     * @param bool $isReportedNext when it failed, Laravel reports its exception now. If not, the exception goes on to the
     *                             work around it, and with it the error
     */
    public function finish(Work $work, ?string $outcome, bool $isReportedNext = false): void
    {
        if (! $this->end($work)) {
            return;
        }
        $work->about += ['outcome' => $outcome, 'ms' => $outcome === 'skipped' ? 0 : (microtime(true) - $work->startedAt) * 1000];
        $around = $this->innermost();
        $around?->step($work->about['kind'], $work->about['name'] . ($outcome === 'failed' ? ' (failed)' : ''), $work->about['ms']);

        if ($outcome === 'failed' && ($isReportedNext || $around === null)) {
            $this->settle();
            $this->failed = $work;
        } else {
            $this->put($work->toArray());
        }
    }

    /** Writes what waited for its error. It has come, or it does not: the application does not report it, or there was none. */
    public function settle(): void
    {
        if ($this->failed !== null) {
            [$work, $this->failed] = [$this->failed, null];
            $this->put($work->toArray());
        }
    }

    /** The process ends in the middle of its work: exit(), a fatal error, a job that took too long. Requests writes its own. */
    public function stop(): void
    {
        foreach (array_reverse($this->running) as $work) {
            if (isset($work->about['kind'])) {
                // A command may end with exit(). A job may not: the queue gives it out again.
                $this->finish($work, $work->about['kind'] === 'job' ? 'failed' : null);
            }
        }
        $this->settle();
    }

    /** Of what is running, or else a new one. */
    public function trace(): string
    {
        $trace = $this->innermost()?->about['trace'] ?? getenv(self::TRACE);

        return self::isTrace($trace) ? $trace : bin2hex(random_bytes(16));
    }

    private static function isTrace(mixed $trace): bool
    {
        return is_string($trace) && preg_match('/^(?!0{32})[0-9a-f]{32}$/D', $trace) === 1;
    }

    private function innermost(): ?Work
    {
        return $this->running[count($this->running) - 1] ?? null;
    }

    /** @param array $message as Message::line() wants it, without `app` */
    public function put(array $message): void
    {
        $message['app'] = ['environment' => app()->environment(), 'sdk' => self::SDK];
        $this->inbox->put(Message::line($message), ($message['errors'] ?? []) !== []);
    }

    public function query(QueryExecuted $event): void
    {
        $this->innermost()?->query($event->sql, (float) $event->time, $event->connection->getDriverName());
    }

    public function log(MessageLogged $event): void
    {
        // Laravel logs what it reports: that one is in the timeline as an error.
        $e = $event->context['exception'] ?? null;
        if (! ($e instanceof Throwable && $this->errors->knows($e))) {
            $this->innermost()?->step('log', $event->level . ': ' . $event->message);
        }
    }

    public function http(ResponseReceived|ConnectionFailed $event): void
    {
        if (($work = $this->innermost()) === null) {
            return;
        }
        $response = $event instanceof ResponseReceived ? $event->response : null;
        $url      = $event->request->url();
        $work->step(
            'http',
            $event->request->method() . ' ' . substr($url, 0, strcspn($url, '?#')) . ' ' . ($response?->status() ?? 'failed'),
            (float) $response?->transferStats?->getTransferTime() * 1000,
        );
    }

    public function error(Throwable $e): void
    {
        $read = $this->errors->read($e);
        if ($read['errors'] === []) {
            return;   // known already
        }
        $work = $this->failed ?? $this->innermost();
        if ($work !== null) {
            $work->errors(...$read);
            $this->settle();
        } else {
            $work = new Work(['kind' => 'error', 'timeline' => []], microtime(true));
            $work->errors(...$read);
            $this->put($work->toArray());
        }
    }
}
