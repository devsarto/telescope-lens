<?php

namespace Lens\Laravel;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Transport\LogTransport;
use Lens\Inbox;
use Lens\Message;
use Lens\Signals;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Throwable;

/**
 * Keeps what happens between begin() and end(), and puts messages in the inbox. It does not know what
 * kind of work it is. An error outside any work is a message of its own, written at once.
 *
 * An error is in the message of the work it happens in. Only what a command reports while it goes on is a message of its
 * own, under the same trace: a command can run for days and then be killed. The error that ends it is in its message.
 *
 * Work can run inside other work: a request dispatches a job that runs at once, and that job calls a command. What
 * happens belongs to the innermost one. The one around it goes on afterwards, with one step that says what ran.
 */
final class Recorder
{
    private const SDK = ['name' => 'lens-laravel', 'version' => '2.0.0-dev'];

    /** The environment variable that hands the trace to a command that is started as a program of its own. */
    public const TRACE = 'LENS_TRACE';

    /** And the one with a file that such a program makes when it told an error: see Crons. */
    public const TOLD = 'LENS_TOLD';

    private const FRAMES = 60;   // how far back the place of a statement or a log line is looked for

    /** @var list<Work> what is running, the innermost last. Empty: nothing is kept */
    private array $running = [];

    /** It failed a moment ago, and its error is still to come: Laravel reports an exception after it said that the work failed. */
    private ?Work $failed = null;

    private int $process;

    /**
     * @param array{release?: ?string, commit?: ?string} $version of the application, as it was when this process started
     * @param array<string> $logLevels of the lines in the log that are errors
     */
    public function __construct(private readonly Inbox $inbox, private readonly Errors $errors, private readonly array $version = [], private readonly array $logLevels = [], public readonly More $more = new More)
    {
        $this->process = getmypid();
    }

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
        $this->leaveParent();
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
        $this->leaveParent();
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
        $this->leaveParent();
        foreach (array_reverse($this->running) as $work) {
            if (isset($work->about['kind'])) {
                // A command may end with exit(). A job may not: the queue gives it out again.
                $this->finish($work, $work->about['kind'] === 'job' ? 'failed' : null);
            }
        }
        $this->settle();
    }

    /** After pcntl_fork() the child has a copy of what runs in its parent. The parent writes that. */
    private function leaveParent(): void
    {
        if ($this->process !== getmypid()) {
            if (($trace = $this->knownTrace()) !== null) {
                putenv(self::TRACE . "={$trace}");
            }
            [$this->process, $this->running, $this->failed] = [getmypid(), [], null];
        }
    }

    /** Of what is running, or else a new one. */
    public function trace(): string
    {
        return $this->knownTrace() ?? bin2hex(random_bytes(16));
    }

    private function knownTrace(): ?string
    {
        $trace = $this->innermost()?->about['trace'] ?? getenv(self::TRACE);

        return self::isTrace($trace) ? $trace : null;
    }

    private static function isTrace(mixed $trace): bool
    {
        return is_string($trace) && preg_match('/^(?!0{32})[0-9a-f]{32}$/D', $trace) === 1;
    }

    /** The work that what happens now belongs to. Null: nothing is kept. */
    public function innermost(): ?Work
    {
        return $this->running[count($this->running) - 1] ?? null;
    }

    /** @param array $message as Message::line() wants it, without `app` */
    public function put(array $message): void
    {
        $message['app'] = $this->version + ['environment' => app()->environment(), 'host' => function_exists('gethostname') ? (gethostname() ?: null) : null,
            'language' => 'PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'framework' => 'Laravel ' . implode('.', array_slice(explode('.', app()->version()), 0, 2)), 'sdk' => self::SDK];
        $this->inbox->put(Message::line($message), ($message['errors'] ?? []) !== []);
    }

    public function query(QueryExecuted $event): void
    {
        $this->innermost()?->query($event->sql, (float) $event->time, $event->connection->getDriverName(), $event->connectionName,
            fn (): array => $this->errors->caller(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, self::FRAMES)), $this->more->ofQuery($event->sql, $event->bindings));
    }

    public function log(MessageLogged $event): void
    {
        // The mailer "log" writes whole mails to the log, with their addresses. See Mails.
        if (str_contains($event->message, 'MIME-Version: ') && Caller::isOneOf([LogTransport::class => true])) {
            return;
        }
        // Laravel logs what it reports: that one is in the timeline as an error.
        $e = $event->context['exception'] ?? null;
        if ($e instanceof Throwable && $this->errors->knows($e)) {
            return;
        }
        $work = $this->innermost();
        $work?->step('log', $event->level . ': ' . $event->message);
        if ($e instanceof Throwable || ! in_array(strtolower($event->level), $this->logLevels, true)) {
            return;
        }
        $line = fn (): array => $this->errors->logged($event->level, $event->message, debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, self::FRAMES));
        if ($work === null || ($work->about['kind'] ?? null) === 'command') {
            $this->leaveParent();
            $this->putAlone([$line()], false);
        } else {
            $work->logged($event->level . ': ' . $event->message, $line);
        }
    }

    /** An error with a message of its own: nothing runs, or a command, which can go on for days. */
    private function putAlone(array $errors, bool $isCut): void
    {
        $alone = new Work(['kind' => 'error', 'trace' => $this->knownTrace(), 'timeline' => []], microtime(true));
        $alone->errors($errors, $isCut);
        $this->put($alone->toArray());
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
            $this->more->ofCall($event->request, $response),
        );
    }

    /** Somebody else tells it. */
    public function ignore(Throwable $e): void
    {
        $this->errors->read($e);
    }

    public function error(Throwable $e): void
    {
        $read = $this->errors->read($e);
        if ($read['errors'] === []) {
            return;   // known already
        }
        $this->leaveParent();
        $work = $this->failed ?? $this->innermost();
        $kind = $work->about['kind'] ?? null;
        if ($kind !== 'job' && ($told = getenv(self::TOLD)) !== false) {
            @touch($told);   // not for a job: it is not why its worker fails
        }
        // After a fatal error the command is over too.
        if ($work === null || ($kind === 'command' && $work !== $this->failed && ! $e instanceof FatalError)) {
            $this->putAlone(...$read);
        } else {
            $work->errors(...$read);
            $this->settle();
        }
    }
}
