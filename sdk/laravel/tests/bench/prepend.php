<?php

// Writes how long the whole request took, what is done after the response included.
(static function (): void {
    $start = hrtime(true);
    // Registered from inside a shutdown function, so that it is the last one.
    register_shutdown_function(static fn () => register_shutdown_function(static function () use ($start): void {
        file_put_contents('/dev/shm/time', (hrtime(true) - $start) / 1e6 . "\n");
    }));
})();
