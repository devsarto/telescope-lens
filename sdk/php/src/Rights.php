<?php

namespace Lens;

use Closure;

/**
 * As which user the inbox is written, and who may use it.
 *
 * Several users can run one application: cron or a container as root, a deploy as its own user, the web server as another.
 * Who can write to the folder can also put links into it, to make another user write somewhere else. Between two ordinary
 * users the checks in Inbox are enough. For root they are not: PHP's fopen() follows a link in every mode, "x" too, and one
 * can come in after the check. So root writes as root only where nobody else can change anything. Elsewhere it writes as
 * the owner of the folder, and can do no more than that user could. When it cannot do that either, it writes nothing.
 */
final class Rights
{
    private const TYPE    = 0170000;   // of the mode in lstat()
    private const IS_LINK = 0120000;

    /** The user without rights of its own on every Linux. */
    private const NOBODY = 65534;

    private const MAX_LINKS = 40;   // as Linux

    /** Root's group, while this process is another user. */
    private static ?int $group = null;

    /** Whether the process has the other groups of that user too. */
    private static bool $hasGroups = false;

    /** The application's, while a file is made. */
    private static ?int $umask = null;

    private static bool $isTold = false;

    /**
     * @param Closure(): ?bool $work null: it could write nothing at all
     * @return bool what $work returns, or false when it was not called
     */
    public static function forFolder(string $folder, Closure $work): bool
    {
        self::back();
        $way       = self::isRoot() ? self::wayTo($folder) : null;
        $isWritten = null;
        if ($way === null || self::become($way['owner'])) {
            try {
                $isWritten = $work();
            } finally {
                self::back();
            }
        }
        if ($isWritten === null) {
            self::tell($way === null ? self::whyNot($folder) : self::whyNotAsRoot($way));
        }

        return $isWritten ?? false;
    }

    /** In words, why root may not work in this folder as root: see above. Null when it may, and for any other user. */
    public static function rootProblem(string $folder): ?string
    {
        $way = self::isRoot() ? self::wayTo($folder) : null;

        return $way === null ? null : self::whyNotAsRoot($way);
    }

    /** Whether the group may write in this folder, and what is made in it can have that group. */
    public static function isShared(array $folder): bool
    {
        if (($folder['mode'] & 0020) === 0) {
            return false;
        }

        return ($folder['mode'] & 02000) !== 0   // it passes its group on
            || (function_exists('posix_getgroups') && in_array($folder['gid'], [posix_getegid(), ...posix_getgroups()], true));
    }

    /**
     * Makes files with exactly this mode. Changing it later goes by name, and the name can become a link. Threads share
     * the umask, so there it is left as it is, and the folder keeps others out.
     */
    public static function withMode(int $mode, Closure $work): mixed
    {
        if (PHP_ZTS) {
            return $work();
        }
        self::$umask = umask();   // kept before it changes: a time limit can come between any two steps
        umask(0777 & ~$mode);
        try {
            return $work();
        } finally {
            umask(self::$umask);
            self::$umask = null;
        }
    }

    /** What was just made gets the group of the folder it is in. */
    public static function giveToGroup(string $path, array|false $made, array $folder): void
    {
        if ($made !== false && $made['gid'] !== $folder['gid']) {
            lchgrp($path, $folder['gid']);   // "l": of a link, the link itself is changed and not what it points to
        }
    }

