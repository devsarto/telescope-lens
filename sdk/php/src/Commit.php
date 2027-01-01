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

    /** @return ?string the whole hash, or null when it is not certain: a wrong commit is worse than none */
    public static function of(string $folder): ?string
    {
        try {
            $git  = $shared = $folder . '/.git';
            $head = self::read($git . '/HEAD');
            // In a worktree and a submodule .git is a file, which says where the folder is. Worktrees share their branches.
            if ($head === '' && preg_match('/^gitdir: (.+)/', self::read($git), $match) === 1) {
                $git    = self::path($folder, $match[1]);
                $head   = self::read($git . '/HEAD');
                $common = trim(self::read($git . '/commondir'));
                $shared = $common === '' ? $git : self::path($git, $common);
            }
            // REVISION, which Capistrano and Deployer write, can be an old one beside a .git that cannot be read. Of a
            // repository with "reftable" the branches are in no text file, and its HEAD says ".invalid".
            if (str_contains($head, '/.invalid') || ($head === '' && self::isAbsent($git))) {
                return self::hash(self::read($folder . '/REVISION'));
            }

            return self::isNewerThanCode($git) ? null : self::fromGit($shared, $head);
        } catch (Throwable) {
            return null;
        }
    }

    public static function isHash(string $text): bool
    {
        return preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/D', $text) === 1;
    }

    private static function fromGit(string $git, string $head): ?string
    {
        if (preg_match('/^ref: (refs\/.+)/', $head, $match) !== 1) {
            return self::hash($head);
        }
        $branch = "{$git}/{$match[1]}";

        // packed-refs can have an older commit of a branch that has its own file.
        return self::hash(self::read($branch)) ?? (self::isAbsent($branch) ? self::packed("{$git}/packed-refs", $match[1]) : null);
    }

    /**
     * With opcache.validate_timestamps=0 PHP runs the code that it has in memory until it is reloaded. After `git pull`
     * in the same folder the files name a commit that does not run yet. A folder that was cloned after PHP started is a
     * new release, whose code was never in memory. The log of HEAD has both: its first line is the clone, and it is
     * written each time the commit changes. .git/config does not do for the first: `git remote set-url` changes it too.
     */
    private static function isNewerThanCode(string $git): bool
    {
        $isOn = static fn (string $setting): bool => filter_var(ini_get("opcache.{$setting}"), FILTER_VALIDATE_BOOL);
        if ($isOn('validate_timestamps') || ! $isOn('enable') || (str_starts_with(PHP_SAPI, 'cli') && ! $isOn('enable_cli'))) {
            return false;
        }
        $status = @opcache_get_status(false);
        $memory = $status['opcache_statistics'] ?? null;
        if ($memory === null) {
            return true;   // opcache.restrict_api: nobody can tell
        }
        $loaded = max($memory['start_time'], $memory['last_restart_time']);
        $log    = $git . '/logs/HEAD';
        if (@is_file($log) && filemtime($log) <= $loaded) {
            return false;
        }

        return preg_match('/> (\d+) /', self::read($log), $cloned) !== 1 || $cloned[1] < $loaded;
    }

    /** Not there, and not only out of sight of this user. */
    private static function isAbsent(string $path): bool
    {
        for ($folder = dirname($path); ! @is_dir($folder) && $folder !== dirname($folder); $folder = dirname($folder));

        return ! @file_exists($path) && @is_executable($folder);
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
