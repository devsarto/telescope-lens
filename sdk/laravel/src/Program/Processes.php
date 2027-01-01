<?php

namespace Lens\Laravel\Program;

/** What runs on this server, as Linux shows it to every user. In a container: only what runs in it. */
final class Processes
{
    /** @return iterable<int, list<string>> the command of each process, by its id */
    public static function all(): iterable
    {
        foreach (scandir('/proc') as $name) {
            if (ctype_digit($name) && ($words = self::words((int) $name)) !== []) {
                yield (int) $name => $words;
            }
        }
    }

    /** @return list<string> none when it has ended. Empty words at the end are left out */
    public static function words(int $id): array
    {
        $text = (string) @file_get_contents("/proc/{$id}/cmdline");

        return $text === '' ? [] : explode("\0", rtrim($text, "\0"));
    }

    /** Whether it waits for connections on this port. Null when that cannot be seen: it belongs to another user. */
    public static function listens(int $id, int $port): ?bool
    {
        if (($files = @scandir("/proc/{$id}/fd")) === false) {
            return null;
        }
        $sockets = [];
        foreach ($files as $file) {
            $sockets[] = @readlink("/proc/{$id}/fd/{$file}");
        }
        // Of each connection: a number, the own address and port, the other one, and the state, where 0A is listening. The tenth is its socket.
        foreach ([...@file("/proc/{$id}/net/tcp") ?: [], ...@file("/proc/{$id}/net/tcp6") ?: []] as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (str_ends_with($parts[1], sprintf(':%04X', $port)) && $parts[3] === '0A' && in_array("socket:[{$parts[9]}]", $sockets, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return ?array{user: int, groups: list<int>} the first group is its own. Null when it has ended */
    public static function rights(int $id): ?array
    {
        $text = (string) @file_get_contents("/proc/{$id}/status");
        // Each has four: the second is the one that counts.
        if (preg_match('/^Uid:\s+\d+\s+(\d+).*^Gid:\s+\d+\s+(\d+).*^Groups:([\d \t]*)$/ms', $text, $found) !== 1) {
            return null;
        }

        return ['user' => (int) $found[1], 'groups' => array_map(intval(...), [$found[2], ...preg_split('/\s+/', $found[3], -1, PREG_SPLIT_NO_EMPTY)])];
    }
}