    private static function isRoot(): bool
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid() === 0;
        }
        static $isRoot = null;   // without posix it cannot change
        if ($isRoot === null) {
            $file   = tmpfile();   // it belongs to who made it
            $isRoot = $file === false || fstat($file)['uid'] === 0;
        }

        return $isRoot;
    }

    /**
     * The way to the folder, step by step, also through links. Null: nobody but root can change anything there.
     *
     * - place, stat: the first that somebody else can change
     * - owner: of the folder, or of the nearest one it will be made in. After a link of somebody else it is always that
     *   user, or with a link one could choose as whom root writes. A link of root is only followed.
     *
     * @return ?array{place: string, stat: array, owner: ?array}
     */
    private static function wayTo(string $folder): ?array
    {
        clearstatcache();
        $names = explode('/', $folder[0] === '/' ? $folder : getcwd() . '/' . $folder);
        $place = $stat = $owner = null;
        for ($at = '/', $links = 0; $at !== null && ($now = lstat($at)) !== false; $at = self::next($at, $names)) {
            $isLink = ($now['mode'] & self::TYPE) === self::IS_LINK;
            if ($place === null && ($now['uid'] !== 0 || (! $isLink && self::isOpen($now)))) {
                [$place, $stat] = [$at, $now];
            }
            if (! $isLink || $now['uid'] !== 0) {
                $owner = $now;
            }
            if ($isLink && $now['uid'] !== 0) {
                break;
            }
            if ($isLink) {
                if (++$links > self::MAX_LINKS) {
                    return ['place' => $place ?? $at, 'stat' => $stat ?? $now, 'owner' => null];
                }
                $target = (string) readlink($at);
                $names  = [...explode('/', $target), ...$names];
                $at     = str_starts_with($target, '/') ? '/' : dirname($at);
            }
        }

        return $place === null ? null : ['place' => $place, 'stat' => $stat, 'owner' => $owner];
    }

    /** @param list<string> $names what is left of the way; the first is taken off */
    private static function next(string $at, array &$names): ?string
    {
        do {
            $name = array_shift($names);
        } while ($name === '' || $name === '.');
        if ($name === null) {
            return null;
        }

        return $name === '..' ? dirname($at) : rtrim($at, '/') . '/' . $name;
    }

    /** Whether others than its owner can write there. */
    private static function isOpen(array $stat): bool
    {
        return ($stat['mode'] & 0022) !== 0;
    }

    /** Threads share the user, so there it is not possible. */
    private static function become(?array $owner): bool
    {
        $isRoots = ($owner['uid'] ?? 0) === 0;
        if ($owner === null || ($isRoots && ! self::isOpen($owner)) || PHP_ZTS || ! function_exists('posix_seteuid') || ! function_exists('posix_setegid')) {
            return false;
        }
        // At a memory or time limit PHP does not run "finally". The application's shutdown functions then have fewer rights,
        // never more, until this one or the next message.
        static $isRegistered = false;
        if (! $isRegistered) {
            $isRegistered = true;
            register_shutdown_function(self::back(...));
        }
        $user        = $isRoots ? self::NOBODY : $owner['uid'];
        self::$group = posix_getegid();
        // With its groups it can share the inbox as that user would. Without a name, as often in containers, root's stay.
        if (self::name($user) !== null && self::canGetGroupsBack()) {
            self::$hasGroups = true;
            posix_initgroups(self::name($user), $owner['gid']);
        }
        // The group first: only root can change it.
        if (posix_setegid($owner['gid']) && posix_seteuid($user)) {
            return true;
        }
        self::back();

        return false;
    }

    private static function back(): void
    {
        if (self::$umask !== null) {
            umask(self::$umask);
            self::$umask = null;
        }
        if (self::$group !== null) {
            posix_seteuid(0);
            posix_setegid(self::$group);
            if (self::$hasGroups) {
                posix_initgroups((string) self::name(0), self::$group);
                self::$hasGroups = false;
            }
            self::$group = null;
        }
    }

    /**
     * PHP can give a process the groups a user has in the system, but no others. Root can have more, from
     * "docker run --group-add": then its groups are left alone.
     */
    private static function canGetGroupsBack(): bool
    {
        static $known = [];
        if (! function_exists('posix_initgroups') || ! function_exists('posix_getgrgid') || ($root = self::name(0)) === null) {
            return false;
        }
        $groups = posix_getgroups();

        return $known[implode(',', $groups)] ??= array_filter($groups, static fn (int $group): bool => $group !== posix_getegid()
            && ! in_array($root, posix_getgrgid($group)['members'] ?? [], true)) === [];
    }

    private static function name(int $user): ?string
    {
        static $names = [];
        if (! array_key_exists($user, $names)) {
            $names[$user] = function_exists('posix_getpwuid') ? (posix_getpwuid($user)['name'] ?? null) : null;
        }

        return $names[$user];
    }

    private static function whyNotAsRoot(array $way): string
    {
        $owner = ($way['owner']['uid'] ?? 0) ?: $way['stat']['uid'];
        $name  = in_array($owner, [0, self::NOBODY], true) ? '<owner>' : self::name($owner) ?? "'#{$owner}'";

        return "this process is root, and another user can change {$way['place']}. Run it as the user who owns the application, for example: sudo -u {$name} php artisan ...";
    }

    /** For a folder this process cannot write to. */
    public static function whyNot(string $folder): string
    {
        clearstatcache();
        for ($place = $folder; ($stat = stat($place)) === false && $place !== dirname($place); $place = dirname($place));
        $me    = function_exists('posix_geteuid') ? 'user ' . (self::name(posix_geteuid()) ?? posix_geteuid()) : 'this user';
        $owner = $stat === false ? 'another user' : self::name($stat['uid']) ?? $stat['uid'];

        return "{$me} cannot write to {$folder}. {$place} belongs to {$owner}. Let this user write there, for example through a group that both are in, or run the whole application as one user.";
    }

    /** Once: a web request, or a process that serves many, does not fill the log. */
    private static function tell(string $why): void
    {
        if (! self::$isTold) {
            self::$isTold = true;
            error_log("Lens writes nothing: {$why}");
        }
    }
}
