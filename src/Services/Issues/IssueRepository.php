<?php

namespace DevSarto\TelescopeLens\Services\Issues;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

use Carbon\Carbon;
use DevSarto\TelescopeLens\Services\ReleaseResolver;
use DevSarto\TelescopeLens\Support\Like;
use DevSarto\TelescopeLens\Support\Timestamp;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Database\Query\Builder;

/**
 * Read side and lifecycle of issues: listing, detail, status changes, pruning.
 */
class IssueRepository
{
    use UsesTelescopeDatabase;

    public const SORTS = [
        'last_seen'   => 'last_seen_at',
        'first_seen'  => 'first_seen_at',
        'occurrences' => 'occurrences',
        'users'       => 'users_affected',
    ];

    public function __construct(private readonly ReleaseResolver $releases) {}

    /**
     * @param  array{status?: string, q?: string, sort?: string, environment?: string, page?: int, per_page?: int}  $filters
     * @return array{issues: list<array>, total: int, page: int, per_page: int, has_more: bool, counts: array<string, int>, environments: list<string>}
     */
    public function list(array $filters = []): array
    {
        $status  = (string) ($filters['status'] ?? IssueRecorder::STATUS_UNRESOLVED);
        $perPage = max(1, min((int) ($filters['per_page'] ?? 25), 100));
        $page    = max(1, (int) ($filters['page'] ?? 1));
        $sort    = self::SORTS[$filters['sort'] ?? 'last_seen'] ?? 'last_seen_at';

        $query = $this->filtered($filters);

        if (in_array($status, IssueRecorder::STATUSES, true)) {
            $query->where('status', $status);
        }

        $total = (clone $query)->count();
        $rows  = $query->orderByDesc($sort)->orderByDesc('id')
            ->skip(($page - 1) * $perPage)->take($perPage)
            ->get($this->listColumns());

        $trends = $this->hourlyTrends($rows->pluck('id')->all(), 24);

        return [
            'issues'   => $rows->map(fn ($row) => $this->format($row) + ['trend' => $trends[$row->id] ?? array_fill(0, 24, 0)])->all(),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'has_more' => $page * $perPage < $total,
            'counts'   => $this->counts($filters),
            'environments' => $this->environments(),
            'apps'         => $this->issues()->where('app', '!=', '')->distinct()->orderBy('app')->pluck('app')->all(),
            'assignees'    => $this->issues()->whereNotNull('assignee')->distinct()->orderBy('assignee')->pluck('assignee')->all(),
            'facets'       => $this->facets($filters, $status),
        ];
    }

    /**
     * How many issues each filter value would show, given the other filters: the counts
     * next to every option in the filter menus.
     *
     * @return array<string, array<string, int>>
     */
    public function facets(array $filters, string $status): array
    {
        $out = [];

        foreach (['level', 'type', 'environment', 'app', 'assignee'] as $facet) {
            $query = $this->filtered(array_merge($filters, [$facet => '']));
            if (in_array($status, IssueRecorder::STATUSES, true)) {
                $query->where('status', $status);
            }

            $column = $facet === 'assignee' ? DB::raw("coalesce(assignee, '') as value") : DB::raw("{$facet} as value");
            $rows   = $query->select($column, DB::raw('count(*) as n'))->groupBy($facet === 'assignee' ? 'assignee' : $facet)->get();

            $out[$facet] = [];
            foreach ($rows as $row) {
                $key = (string) $row->value;
                if ($facet === 'assignee' && $key === '') {
                    $key = 'none';
                }
                if ($facet === 'app' && $key === '') {
                    continue;
                }
                $out[$facet][$key] = ($out[$facet][$key] ?? 0) + (int) $row->n;
            }
            arsort($out[$facet]);
        }

        return $out;
    }

