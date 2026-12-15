<?php

namespace DevSarto\TelescopeLens\Services\Alerts;

use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

/** The daily or weekly summary: what is new, what came back, what is loudest. */
class DigestBuilder
{
    use UsesTelescopeDatabase;

    /** @return array{event: string, headline: string, text: string, stats: array} */
    public function build(string $period = 'daily'): array
    {
        $days  = $period === 'weekly' ? 7 : 1;
        $since = now()->subDays($days)->toDateTimeString();
        $label = $period === 'weekly' ? 'this week' : 'in the last 24 hours';

        $issues = fn () => $this->telescopeQuery('telescope_lens_issues');

        $new        = $issues()->where('first_seen_at', '>=', $since)->count();
        $regressed  = $issues()->where('regressed_at', '>=', $since)->count();
        $open       = $issues()->where('status', 'unresolved')->count();
        $resolved   = $issues()->where('resolved_at', '>=', $since)->count();
        $events     = (int) $this->telescopeQuery('telescope_lens_issue_stats')->where('bucket', '>=', $since)->sum('count');

        $top = $this->telescopeQuery('telescope_lens_issue_stats as s')
            ->join('telescope_lens_issues as i', 'i.id', '=', 's.issue_id')
            ->where('s.bucket', '>=', $since)->where('i.status', 'unresolved')
            ->groupBy('i.id', 'i.exception_class', 'i.message', 'i.users_affected')
            ->selectRaw('i.id, i.exception_class, i.message, i.users_affected, SUM(s.count) as total')
            ->orderByDesc('total')->limit(5)->get();

        $lines = [
            "{$events} occurrences {$label}: {$new} new issue(s), {$regressed} regression(s), {$resolved} resolved. {$open} open in total.",
        ];

        if ($top->isNotEmpty()) {
            $lines[] = '';
            $lines[] = 'Loudest open issues:';
            foreach ($top as $row) {
                $class   = substr((string) strrchr('\\' . $row->exception_class, '\\'), 1);
                $message = mb_substr(trim((string) $row->message), 0, 90);
                $lines[] = sprintf('  #%d %s — %s (%s×, %d user(s))', $row->id, $class, $message, number_format((int) $row->total), (int) $row->users_affected);
            }
        }

        return [
            'event'    => 'digest.' . $period,
            'headline' => ($period === 'weekly' ? 'Weekly' : 'Daily') . " digest — {$new} new, {$regressed} back",
            'text'     => implode("\n", $lines),
            'key'      => $period . ':' . now()->format('Y-m-d'),
            'stats'    => compact('events', 'new', 'regressed', 'resolved', 'open'),
        ];
    }
}
