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
 */
final class Recorder
{
    private const SDK = ['name' => 'lens-laravel', 'version' => '2.0.0-dev'];

    /** Null: no work is running, and nothing is kept. */
    private ?Work $work = null;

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

    public function begin(): void
    {
        $this->work ??= new Work;
    }

    /** What happened. From here on nothing is kept, so describing the work afterwards is not recorded. */
    public function end(): ?Work
    {
        $work = $this->work;
        $this->work = null;

        return $work;
    }

    /** @param array $message as Message::line() wants it, without `app` */
    public function put(array $message): void
    {
        $message['app'] = ['environment' => app()->environment(), 'sdk' => self::SDK];
        $this->inbox->put(Message::line($message), ($message['errors'] ?? []) !== []);
    }

    public function query(QueryExecuted $event): void
    {
        $this->work?->query($event->sql, (float) $event->time, $event->connection->getDriverName());
    }

    public function log(MessageLogged $event): void
    {
        // Laravel logs what it reports: that one is in the timeline as an error.
        $e = $event->context['exception'] ?? null;
        if ($this->work !== null && ! ($e instanceof Throwable && $this->errors->knows($e))) {
            $this->work->step('log', $event->level . ': ' . $event->message);
        }
    }

    public function http(ResponseReceived|ConnectionFailed $event): void
    {
        if ($this->work === null) {
            return;
        }
        $response = $event instanceof ResponseReceived ? $event->response : null;
        $url      = $event->request->url();
        $this->work->step(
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
        $work = $this->work ?? new Work;
        $work->errors(...$read);
        if ($this->work === null) {
            $this->put(['kind' => 'error', 'timeline' => []] + $work->toArray(microtime(true)));
        }
    }
}
