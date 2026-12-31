<?php

namespace Lens;

use Closure;
use Throwable;

/**
 * An append-only file that the Lens core reads. The application never waits for the core: whether it
 * runs, is slow or is stopped, putting a message is one write to a local file.
 *
 * The core takes the file away by renaming it, and deletes it only while it holds an exclusive lock.
 * A writer holds a shared lock and checks that the file still has a name, so no message goes into a
 * file that was already read and deleted.
 */
final class Inbox
{
    public const FILE = 'inbox.ndjson';

    /** One character for each message that was not kept: "m" for an ordinary one, "e" for one with an error. */
    public const DROPPED = 'dropped';

    /** Past this, drops are no longer counted. */
    private const DROPPED_LIMIT = 1024 * 1024;

    /** Each try fails only when the core takes the file away in the moment between opening and locking it. */
    private const TRIES = 10;

    /** The user without rights of its own on every Linux. */
    private const NOBODY = 65534;

    /** Of the mode in stat(). */
    private const TYPE      = 0170000;
    private const IS_FILE   = 0100000;
    private const IS_FOLDER = 0040000;
    private const IS_LINK   = 0120000;

    /** @param int $limit bytes; past it ordinary messages are dropped, and errors past twice this */
    public function __construct(
        private readonly string $folder,
        private readonly int $limit = 64 * 1024 * 1024,
    ) {}

    /** Adds one message, as Message::line() made it; its null counts as a drop. Never throws; false when the message was not kept. */
    public function put(?string $line, bool $isError): bool
    {
        // Unlike "@", this also keeps the application's own error handler out of it.
        set_error_handler(static fn (): bool => true);
        try {
            // A write that a full disk or a kill cut short has no newline at its end. The one in front
            // keeps that remainder away from this message. The core skips the empty lines it makes.
            return $this->asOwner(function () use ($line, $isError): bool {
                if ($line !== null && $this->append(self::FILE, "\n" . $line . "\n", $isError ? 2 * $this->limit : $this->limit)) {
                    return true;
                }
                $this->append(self::DROPPED, $isError ? 'e' : 'm', self::DROPPED_LIMIT);

                return false;
            });
        } catch (Throwable) {
            // Monitoring never becomes the application's problem.
        } finally {
            restore_error_handler();
        }

        return false;
    }

    private function append(string $name, string $bytes, int $limit): bool
    {
        $path = $this->folder . '/' . $name;
        for ($try = 0; $try < self::TRIES; $try++) {
            clearstatcache($try > 0);   // true: also where PHP remembers links to lead, which a deploy changes
            $folder = $this->folder();
            $before = lstat($path);
            if ($folder === null || ($before !== false && self::isLink($before))) {
                return false;
            }
            // "e": a program the application starts must not inherit the file, and with it the lock.
            // "n": a pipe someone puts in its place must not make this wait.
            $file = self::withMode(self::isShared($folder) ? 0660 : 0600, static fn () => fopen($path, 'aben'));
            if ($file === false) {
                continue;   // another user just made it, and has not given it to the group yet
            }
            try {
                if (! flock($file, LOCK_SH | LOCK_NB)) {
                    continue;   // the core is deleting it; the next try makes a new one
                }
                clearstatcache();
                $stat = fstat($file);
                $now  = lstat($path);
                // The core took it before the lock, or a link was here for a moment and this is another file.
                if ($stat === false || $now === false || $stat['ino'] !== $now['ino'] || $stat['dev'] !== $now['dev'] || $stat['nlink'] === 0) {
                    continue;
                }
                if (self::isLink($stat)) {
                    return false;
                }
                if ($stat['size'] === 0) {
                    self::give($path, $stat, $folder);
                }

                // One write in append mode: the system never mixes it with another writer's.
                return $stat['size'] + strlen($bytes) <= $limit && fwrite($file, $bytes) === strlen($bytes);
            } finally {
                fclose($file);
            }
        }

        return false;
    }

