<?php

namespace Lens;

use Throwable;

/**
 * The Git commit of an application, read from files: Git itself is often not on a server, and would take longer.
 * Read it when a process starts. After a deploy the files say what is new, and the process still runs what was there.
 */
final class Commit
{
    private const MAX_LINES = 10_000;   // of packed-refs, where branches come before tags

    /** @return ?string the whole hash, or null when the folder does not say */
    public static function of(string $folder): ?string
    {
        try {
            // Capistrano and Deployer write REVISION, where there is no .git.
            return self::fromGit($folder) ?? self::hash(self::read($folder . '/REVISION'));
        } catch (Throwable) {
            return null;
        }
    }

    public static function isHash(string $text): bool
    {
        return preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/D', $text) === 1;
    }

    private static function fromGit(string $folder): ?string
    {
        $own  = $shared = $folder . '/.git';
        $head = self::read($own . '/HEAD');
        // In a worktree and a submodule .git is a file, which says where the folder is. Worktrees share their branches.
        if ($head === '' && preg_match('/^gitdir: (.+)/', self::read($own), $match) === 1) {
            $own    = self::path($folder, $match[1]);
            $common = trim(self::read($own . '/commondir'));
            $shared = $common === '' ? $own : self::path($own, $common);
            $head   = self::read($own . '/HEAD');
        }
        if (preg_match('/^ref: (refs\/.+)/', $head, $match) !== 1) {
            return self::hash($head);
        }

        return self::hash(self::read("{$shared}/{$match[1]}")) ?? self::packed("{$shared}/packed-refs", $match[1]);
    }

    /** `git gc` moves the branches to one file. It can be long: not more of it is read than needed. */
    private static function packed(string $file, string $ref): ?string
    {
        $lines = @is_file($file) ? @fopen($file, 'r') : false;
        for ($i = 0; $lines !== false && $i < self::MAX_LINES && ($line = fgets($lines, 5000)) !== false; $i++) {
            if (str_ends_with($line, " {$ref}\n")) {
                return self::hash(strtok($line, ' '));
            }
        }

        return null;
    }

    private static function path(string $from, string $path): string
    {
        return $path[0] === '/' ? $path : "{$from}/{$path}";
    }

    private static function hash(string $text): ?string
    {
        $text = trim($text);

        return self::isHash($text) ? $text : null;
    }

    private static function read(string $file): string
    {
        return @is_file($file) ? (string) @file_get_contents($file, false, null, 0, 5000) : '';
    }
}
