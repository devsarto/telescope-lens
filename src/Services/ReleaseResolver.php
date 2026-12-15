<?php

namespace DevSarto\TelescopeLens\Services;

/**
 * Resolves the identifier of the code currently running, so issues can record
 * the release they first appeared in and the release they came back in.
 *
 * Order: `telescope-lens.release` (set TELESCOPE_LENS_RELEASE in your deploy
 * script) and then the short git commit read straight from `.git`, without
 * shelling out. Returns null when neither is available.
 */
class ReleaseResolver
{
    private bool $resolved = false;
    private ?string $release = null;

    public function current(): ?string
    {
        if (! $this->resolved) {
            $configured     = trim((string) config('telescope-lens.release', ''));
            $this->release  = $configured !== '' ? mb_substr($configured, 0, 100) : $this->fromGit();
            $this->resolved = true;
        }

        return $this->release;
    }

    /** Forget the memoised value (long-lived workers, tests). */
    public function flush(): void
    {
        $this->resolved = false;
        $this->release  = null;
    }

    private function fromGit(): ?string
    {
        try {
            $gitDir = base_path('.git');
            if (! is_dir($gitDir) || ! is_readable($gitDir . '/HEAD')) {
                return null;
            }

            $head = trim((string) @file_get_contents($gitDir . '/HEAD'));
            if ($head === '') {
                return null;
            }

            if (! str_starts_with($head, 'ref:')) {
                return $this->short($head);
            }

            $ref = trim(substr($head, 4));
            if (is_readable($gitDir . '/' . $ref)) {
                return $this->short(trim((string) @file_get_contents($gitDir . '/' . $ref)));
            }

            if (is_readable($gitDir . '/packed-refs')) {
                foreach (file($gitDir . '/packed-refs', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                    if (str_ends_with($line, ' ' . $ref)) {
                        return $this->short(strtok($line, ' ') ?: '');
                    }
                }
            }
        } catch (\Throwable) {
            // Release is a nice-to-have; never let it break recording.
        }

        return null;
    }

    private function short(string $sha): ?string
    {
        return preg_match('/^[0-9a-f]{7,64}$/i', $sha) === 1 ? substr($sha, 0, 12) : null;
    }
}
