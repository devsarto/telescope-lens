<?php

namespace DevSarto\TelescopeLens\Services\Integrations;

use DevSarto\TelescopeLens\Jobs\CreateTicketJob;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Opens a Jira bug (or GitHub issue) by itself when a serious enough issue appears,
 * and comments on that ticket when the issue comes back after being resolved.
 *
 *   TELESCOPE_LENS_JIRA_AUTO=high    crashes, critical logs and unhandled exceptions
 *                            medium  the above plus every other error
 *                            all     everything, warnings and performance issues included
 *                            off     never (the default)
 *
 * Production only unless TELESCOPE_LENS_JIRA_AUTO_ENVIRONMENTS says otherwise, one ticket
 * per issue, and at most `integrations.auto_max_per_hour` new tickets an hour so an
 * incident cannot flood the board.
 */
class AutoTicketer
{
    use UsesTelescopeDatabase;

    public const LEVELS = ['off', 'high', 'medium', 'all'];

    /** fatal and the louder log levels; anything unhandled counts as high as well. */
    private const HIGH_LEVELS = ['fatal', 'emergency', 'alert', 'critical'];

    /**
     * How serious an issue is, on the same scale as the setting.
     *
     * @return 'high'|'medium'|'low'
     */
    public static function severity(object $issue): string
    {
        $level = strtolower((string) ($issue->level ?? 'error'));

        if (in_array($level, self::HIGH_LEVELS, true)) {
            return 'high';
        }
        if (($issue->type ?? 'exception') === 'exception' && isset($issue->handled) && $issue->handled !== null && ! (bool) $issue->handled) {
            return 'high';
        }

        return $level === 'error' ? 'medium' : 'low';
    }

    public static function meets(string $severity, string $threshold): bool
    {
        return match ($threshold) {
            'high'   => $severity === 'high',
            'medium' => in_array($severity, ['high', 'medium'], true),
            'all'    => true,
            default  => false,
        };
    }

    /** The trackers that open tickets by themselves, and how serious an issue must be. */
    public function targets(): array
    {
        $out = [];
        foreach (['jira', 'github'] as $target) {      // Jira first: with both on, the bug goes there
            $level = strtolower((string) config("telescope-lens.integrations.{$target}.auto", 'off'));
            if (in_array($level, ['high', 'medium', 'all'], true) && app(TicketCreator::class)->configured($target)) {
                $out[$target] = $level;
            }
        }

        return $out;
    }

    /**
     * An occurrence was recorded and alerts are on: open or update tickets as needed.
     * Never throws, never calls the tracker itself; a queued job does.
     *
     * @param  object  $issue  The issue row before this occurrence (id, level, type, handled, environment, external_url).
     */
    public function consider(object $issue, bool $isNew, bool $regressed): void
    {
        if (! $isNew && ! $regressed) {
            return;
        }

        try {
            $targets = $this->targets();
            if ($targets === [] || ! $this->environmentAllowed((string) ($issue->environment ?? ''))) {
                return;
            }

            $severity = self::severity($issue);
            $linked   = (string) ($issue->external_url ?? '');

            foreach ($targets as $target => $threshold) {
                if (! self::meets($severity, $threshold)) {
                    continue;
                }

                if ($linked !== '') {
                    // Already has a ticket: only say that it is back.
                    if ($regressed && TicketCreator::targetOf($linked) === $target) {
                        CreateTicketJob::dispatch((int) $issue->id, $target, 'regression', regression: (int) $issue->regressions + 1);
                    }

                    continue;
                }

                // A new issue, or a regression of one nobody ticketed yet.
                if ($this->claim((int) $issue->id, $target) && $this->withinHourlyCap($target)) {
                    CreateTicketJob::dispatch((int) $issue->id, $target, 'create');
                }
                break;   // one ticket per issue, in the first tracker that wants it
            }
        } catch (\Throwable $e) {
            Log::warning('telescope-lens: could not consider an automatic ticket', ['issue_id' => $issue->id ?? null, 'exception' => $e->getMessage(), 'telescope_lens' => true]);
        }
    }

    private function environmentAllowed(string $environment): bool
    {
        $allowed = config('telescope-lens.integrations.auto_environments', ['production']);
        $allowed = is_string($allowed) ? explode(',', $allowed) : (array) $allowed;
        $allowed = array_values(array_filter(array_map('trim', $allowed)));

        return in_array('*', $allowed, true) || in_array($environment, $allowed, true);
    }

    /** Two requests recording the same new issue at once must not open two tickets. */
    private function claim(int $issueId, string $target): bool
    {
        return Cache::add("telescope-lens:ticket:{$target}:{$issueId}", 1, now()->addMinutes(10));
    }

    private function withinHourlyCap(string $target): bool
    {
        $max = (int) config('telescope-lens.integrations.auto_max_per_hour', 10);
        if ($max <= 0) {
            return true;
        }

        $key = "telescope-lens:ticket:{$target}:hour:" . now()->format('YmdH');
        Cache::add($key, 0, now()->addHours(2));
        $n = (int) Cache::increment($key);

        if ($n === $max + 1) {
            Log::warning("telescope-lens: {$max} automatic {$target} tickets this hour; new issues past that get none (use the button on the issue)", ['telescope_lens' => true]);
        }

        return $n <= $max;
    }
}
