<?php

namespace DevSarto\TelescopeLens\Services\Issues;

use Carbon\Carbon;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Support\Facades\DB;

/**
 * What people do with an issue beyond resolving it: assign it, discuss it,
 * snooze it, merge duplicates. Every action leaves a line in the issue's history.
 */
class IssueWorkflow
{
    use UsesTelescopeDatabase;

    public function __construct(private readonly IssueRepository $issues) {}

    public function assign(int $id, ?string $assignee, ?string $by = null): bool
    {
        $assignee = $assignee !== null && trim($assignee) !== '' ? mb_substr(trim($assignee), 0, 150) : null;

        if ($this->table()->where('id', $id)->update(['assignee' => $assignee, 'updated_at' => $this->now()]) === 0
            && $this->issues->findRow($id) === null) {
            return false;
        }

        $this->log($id, $assignee === null ? 'unassigned' : 'assigned', $by, data: ['assignee' => $assignee]);

        return true;
    }

    public function comment(int $id, string $body, ?string $by = null): ?array
    {
        $body = trim($body);
        if ($body === '' || $this->issues->findRow($id) === null) {
            return null;
        }

        return $this->log($id, 'comment', $by, mb_substr($body, 0, 5000));
    }

    /**
     * Ignore the issue until something changes.
     *
     * @param  array{until?: string|null, occurrences?: int|null, users?: int|null}  $conditions
     *         `occurrences` and `users` both mean "this many more" than now; both are stored as totals.
     */
    public function snooze(int $id, array $conditions, ?string $by = null): bool
    {
        $row = $this->issues->findRow($id);
        if ($row === null) {
            return false;
        }

        $until = ! empty($conditions['until']) ? Carbon::parse($conditions['until'])->toDateTimeString() : null;
        $more  = isset($conditions['occurrences']) && (int) $conditions['occurrences'] > 0 ? (int) $conditions['occurrences'] : null;
        $moreUsers = isset($conditions['users']) && (int) $conditions['users'] > 0 ? (int) $conditions['users'] : null;

        $this->table()->where('id', $id)->update([
            'status'             => IssueRecorder::STATUS_IGNORED,
            'snooze_until'       => $until,
            'snooze_until_count' => $more !== null ? (int) $row->occurrences + $more : null,
            'snooze_until_users' => $moreUsers !== null ? (int) $row->users_affected + $moreUsers : null,
            'updated_at'         => $this->now(),
        ]);

        $this->log($id, 'snoozed', $by, data: array_filter(['until' => $until, 'more_occurrences' => $more, 'more_users' => $moreUsers]));

        return true;
    }

    /** Issues snoozed until a date that has passed go back to unresolved, even with no new occurrence. */
    public function wakeExpiredSnoozes(): int
    {
        $ids = $this->table()->where('status', IssueRecorder::STATUS_IGNORED)
            ->whereNotNull('snooze_until')->where('snooze_until', '<=', $this->now())->pluck('id');

        foreach ($ids as $id) {
            $this->table()->where('id', $id)->update([
                'status' => IssueRecorder::STATUS_UNRESOLVED, 'snooze_until' => null,
                'snooze_until_count' => null, 'snooze_until_users' => null, 'updated_at' => $this->now(),
            ]);
            $this->log((int) $id, 'unsnoozed', null, data: ['reason' => 'the snooze period ended']);
        }

        return $ids->count();
    }

