<?php

namespace Lens\Laravel\Console;

/** As whom a command runs, and as whom to run it instead. */
trait NamesUsers
{
    private function me(): int
    {
        return function_exists('posix_geteuid') ? posix_geteuid() : (int) fileowner('/proc/self');
    }

    private function user(int $id): string
    {
        return (function_exists('posix_getpwuid') ? posix_getpwuid($id)['name'] ?? null : null) ?? (string) $id;
    }

    private function sayWithoutSudo(string $command, string $user = '<user>'): void
    {
        if ($this->me() === 0 && ! is_executable('/usr/bin/sudo')) {
            $this->line("This system has no sudo. As root, this does the same: su -s /bin/sh {$user} -c \"php artisan {$command}\"");
        }
    }
}
