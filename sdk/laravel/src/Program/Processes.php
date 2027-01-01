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