    /**
     * Folds duplicate issues into one. Their history moves to the target, and their
     * fingerprints are remembered so future occurrences are counted there too.
     *
     * @param  list<int>  $sourceIds
     * @return int  Issues merged.
     */
    public function merge(int $targetId, array $sourceIds, ?string $by = null): int
    {
        $target = $this->issues->findRow($targetId);
        if ($target === null) {
            return 0;
        }

        $merged = 0;

        foreach (array_unique(array_map('intval', $sourceIds)) as $sourceId) {
            $source = $sourceId !== $targetId ? $this->issues->findRow($sourceId) : null;

            // A fingerprint belongs to one environment and one application; merging across them would lose that.
            if ($source === null || $source->environment !== $target->environment || ($source->app ?? '') !== ($target->app ?? '')) {
                continue;
            }

            $this->connection()->transaction(function () use ($target, $source, $by) {
                $this->telescopeQuery('telescope_lens_issue_events')->where('issue_id', $source->id)->update(['issue_id' => $target->id]);
                $this->telescopeQuery('telescope_lens_issue_activity')->where('issue_id', $source->id)->update(['issue_id' => $target->id]);

                foreach ($this->telescopeQuery('telescope_lens_issue_users')->where('issue_id', $source->id)->get() as $user) {
                    $this->telescopeQuery('telescope_lens_issue_users')->insertOrIgnore([
                        'issue_id' => $target->id, 'user_key' => $user->user_key, 'first_seen_at' => $user->first_seen_at,
                    ]);
                }

                foreach ($this->telescopeQuery('telescope_lens_issue_stats')->where('issue_id', $source->id)->get() as $stat) {
                    $this->addTo('telescope_lens_issue_stats', ['issue_id' => $target->id, 'bucket' => $stat->bucket], 'count', (int) $stat->count);
                }

                foreach ($this->telescopeQuery('telescope_lens_issue_tags')->where('issue_id', $source->id)->get() as $tag) {
                    $this->addTo('telescope_lens_issue_tags', ['issue_id' => $target->id, 'tag_key' => $tag->tag_key, 'tag_value' => $tag->tag_value], 'times', (int) $tag->times);
                }

                foreach (['telescope_lens_issue_users', 'telescope_lens_issue_stats', 'telescope_lens_issue_tags'] as $table) {
                    $this->telescopeQuery($table)->where('issue_id', $source->id)->delete();
                }

                // Fingerprints merged into the source earlier follow it to the target.
                $this->telescopeQuery('telescope_lens_merged_fingerprints')->where('issue_id', $source->id)->update(['issue_id' => $target->id]);
                $this->telescopeQuery('telescope_lens_merged_fingerprints')->insertOrIgnore([
                    'fingerprint' => $source->fingerprint,
                    'environment' => $source->environment,
                    'issue_id'    => $target->id,
                    'title'       => mb_substr($source->exception_class . ': ' . (string) $source->message, 0, 255),
                    'merged_at'   => $this->now(),
                ]);

                $this->table()->where('id', $source->id)->delete();

                $this->table()->where('id', $target->id)->update([
                    'occurrences'    => DB::raw('occurrences + ' . (int) $source->occurrences),
                    'users_affected' => $this->telescopeQuery('telescope_lens_issue_users')->where('issue_id', $target->id)->count(),
                    'first_seen_at'  => min((string) $target->first_seen_at, (string) $source->first_seen_at),
                    'last_seen_at'   => max((string) $target->last_seen_at, (string) $source->last_seen_at),
                    'updated_at'     => $this->now(),
                ]);

                $this->log((int) $target->id, 'merged', $by, data: [
                    'from'        => $source->exception_class . ': ' . mb_substr((string) $source->message, 0, 120),
                    'occurrences' => (int) $source->occurrences,
                ]);
            });

            $target = $this->issues->findRow($targetId);
            $merged++;
        }

        return $merged;
    }

    /** Stops counting a merged fingerprint on this issue: its next occurrence opens an issue of its own. */
    public function unmerge(int $targetId, string $fingerprint, ?string $by = null): bool
    {
        $row = $this->telescopeQuery('telescope_lens_merged_fingerprints')
            ->where('issue_id', $targetId)->where('fingerprint', $fingerprint)->first();

        if ($row === null) {
            return false;
        }

        $this->telescopeQuery('telescope_lens_merged_fingerprints')
            ->where('issue_id', $targetId)->where('fingerprint', $fingerprint)->delete();
        $this->log($targetId, 'unmerged', $by, data: ['from' => $row->title]);

        return true;
    }

    /** @return list<array{id: int, actor: ?string, action: string, body: ?string, data: ?array, at: ?string}> Newest first. */
    public function activity(int $id, int $limit = 100): array
    {
        return $this->telescopeQuery('telescope_lens_issue_activity')
            ->where('issue_id', $id)->orderByDesc('id')->limit($limit)->get()
            ->map(fn ($row) => $this->formatActivity($row))->all();
    }

    /** @return list<array{fingerprint: string, title: ?string, merged_at: ?string}> */
    public function mergedFingerprints(int $id): array
    {
        return $this->telescopeQuery('telescope_lens_merged_fingerprints')->where('issue_id', $id)->orderBy('merged_at')->get()
            ->map(fn ($row) => ['fingerprint' => $row->fingerprint, 'title' => $row->title, 'merged_at' => $this->issues->iso($row->merged_at)])->all();
    }

    public function log(int $issueId, string $action, ?string $by, ?string $body = null, array $data = []): array
    {
        $id = $this->telescopeQuery('telescope_lens_issue_activity')->insertGetId([
            'issue_id'   => $issueId,
            'actor'      => $by !== null ? mb_substr($by, 0, 150) : null,
            'action'     => mb_substr($action, 0, 40),
            'body'       => $body,
            'data'       => $data === [] ? null : json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            'created_at' => $this->now(),
        ]);

        return $this->formatActivity($this->telescopeQuery('telescope_lens_issue_activity')->where('id', $id)->first());
    }

    private function formatActivity(object $row): array
    {
        return [
            'id'     => (int) $row->id,
            'actor'  => $row->actor,
            'action' => $row->action,
            'body'   => $row->body,
            'data'   => $row->data ? json_decode((string) $row->data, true) : null,
            'at'     => $this->issues->iso($row->created_at),
        ];
    }

    /** Adds to a counter row, creating it when it is not there. */
    private function addTo(string $table, array $key, string $column, int $amount): void
    {
        if ($this->telescopeQuery($table)->insertOrIgnore($key + [$column => $amount]) !== 1) {
            $this->telescopeQuery($table)->where($key)->increment($column, $amount);
        }
    }

    private function table()
    {
        return $this->telescopeQuery('telescope_lens_issues');
    }

    private function connection()
    {
        return DB::connection($this->issues->connectionName());
    }

    private function now(): string
    {
        return now()->toDateTimeString();
    }
}
