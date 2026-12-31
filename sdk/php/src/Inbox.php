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
                if (($stat['mode'] & 0077) !== 0) {
                    chmod($this->folder . '/' . $name, 0600);
                }
                if ($stat['size'] === 0) {
                    self::giveToOwnerOf($this->folder, $this->folder . '/' . $name);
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
            self::giveToOwnerOf($parent, $folder);
        }
    }

    /**
     * Cron or a container can run the application as root, and the web server as another user. Without
     * this, root's files would keep the web server out, and its messages would be lost without a trace.
     * For any other user it does nothing: only root can give files away.
     */
    private static function giveToOwnerOf(string $parent, string $made): void
    {
        $owner = fileowner($parent);
        if ($owner !== false && $owner !== fileowner($made)) {
            lchown($made, $owner);   // not chown: that would follow a link the other user put there
        }
    }
}
