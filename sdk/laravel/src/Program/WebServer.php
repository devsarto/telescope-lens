<?php

namespace Lens\Laravel\Program;

/**
 * As which users PHP answers web requests on this server, and whether they can write to the inbox. A command cannot know
 * which of them serves this application: it only leaves out those that cannot even read it.
 */
final class WebServer
{
    /** Nginx and Caddy are not here: they do not run PHP themselves. */
    private const NAMES = '~^(php-fpm|apache2|httpd|frankenphp|lsphp)~';

    private const PHP_SERVERS = '~\b(octane:|roadrunner-worker|swoole-server|artisan serve)| -S ~';

    private const ENTER = 1;
    private const WRITE = 2;

    /** @return list<array{name: string, user: int, groups: list<int>}> each user once for each program */
    public static function found(string $application): array
    {
        $found = [];
        foreach (Processes::all() as $id => $words) {
            // PHP-FPM changes its command to "php-fpm: pool www".
            $name   = basename(strtok($words[0], ' :') ?: '');
            $isPhp  = str_starts_with($name, 'php') && preg_match(self::PHP_SERVERS, implode(' ', $words)) === 1;
            $rights = $isPhp || preg_match(self::NAMES, $name) === 1 ? Processes::rights($id) : null;
            if ($rights !== null && ! self::onlyStarts($name, $rights['user']) && self::blockedAt($application, $rights) === null) {
                $found["{$name} {$rights['user']}"] = ['name' => $name] + $rights;
            }
        }

        return array_values($found);
    }

    /** The first process of PHP-FPM and Apache is root and answers nothing. It can be alone: "pm = ondemand". */
    private static function onlyStarts(string $name, int $user): bool
    {
        return $user === 0 && preg_match('~^(php-fpm|apache2|httpd)~', $name) === 1;
    }

    /**
     * Whether $reader can read what $writer puts in the inbox. Lens lets the group of the inbox read its files, and
     * nobody else. Root writes as the owner of the inbox.
     */
    public static function isReadBy(string $inbox, array $writer, array $reader): bool
    {
        $stat = stat($inbox);

        return in_array($writer['user'], [0, $reader['user']], true)
            || (($stat['mode'] & 0020) !== 0 && in_array($stat['gid'], $writer['groups'], true) && in_array($stat['gid'], $reader['groups'], true));
    }

    /**
     * The first folder on the way that this user cannot enter, or the last one when it cannot write there and has to.
     * Only the usual rights are looked at, no access lists (ACL).
     */
    public static function blockedAt(string $folder, array $rights, bool $toWrite = false): ?string
    {
        $at = '';
        foreach (explode('/', rtrim((string) realpath($folder), '/')) as $name) {
            $at = rtrim($at, '/') . '/' . $name;
            if (! self::may($at, $rights, self::ENTER)) {
                return $at;
            }
        }

        return $toWrite && ! self::may($at, $rights, self::WRITE) ? $at : null;
    }

    private static function may(string $folder, array $rights, int $what): bool
    {
        $stat = stat($folder);
        $mode = match (true) {
            $rights['user'] === 0                               => 7,
            $rights['user'] === $stat['uid']                    => $stat['mode'] >> 6,
            in_array($stat['gid'], $rights['groups'], true)     => $stat['mode'] >> 3,
            default                                             => $stat['mode'],
        };

        return ($mode & $what) !== 0;
    }
}