    /**
     * What to show before an issue is picked: the last 24 hours at a glance.
     *
     * @return array{events_24h: int, new_24h: int, regressed_24h: int, unresolved: int, by_level: array<string, int>, loudest: list<array>}
     */
    public function overview(array $filters = []): array
    {
        $since   = now()->subDay()->toDateTimeString();
        $open    = fn () => $this->filtered($filters)->where('status', IssueRecorder::STATUS_UNRESOLVED);
        $ids     = $this->filtered($filters)->select('id');
        $buckets = $this->telescopeQuery('telescope_lens_issue_stats')
            ->where('bucket', '>=', now()->startOfHour()->subHours(23)->toDateTimeString())
            ->whereIn('issue_id', $ids);

        $loudest = (clone $buckets)->select('issue_id', DB::raw('sum(count) as n'))->groupBy('issue_id')
            ->orderByDesc('n')->limit(5)->get();
        $rows = $this->issues()->whereIn('id', $loudest->pluck('issue_id')->all())->get(['id', 'exception_class', 'message', 'level', 'status', 'culprit', 'environment'])->keyBy('id');

        return [
            'events_24h'    => (int) (clone $buckets)->sum('count'),
            'new_24h'       => $this->filtered($filters)->where('first_seen_at', '>=', $since)->count(),
            'regressed_24h' => $this->filtered($filters)->where('regressed_at', '>=', $since)->count(),
            'unresolved'    => $open()->count(),
            // Every level, whatever the level filter, as in the filter menus: the bar shows
            // the spread and marks the level picked.
            'by_level'      => $this->filtered(array_merge($filters, ['level' => '']))
                ->where('status', IssueRecorder::STATUS_UNRESOLVED)
                ->select('level', DB::raw('count(*) as n'))->groupBy('level')->pluck('n', 'level')->map(fn ($n) => (int) $n)->all(),
            'loudest'       => $loudest->map(fn ($r) => isset($rows[$r->issue_id]) ? [
                'id'          => (int) $r->issue_id,
                'short_class' => class_basename(str_replace('\\', '/', (string) $rows[$r->issue_id]->exception_class)),
                'message'     => mb_substr((string) $rows[$r->issue_id]->message, 0, 140),
                'level'       => $rows[$r->issue_id]->level,
                'status'      => $rows[$r->issue_id]->status,
                'culprit'     => $rows[$r->issue_id]->culprit,
                'environment' => $rows[$r->issue_id]->environment,
                'events_24h'  => (int) $r->n,
            ] : null)->filter()->values()->all(),
        ];
    }

    /** @return list<string> Environments that have issues (one Telescope database may serve several). */
    public function environments(): array
    {
        return $this->issues()->distinct()->orderBy('environment')->pluck('environment')->all();
    }