    /*
     * Several users can run one application: cron or a container as root, a deploy as its own user, the web server as
     * another. They share the inbox when it is made in a folder their group can write to. But then each of them can also
     * put links into it, to make another user write somewhere else. So:
     *
     * - root does all this as the owner of the folder, and can do no more than that user could. Checks alone are not
     *   enough: PHP's fopen() follows a link in every mode, "x" too, and one can come in after the check;
     * - a link is never written through, whether symbolic or hard;
     * - the mode is given when a file is made. Changing it later goes by name, and the name can become a link.
     */

    /** @return ?array what lstat() says of the folder, which is made when it is missing. Null: it cannot be used */
    private function folder(): ?array
    {
        $folder = lstat($this->folder);
        if ($folder === false) {
            self::makeFolder($this->folder);
            clearstatcache();
            $folder = lstat($this->folder);
        }

        return $folder !== false && ($folder['mode'] & self::TYPE) === self::IS_FOLDER ? $folder : null;
    }

    private static function makeFolder(string $path): void
    {
        $parent = dirname($path);
        if (! is_dir($parent)) {
            self::makeFolder($parent);
        }
        if (($in = stat($parent)) === false) {
            return;
        }
        $mode = self::isShared($in) ? 0770 : 0700;
        if (self::withMode($mode, static fn (): bool => mkdir($path, $mode))) {
            self::give($path, lstat($path), $in);
        }
    }

    /** A symbolic link, a second name of some file, or no file at all. One without any name was just deleted. */
    private static function isLink(array $stat): bool
    {
        return ($stat['mode'] & self::TYPE) !== self::IS_FILE || $stat['nlink'] > 1;
    }

    /** Whether the group may write in this folder, and what is made in it can have that group. */
    private static function isShared(array $folder): bool
    {
        if (($folder['mode'] & 0020) === 0) {
            return false;
        }

        return ($folder['mode'] & 02000) !== 0   // it passes its group on
            || (function_exists('posix_getgroups') && in_array($folder['gid'], [posix_getegid(), ...posix_getgroups()], true));
    }

    /** What was just made gets the group of the folder it is in, and its owner when that is still needed: see asOwner(). */
    private static function give(string $path, array|false $made, array $folder): void
    {
        // The "l": of a link, the link itself is changed and not what it points to.
        if ($made !== false && $made['gid'] !== $folder['gid']) {
            lchgrp($path, $folder['gid']);
        }
        if ($made !== false && $made['uid'] !== $folder['uid']) {
            lchown($path, $folder['uid']);
        }
    }

    /** Makes files with exactly this mode. Threads share the umask, so there it is left as it is, and the folder keeps others out. */
    private static function withMode(int $mode, Closure $work): mixed
    {
        if (PHP_ZTS) {
            return $work();
        }
        $umask = umask(0777 & ~$mode);
        try {
            return $work();
        } finally {
            umask($umask);
        }
    }

    /** Threads share the user too: there root stays root, with only the checks, and refuses a place that a link of another user chose. */
    private function asOwner(Closure $work): mixed
    {
        $owner = function_exists('posix_geteuid') && posix_geteuid() === 0 ? $this->owner() : null;
        if ($owner === null) {
            return $work();
        }
        if (PHP_ZTS) {
            return ($owner['mode'] & self::TYPE) === self::IS_LINK ? false : $work();
        }
        // Root's own folder, but others can write to it: as somebody of its group.
        $user  = $owner['uid'] === 0 && ($owner['mode'] & 0022) !== 0 ? self::NOBODY : $owner['uid'];
        $group = posix_getegid();
        try {
            // The group first: only root can change it.
            return posix_setegid($owner['gid']) && posix_seteuid($user) ? $work() : false;
        } finally {
            posix_seteuid(0);
            posix_setegid($group);
        }
    }

    /**
     * Of the folder, or of the nearest one it will be made in. When that is root's, a link on the way there may have led
     * to it: then of the link, because who made it chose the place.
     */
    private function owner(): ?array
    {
        clearstatcache();
        $owner = null;
        for ($path = $this->folder; $path !== dirname($path); $path = dirname($path)) {
            $stat = lstat($path);
            if ($stat === false) {
                continue;
            }
            $owner ??= $stat;
            if ($owner['uid'] !== 0) {
                return $owner;
            }
            if ($stat['uid'] !== 0 && ($stat['mode'] & self::TYPE) === self::IS_LINK) {
                return $stat;
            }
        }

        return $owner;
    }
}
