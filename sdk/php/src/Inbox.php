<?php

namespace Lens;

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
            if ($line !== null && $this->append(self::FILE, "\n" . $line . "\n", $isError ? 2 * $this->limit : $this->limit)) {
                return true;
            }
            $this->append(self::DROPPED, $isError ? 'e' : 'm', self::DROPPED_LIMIT);
        } catch (Throwable) {
            // Monitoring never becomes the application's problem.
        } finally {
            restore_error_handler();
        }

        return false;
    }

    private function append(string $name, string $bytes, int $limit): bool
    {
        for ($try = 0; $try < self::TRIES; $try++) {
            $file = $this->open($this->folder . '/' . $name);
            if ($file === false) {
                return false;
            }
            try {
                if (! flock($file, LOCK_SH | LOCK_NB) || ($stat = fstat($file)) === false || $stat['nlink'] === 0) {
                    continue;   // the core is deleting this one; opening again makes a new file
                }
                if ($stat['size'] === 0 || ($stat['mode'] & 0007) !== 0) {
                    self::share($this->folder, $this->folder . '/' . $name, 0600);
                }

                // One write in append mode: the system never mixes it with another writer's.
                return $stat['size'] + strlen($bytes) <= $limit && fwrite($file, $bytes) === strlen($bytes);
            } finally {
                fclose($file);
            }
        }

        return false;
    }

    /** @return resource|false */
    private function open(string $path)
    {
        // "e": a program the application starts must not inherit the file, and with it the lock.
        $file = fopen($path, 'abe');
        if ($file === false) {
            // Not only when the folder is missing: another process can make it in between.
            self::make($this->folder);
            $file = fopen($path, 'abe');
        }

        return $file;
    }

    private static function make(string $folder): void
    {
        $parent = dirname($folder);
        if (! is_dir($parent)) {
            self::make($parent);
        }
        if (mkdir($folder, 0700)) {
            self::share($parent, $folder, 0700);
        }
    }

    /**
     * Lets the users who share the application's storage share this too: cron or a container can run the application
     * as root and a deploy as its own user, while the web server is another one. Without this, the first to write would
     * keep the others out, and their messages would be lost without a trace.
     *
     * What was made gets the owner of the folder it is in, which only root can do, and its group. The group may
     * write when it may write there. Everybody else is always kept out.
     */
    private static function share(string $parent, string $made, int $mode): void
    {
        if (is_link($made)) {
            return;   // one of the other users put it there: what it points to is not ours to change
        }
        if (fileowner($parent) !== fileowner($made)) {
            lchown($made, fileowner($parent));
        }
        if (filegroup($parent) !== filegroup($made)) {
            lchgrp($made, filegroup($parent));
        }
        clearstatcache(true, $made);
        $isShared = filegroup($parent) === filegroup($made) && (fileperms($parent) & 0020) !== 0;
        chmod($made, $isShared ? $mode | ($mode >> 3) : $mode);
    }
}