    /**
     * Applies one action to several issues.
     *
     * @param  list<int>  $ids
     * @param  string     $action  resolved | ignored | unresolved | delete
     * @return int  Issues affected.
     */
    public function bulk(array $ids, string $action, ?string $by = null): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($id) => $id > 0)));
        if ($ids === []) {
            return 0;
        }

        if ($action === 'delete') {
            return $this->delete($ids);
        }

        $done = 0;
        foreach ($ids as $id) {
            $done += $this->setStatus($id, $action, $by) !== null ? 1 : 0;
        }

        return $done;
    }

    /** Everything the list can be narrowed by, except the status tab. */
    private function filtered(array $filters): Builder
    {
        $query = $this->issues();

        if (! empty($filters['environment'])) {
            $query->where('environment', (string) $filters['environment']);
        }

        foreach (['app', 'level', 'type'] as $column) {
            if (isset($filters[$column]) && (string) $filters[$column] !== '') {
                $query->where($column, (string) $filters[$column]);
            }
        }

        if (isset($filters['assignee']) && (string) $filters['assignee'] !== '') {
            $filters['assignee'] === 'none'
                ? $query->whereNull('assignee')
                : $query->where('assignee', (string) $filters['assignee']);
        }

        if (isset($filters['handled']) && in_array((string) $filters['handled'], ['yes', 'no'], true)) {
            $query->where('handled', $filters['handled'] === 'yes');
        }

        // tag=key:value — issues that have had at least one occurrence with that tag.
        if (! empty($filters['tag']) && str_contains((string) $filters['tag'], ':')) {
            [$key, $value] = explode(':', (string) $filters['tag'], 2);
            $query->whereIn('id', $this->telescopeQuery('telescope_lens_issue_tags')
                ->where('tag_key', $key)->where('tag_value', $value)->select('issue_id'));
        }

        $term = trim((string) ($filters['q'] ?? ''));
        if ($term !== '') {
            $query->where(function (Builder $q) use ($term) {
                foreach (['exception_class', 'message', 'culprit', 'file'] as $column) {
                    Like::contains($q, $column, $term, 'or');
                }
            });
        }

        return $query;
    }

    public function connectionName(): string
    {
        return $this->getTelescopeConnection();
    }

    /** Raw row, or null. */
    public function findRow(int $id): ?object
    {
        return $this->issues()->where('id', $id)->first();
    }

    /** Full detail: snapshot of the latest occurrence, trends and recent occurrences. */
    public function find(int $id): ?array
    {
        $row = $this->findRow($id);
        if ($row === null) {
            return null;
        }

        $events = $this->telescopeQuery('telescope_lens_issue_events')
            ->where('issue_id', $id)
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        // Occurrences link to their Telescope batch only while Telescope still has the entry.
        $uuids = $events->pluck('entry_uuid')->filter()->values()->all();
        $alive = $uuids === [] ? [] : $this->telescopeQuery()
            ->whereIn('uuid', $uuids)
            ->pluck('uuid')
            ->flip()
            ->all();

        return $this->format($row) + [
            'tags'           => $this->tagDistribution($id),
            'repository'     => $this->repository($row),
            'external_url'   => $row->external_url ?? null,
            'sample'         => json_decode((string) $row->sample, true) ?: null,
            'ai_analysis'    => $row->ai_analysis,
            'ai_analysed_at' => $this->iso($row->ai_analysed_at),
            'hourly'         => $this->hourlyTrends([$id], 24)[$id] ?? array_fill(0, 24, 0),
            // Start of the first hourly bucket, so the chart labels follow the server's hours.
            'hourly_from'    => now()->startOfHour()->subHours(23)->toIso8601String(),
            'daily'          => $this->dailyTrend($id, 14),
            'events'         => $events->map(fn ($e) => [
                'entry_uuid'  => $e->entry_uuid,
                'event_id'    => $e->event_id ?? null,
                'level'       => $e->level ?? null,
                'handled'     => isset($e->handled) ? (bool) $e->handled : null,
                'tags'        => ! empty($e->tags) ? (json_decode((string) $e->tags, true) ?: []) : [],
                'batch_id'    => $e->batch_id,
                'user_id'     => $e->user_key,
                'release'     => $e->release,
                'culprit'     => $e->culprit,
                'message'     => $e->message,
                'occurred_at' => $this->iso($e->occurred_at),
                'in_telescope' => isset($alive[$e->entry_uuid]),
            ])->all(),
        ];
    }

    /**
     * How often each tag value was seen on this issue, most frequent first.
     *
     * @return array<string, list<array{value: string, times: int, share: int}>>
     */
    public function tagDistribution(int $id): array
    {
        $byKey = [];
        foreach ($this->telescopeQuery('telescope_lens_issue_tags')->where('issue_id', $id)->orderByDesc('times')->limit(300)->get() as $row) {
            $byKey[$row->tag_key][] = ['value' => $row->tag_value, 'times' => (int) $row->times];
        }

        foreach ($byKey as $key => $values) {
            $total       = max(1, array_sum(array_column($values, 'times')));
            $byKey[$key] = array_map(fn ($v) => $v + ['share' => (int) round($v['times'] / $total * 100)], array_slice($values, 0, 8));
        }

        ksort($byKey);

        return $byKey;
    }

    /**
     * Where the application's source can be read online, so a stack frame can link to it.
     *
     * @return array{template: string, ref: string}|null  Template placeholders: {ref}, {file}, {line}.
     */
    public function repository(object $row): ?array
    {
        $url = rtrim((string) config('telescope-lens.source.repository_url', ''), '/');
        if ($url === '') {
            return null;
        }

        $template = match (true) {
            str_contains($url, 'bitbucket.') => $url . '/src/{ref}/{file}#lines-{line}',
            str_contains($url, 'gitlab')     => $url . '/-/blob/{ref}/{file}#L{line}',
            default                          => $url . '/blob/{ref}/{file}#L{line}',
        };

        // A release that looks like a commit points at the code that actually ran.
        $release = (string) ($row->last_release ?? '');
        $ref     = preg_match('/^[0-9a-f]{7,40}$/i', $release) === 1
            ? $release
            : (string) config('telescope-lens.source.repository_ref', 'main');

        return ['template' => $template, 'ref' => $ref];
    }

    /**
     * Resolve, ignore or reopen an issue.
     *
     * @param  string|null  $by             Who did it (e-mail, "mcp", …) — recorded on resolve.
     * @param  bool         $inNextRelease  Resolve "in the next release": occurrences from the
     *                                      release that is live now will not reopen it.
     */
    public function setStatus(int $id, string $status, ?string $by = null, bool $inNextRelease = false): ?array
    {
        if (! in_array($status, IssueRecorder::STATUSES, true)) {
            throw new \InvalidArgumentException('status must be one of: ' . implode(', ', IssueRecorder::STATUSES));
        }

        $update = ['status' => $status, 'updated_at' => now()->toDateTimeString()];

        if ($status === IssueRecorder::STATUS_RESOLVED) {
            $update += [
                'resolved_at'         => now()->toDateTimeString(),
                'resolved_by'         => $by !== null ? mb_substr($by, 0, 100) : null,
                'resolved_in_release' => $this->releases->current(),
                // "Regression" describes the current open spell; resolving ends it.
                'regressed_at'        => null,
                // Without a known release there is no "next" one to wait for.
                'resolve_in_next_release' => $inNextRelease && $this->releases->current() !== null,
            ];
        } elseif ($status === IssueRecorder::STATUS_UNRESOLVED) {
            $update += ['resolved_at' => null, 'resolved_by' => null, 'resolved_in_release' => null, 'resolve_in_next_release' => false];
        }

        // A plain status change ends any snooze condition.
        $update += ['snooze_until' => null, 'snooze_until_count' => null, 'snooze_until_users' => null];

        if ($this->issues()->where('id', $id)->update($update) === 0 && $this->findRow($id) === null) {
            return null;
        }

        try {
            $this->telescopeQuery('telescope_lens_issue_activity')->insert([
                'issue_id'   => $id,
                'actor'      => $by !== null ? mb_substr($by, 0, 150) : null,
                'action'     => $status === IssueRecorder::STATUS_UNRESOLVED ? 'reopened' : $status,
                'data'       => ! empty($update['resolve_in_next_release']) ? json_encode(['in_next_release' => true]) : null,
                'created_at' => now()->toDateTimeString(),
            ]);
        } catch (\Throwable) {
            // History is a convenience; the status is already changed.
        }

        return $this->format($this->findRow($id));
    }

    public function saveAnalysis(int $id, string $analysis): void
    {
        $this->issues()->where('id', $id)->update([
            'ai_analysis'    => $analysis,
            'ai_analysed_at' => now()->toDateTimeString(),
        ]);
    }

    /**
     * Issues per status. Given the list's filters, the numbers on the status tabs match
     * what each tab would show.
     *
     * @return array<string, int>
     */
    public function counts(array $filters = []): array
    {
        $counts = array_fill_keys(IssueRecorder::STATUSES, 0);

        foreach ($this->filtered($filters)->selectRaw('status, COUNT(*) as total')->groupBy('status')->get() as $row) {
            if (isset($counts[$row->status])) {
                $counts[$row->status] = (int) $row->total;
            }
        }

        return $counts;
    }

    /**
     * Deletes resolved / ignored issues that have not been seen for a while,
     * and hourly trend rows past their retention. Open issues are never pruned.
     *
     * @return array{issues: int, stats: int}
     */
    public function prune(int $resolvedDays, int $statsDays): array
    {
        $deletedIssues = 0;

        if ($resolvedDays > 0) {
            $ids = $this->issues()
                ->whereIn('status', [IssueRecorder::STATUS_RESOLVED, IssueRecorder::STATUS_IGNORED])
                ->where('last_seen_at', '<', now()->subDays($resolvedDays)->toDateTimeString())
                ->pluck('id');

            foreach ($ids->chunk(500) as $chunk) {
                $deletedIssues += $this->delete($chunk->all());
            }
        }

        $performanceDays = max(1, (int) config('telescope-lens.performance.retention_days', 14));
        foreach ([\DevSarto\TelescopeLens\Services\Performance\PerformanceReport::class, \DevSarto\TelescopeLens\Services\Performance\JobsReport::class, \DevSarto\TelescopeLens\Services\Performance\WorkReport::class] as $report) {
            try {
                app($report)->prune($performanceDays);
            } catch (\Throwable) {
                // Not migrated yet.
            }
        }

        try {
            app(\DevSarto\TelescopeLens\Services\Alerts\AlertHistory::class)->prune(max(1, (int) config('telescope-lens.alerts.history_days', 30)));
        } catch (\Throwable) {
            // Not migrated yet.
        }

        // Ids kept for retry safety only need to outlive the spool.
        $this->telescopeQuery('telescope_lens_seen_events')
            ->where('seen_at', '<', now()->subDays(8)->toDateTimeString())->delete();

        $deletedStats = $statsDays > 0
            ? $this->telescopeQuery('telescope_lens_issue_stats')
                ->where('bucket', '<', now()->subDays($statsDays)->startOfHour()->toDateTimeString())
                ->delete()
            : 0;

        return ['issues' => $deletedIssues, 'stats' => $deletedStats];
    }

    /** @param list<int> $ids */
    public function delete(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        $tables = [
            'telescope_lens_issue_events', 'telescope_lens_issue_users', 'telescope_lens_issue_stats',
            'telescope_lens_issue_tags', 'telescope_lens_issue_activity', 'telescope_lens_merged_fingerprints',
            'telescope_lens_alert_log',
        ];
        // Added in 1.2: an application that has not migrated yet can still delete and prune.
        if (Schema::connection($this->getTelescopeConnection())->hasTable('telescope_lens_ticket_deliveries')) {
            $tables[] = 'telescope_lens_ticket_deliveries';
        }

        foreach ($tables as $table) {
            $this->telescopeQuery($table)->whereIn('issue_id', $ids)->delete();
        }

        return $this->issues()->whereIn('id', $ids)->delete();
    }

    public function format(object $row): array
    {
        $class = (string) $row->exception_class;
        $pos   = strrpos($class, '\\');

        return [
            'id'                  => (int) $row->id,
            'status'              => $row->status,
            'environment'         => $row->environment,
            'app'                 => (string) ($row->app ?? ''),
            'type'                => (string) ($row->type ?? 'exception'),
            'level'               => (string) ($row->level ?? 'error'),
            'handled'             => isset($row->handled) ? (bool) $row->handled : null,
            'assignee'            => $row->assignee ?? null,
            'snoozed'             => $row->status === IssueRecorder::STATUS_IGNORED
                && (($row->snooze_until ?? null) !== null || ($row->snooze_until_count ?? null) !== null || ($row->snooze_until_users ?? null) !== null)
                ? array_filter([
                    'until'       => $this->iso($row->snooze_until ?? null),
                    'occurrences' => isset($row->snooze_until_count) ? (int) $row->snooze_until_count : null,
                    'users'       => isset($row->snooze_until_users) ? (int) $row->snooze_until_users : null,
                ], fn ($v) => $v !== null)
                : null,
            'resolve_in_next_release' => ! empty($row->resolve_in_next_release),
            'exception_class'     => $class,
            'short_class'         => $pos === false ? $class : substr($class, $pos + 1),
            'message'             => $row->message,
            'file'                => $row->file,
            'line'                => $row->line !== null ? (int) $row->line : null,
            'culprit'             => $row->culprit,
            'occurrences'         => (int) $row->occurrences,
            'users_affected'      => (int) $row->users_affected,
            'first_seen_at'       => $this->iso($row->first_seen_at),
            'last_seen_at'        => $this->iso($row->last_seen_at),
            'first_release'       => $row->first_release,
            'last_release'        => $row->last_release,
            'resolved_at'         => $this->iso($row->resolved_at),
            'resolved_by'         => $row->resolved_by,
            'resolved_in_release' => $row->resolved_in_release,
            'regressed_at'        => $this->iso($row->regressed_at),
            'regressions'         => (int) $row->regressions,
            'is_new'              => Carbon::parse($row->first_seen_at)->gt(now()->subDay()),
            'is_regression'       => $row->status === IssueRecorder::STATUS_UNRESOLVED && $row->regressed_at !== null,
            'last_batch_id'       => $row->last_batch_id,
            'last_entry_uuid'     => $row->last_entry_uuid,
            'has_analysis'        => ! empty($row->ai_analysed_at),
        ];
    }

    /**
     * Occurrences per hour for the last $hours hours, oldest first, one array per issue.
     *
     * @param  list<int>  $issueIds
     * @return array<int, list<int>>
     */
    private function hourlyTrends(array $issueIds, int $hours): array
    {
        if ($issueIds === []) {
            return [];
        }

        $start = now()->startOfHour()->subHours($hours - 1);
        $slots = [];
        for ($i = 0; $i < $hours; $i++) {
            $slots[$start->copy()->addHours($i)->format('Y-m-d H')] = $i;
        }

        $trends = array_fill_keys($issueIds, array_fill(0, $hours, 0));
        $rows   = $this->telescopeQuery('telescope_lens_issue_stats')
            ->whereIn('issue_id', $issueIds)
            ->where('bucket', '>=', $start->toDateTimeString())
            ->get();

        foreach ($rows as $row) {
            $slot = $slots[substr((string) $row->bucket, 0, 13)] ?? null;
            if ($slot !== null) {
                $trends[$row->issue_id][$slot] += (int) $row->count;
            }
        }

        return $trends;
    }

    /** @return list<array{date: string, count: int}> Oldest first. */
    private function dailyTrend(int $issueId, int $days): array
    {
        $start = now()->startOfDay()->subDays($days - 1);
        $byDay = [];
        for ($i = 0; $i < $days; $i++) {
            $byDay[$start->copy()->addDays($i)->format('Y-m-d')] = 0;
        }

        $rows = $this->telescopeQuery('telescope_lens_issue_stats')
            ->where('issue_id', $issueId)
            ->where('bucket', '>=', $start->toDateTimeString())
            ->get();

        foreach ($rows as $row) {
            $day = substr((string) $row->bucket, 0, 10);
            if (isset($byDay[$day])) {
                $byDay[$day] += (int) $row->count;
            }
        }

        return array_map(fn ($date, $count) => ['date' => $date, 'count' => $count], array_keys($byDay), $byDay);
    }

    private function issues(): Builder
    {
        return $this->telescopeQuery('telescope_lens_issues');
    }

    /** Everything except the two large text columns. */
    private function listColumns(): array
    {
        return [
            'id', 'status', 'environment', 'app', 'type', 'level', 'handled', 'assignee',
            'snooze_until', 'snooze_until_count', 'snooze_until_users', 'resolve_in_next_release',
            'exception_class', 'message', 'file', 'line', 'culprit',
            'occurrences', 'users_affected', 'first_seen_at', 'last_seen_at', 'first_release', 'last_release',
            'resolved_at', 'resolved_by', 'resolved_in_release', 'regressed_at', 'regressions',
            'last_batch_id', 'last_entry_uuid', 'ai_analysed_at',
        ];
    }

    /** Timestamps are stored in the application timezone; send them out unambiguous. */
    public function iso(mixed $value): ?string
    {
        return Timestamp::iso($value);
    }
}
