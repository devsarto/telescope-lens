<?php

namespace Lens\Laravel;

use Illuminate\Auth\Access\Events\GateEvaluated;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/** What gates and policies answered, which is why a page said 403. */
final class Gates
{
    private const MAX_ARGUMENTS = 5;

    public function __construct(private readonly Recorder $recorder) {}

    /** Such as: denied update on App\Models\Order 7 */
    public function evaluated(GateEvaluated $event): void
    {
        $isAllowed = $event->result instanceof Response ? $event->result->allowed() : (bool) $event->result;
        $on        = implode(', ', array_map(self::argument(...), array_slice(array_values((array) $event->arguments), 0, self::MAX_ARGUMENTS)));
        $this->recorder->innermost()?->frequent('gate', ($isAllowed ? 'allowed ' : 'denied ') . $event->ability . ($on === '' ? '' : " on {$on}"));
    }

    /** Only what it is: a text or a number can be anything. */
    private static function argument(mixed $argument): string
    {
        return match (true) {
            $argument instanceof Model                          => Models::name($argument),
            is_object($argument)                                => Errors::className($argument::class),
            is_string($argument) && class_exists($argument)     => $argument,
            default                                             => get_debug_type($argument),
        };
    }
}
