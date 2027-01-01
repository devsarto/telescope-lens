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

    /**
     * Each try fails only when the core takes the file away in the moment between opening and locking it. All of them take
     * some milliseconds. Waiting between them does not help: it is the number that counts.
     */
    private const TRIES = 200;

    /** For a file that cannot be opened: another user just made it, and has not given it to the group yet. */
    private const TRIES_TO_OPEN = 10;

    /** Of the mode in stat(). */
    private const TYPE      = 0170000;
    private const IS_FILE   = 0100000;
    private const IS_FOLDER = 0040000;

    /** @param int $limit bytes; past it ordinary messages are dropped, and errors past twice this */
    public function __construct(
        private readonly string $folder,
        private readonly int $limit = 64 * 1024 * 1024,
    ) {}

    /**
     * Adds one message, as Message::line() made it; its null counts as a drop. False when the message was not kept.
     * It throws only what a signal handler of the application throws.
     */
    public function put(?string $line, bool $isError): bool
    {
        // A write that a full disk or a kill cut short has no newline at its end. The one in front
        // keeps that remainder away from this message. The core skips the empty lines it makes.
        $bytes = $line === null ? null : "\n" . $line . "\n";

        return Signals::later(fn (): bool => $this->write($bytes, $isError));
    }

    /**
     * Makes the folder when it is not there. In words, why this process cannot use it, or null. For what goes on
     * running as this user: root is refused where put() would write as the owner.
     */
    public function problem(): ?string
    {
        set_error_handler(static fn (): bool => true);
        try {
            if (($problem = Rights::rootProblem($this->folder)) !== null) {
                return $problem;
            }

            return $this->folder() !== null && is_writable($this->folder) ? null : Rights::whyNot($this->folder);
        } finally {
            restore_error_handler();
        }
    }

    private function write(?string $bytes, bool $isError): bool
    {
        // Unlike "@", this also keeps the application's own error handler out of it.
        set_error_handler(static fn (): bool => true);
        try {
            return Rights::forFolder($this->folder, function () use ($bytes, $isError): ?bool {
                if ($bytes !== null && $this->append(self::FILE, $bytes, $isError ? 2 * $this->limit : $this->limit)) {
                    return true;
                }

                return $this->append(self::DROPPED, $isError ? 'e' : 'm', self::DROPPED_LIMIT) === null ? null : false;
            });
        } catch (Throwable) {
            return false;   // monitoring never becomes the application's problem
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Through no link, whether symbolic or hard: see Rights.
     *
     * @return ?bool false when there was no room or no end to the tries, null when the file cannot be used at all
     */
    private function append(string $name, string $bytes, int $limit): ?bool
    {
        $path = $this->folder . '/' . $name;
        for ($try = 0; $try < self::TRIES; $try++) {
            clearstatcache($try > 0);   // true: also where PHP remembers links to lead, which a deploy changes
            $folder = $this->folder();
            $before = lstat($path);
            if ($folder === null || ($before !== false && self::isLink($before))) {
                return null;
            }
            // "e": a program the application starts must not inherit the file, and with it the lock.
            // "n": a pipe someone puts in its place must not make this wait.
            $file = Rights::withMode(Rights::isShared($folder) ? 0660 : 0600, static fn () => fopen($path, 'aben'));
            if ($file === false) {
                if ($try >= self::TRIES_TO_OPEN) {
                    return null;
                }
                continue;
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
                    return null;
                }
                if ($stat['size'] === 0) {
                    Rights::giveToGroup($path, $stat, $folder);
                }

                // One write in append mode: the system never mixes it with another writer's.
                return $stat['size'] + strlen($bytes) <= $limit && fwrite($file, $bytes) === strlen($bytes);
            } finally {
                fclose($file);
            }
        }

        return false;
    }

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
        $mode = Rights::isShared($in) ? 0770 : 0700;
        if (Rights::withMode($mode, static fn (): bool => mkdir($path, $mode))) {
            Rights::giveToGroup($path, lstat($path), $in);
        }
    }

    /** A symbolic link, a second name of some file, or no file at all. One without any name was just deleted. */
    private static function isLink(array $stat): bool
    {
        return ($stat['mode'] & self::TYPE) !== self::IS_FILE || $stat['nlink'] > 1;
    }
}
