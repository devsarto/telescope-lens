<?php

namespace Lens\Laravel\Program;

/** The page where people read the code of the application, such as https://github.com/acme/shop. An issue links to it. */
final class Repository
{
    /** Where the page has the same address as the repository. Another server can be set with LENS_REPOSITORY. */
    private const HOSTS = '/^(?:[\w-]+\.)*(?:github|gitlab|bitbucket)(?:\.[\w-]+)+$/i';

    /** From the remote "origin" in .git/config, without the user and the password that can be in it. Null when that is not certain. */
    public static function of(string $folder): ?string
    {
        $file = $folder . '/.git/config';
        $text = @is_file($file) ? (string) @file_get_contents($file, false, null, 0, 64 * 1024) : '';
        if (preg_match('/^\s*\[remote "origin"\][^\[]*?^\s*url\s*=\s*"?([^\s"]+)/m', $text, $match) !== 1) {
            return null;
        }
        // https://user:word@host/a/b.git, ssh://git@host:22/a/b.git and git@host:a/b.git
        if (preg_match('~^(?:(?:https?|ssh|git)://(?:[^/]*@)?(?<host>[^/:@]+)(?::\d+)?/|(?:[^/@:]+@)?(?<short>[^/:@]+):/?)(?<path>[\w./-]+?)(?:\.git)?/?$~', $match[1], $of) !== 1) {
            return null;
        }
        $host = $of['host'] !== '' ? $of['host'] : $of['short'];
        $url  = "https://{$host}/" . trim($of['path'], '/');

        return preg_match(self::HOSTS, $host) === 1 && self::isPage($url) ? $url : null;
    }

    /** As lensd takes it. */
    public static function isPage(string $url): bool
    {
        return preg_match('~^https?://[A-Za-z\d._-]+(?::\d+)?(?:/[\w.@-]+){2,}/?$~D', $url) === 1 && ! str_contains($url, '..');
    }
}
