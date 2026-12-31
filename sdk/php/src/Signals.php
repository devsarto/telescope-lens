<?php

namespace Lens;

use Closure;

/** Lets the application's signal handlers wait while Lens works. */
final class Signals
{
    /**
     * PHP can run a handler between any two steps. It would run as another user (see Rights), and what it throws would
     * end in a catch of Lens.
     *
     * @param Closure $work must not throw
     */
    public static function later(Closure $work): mixed
    {
        if (! function_exists('pcntl_async_signals') || ! pcntl_async_signals()) {
            return $work();
        }
        try {
            pcntl_async_signals(false);   // the handler of a signal that came just before runs here, and can throw
            $result = $work();
        } finally {
            pcntl_async_signals(true);
        }
        pcntl_signal_dispatch();   // those that waited; what they throw is for the application

        return $result;
    }
}
