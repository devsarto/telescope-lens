<?php

namespace Lens\Laravel;

/** Looks who caused an event, where the event itself does not say it. */
final class Caller
{
    /**
     * @param array<class-string, true> $classes
     * @param int $frames how far back to look. It costs time for each, and 0 is all the way
     */
    public static function isOneOf(array $classes, int $frames = 0): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, $frames) as $call) {
            if (isset($call['class'], $classes[$call['class']])) {
                return true;
            }
        }

        return false;
    }
}
