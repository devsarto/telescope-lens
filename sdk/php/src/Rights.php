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

    /** The application's, while a file is made. */
    private static ?int $umask = null;

    private static bool $isTold = false;

    /** @return mixed what $work returns, or false when it was not called */
    public static function forFolder(string $folder, Closure $work): mixed
    {
        self::back();
        if (! self::isRoot() || ($place = self::placeOfOthers($folder)) === null) {
            return $work();
        }
        if (! self::become(self::owner($folder))) {
            self::tell($folder, $place);

            return false;
        }
        try {
            return $work();
        } finally {
            self::back();
        }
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
        self::$umask = umask(0777 & ~$mode);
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

    /** The first place on the way to the folder that somebody else than root can change. Links are followed, step by step. */
    private static function placeOfOthers(string $folder): ?string
    {
        clearstatcache();
        $names = explode('/', $folder[0] === '/' ? $folder : getcwd() . '/' . $folder);
        for ($at = '/', $links = 0; ;) {
            $stat = lstat($at);
            if ($stat === false) {
                return null;   // from here on it will be made
            }
            $isLink = ($stat['mode'] & self::TYPE) === self::IS_LINK;
            if ($stat['uid'] !== 0 || (! $isLink && ($stat['mode'] & 0022) !== 0) || $links > self::MAX_LINKS) {
                return $at;
            }
            if ($isLink) {
                $links++;
                $target = (string) readlink($at);
                $names  = [...explode('/', $target), ...$names];
                $at     = str_starts_with($target, '/') ? '/' : dirname($at);
            }
            do {
                $name = array_shift($names);
            } while ($name === '' || $name === '.');
            if ($name === null) {
                return null;
            }
            $at = $name === '..' ? dirname($at) : rtrim($at, '/') . '/' . $name;
        }
    }

    /** @return ?array{int, int} user and group of the folder, or of the nearest one it will be made in. Null: only root can write there */
    private static function owner(string $folder): ?array
    {
        for ($path = $folder; ($stat = lstat($path)) === false; $path = dirname($path)) {
            if ($path === dirname($path)) {
                return null;
            }
        }
        if ($stat['uid'] !== 0) {
            return [$stat['uid'], $stat['gid']];
        }

        return ($stat['mode'] & 0022) !== 0 ? [self::NOBODY, $stat['gid']] : null;
    }

    /** Threads share the user, so there it is not possible. */
    private static function become(?array $owner): bool
    {
        if ($owner === null || PHP_ZTS || ! function_exists('posix_seteuid') || ! function_exists('posix_setegid')) {
            return false;
        }
        // At a memory or time limit PHP does not run "finally". The application's shutdown functions then have fewer rights,
        // never more, until this one or the next message.
        static $isRegistered = false;
        if (! $isRegistered) {
            $isRegistered = true;
            register_shutdown_function(self::back(...));
        }
        self::$group = posix_getegid();
        // The group first: only root can change it.
        if (posix_setegid($owner[1]) && posix_seteuid($owner[0])) {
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
            self::$group = null;
        }
    }

    private static function tell(string $folder, string $place): void
    {
        if (! self::$isTold) {
            self::$isTold = true;
            error_log("Lens writes nothing: this process is root, and another user can change {$place}. Run it as the owner of {$folder}, or give {$place} to root and let nobody else write there.");
        }
    }
}
