<?php

namespace Lens\Laravel;

use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;

/**
 * The events of the application and its packages, each with the listeners it went to. What an event carries is
 * sent only when the application has chosen "events" in LENS_SEND.
 * Those of Eloquent are changes of models, see Models.
 *
 * It listens to everything, because nobody knows the names before. So it is asked for each row that Eloquent reads too, and
 * is not run through Recorder::safely(): for those nothing in it can throw.
 */
final class Events
{
    /** Laravel's own, which Lens has elsewhere or nobody asks for. */
    private const NOT_KEPT = '/^(?:eloquent\.|Illuminate\\\\|Laravel\\\\Octane\\\\|Laravel\\\\Scout\\\\Events\\\\ModelsImported$|(?:bootstrapp(?:ed|ing)|creating|composing): )/';

    private const MAX_LISTENERS = 10;
    private const MAX_NAME = 300;   // bytes

    public function __construct(private readonly Recorder $recorder) {}

    public function seen(string $name, array $payload = []): void
    {
        $work = $this->recorder->innermost();
        if ($work === null) {
            return;
        }
        if (($payload[0] ?? null) instanceof Model && preg_match(Models::CHANGES, $name, $change) === 1) {
            Recorder::safely(fn () => $work->frequent('model', Models::change($change[1], $payload[0]), more: $this->recorder->more->has('models') ? Models::values($change[1], $payload[0]) : []));
        } elseif (preg_match(self::NOT_KEPT, $name) === 0) {
            Recorder::safely(fn () => $work->frequent('event', substr($name, 0, self::MAX_NAME) . self::listeners($name), more: $this->recorder->more->has('events') ? self::content($payload) : []));
        }
    }

    private static function content(array $payload): array
    {
        $content = is_object($payload[0] ?? null) && count($payload) === 1 && ! $payload[0] instanceof Model ? More::properties($payload[0]) : More::values($payload);

        return $content === [] ? [] : ['payload' => $content];
    }

    /** " to App\Listeners\Notify@handle (queued), ...". Without a colon: behind "PasswordReset:" it would be masked. */
    private static function listeners(string $name): string
    {
        $events = app('events');
        $all    = $events instanceof Dispatcher ? $events->getRawListeners()[$name] ?? [] : [];
        $names  = array_map(self::listener(...), array_slice($all, 0, self::MAX_LISTENERS));
        if (count($all) > self::MAX_LISTENERS) {
            $names[] = count($all) - self::MAX_LISTENERS . ' more';
        }

        return $names === [] ? '' : ' to ' . implode(', ', $names);
    }

    private static function listener(mixed $listener): string
    {
        if (is_string($listener)) {
            $listener = explode('@', $listener, 2);
        }
        if ($listener instanceof Closure || ! is_array($listener) && ! is_object($listener)) {
            return 'Closure';
        }
        [$class, $method] = is_array($listener) ? [$listener[0] ?? '', $listener[1] ?? 'handle'] : [$listener, '__invoke'];
        $name = Errors::className(is_object($class) ? $class::class : (string) $class);

        return "{$name}@{$method}" . (is_a($class, ShouldQueue::class, true) ? ' (queued)' : '');
    }
}
