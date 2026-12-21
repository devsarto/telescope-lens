<?php

namespace DevSarto\TelescopeLens\Services\Alerts;

use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

/**
 * What was sent, when, to which channel, and whether it got there: one row per channel per
 * alert or notice, kept `alerts.history_days`. The Alerts page reads it back.
 */
class AlertHistory
{
    use UsesTelescopeDatabase;

    public const MAX_ERROR = 500;

    /**
     * @param  array<string, true|string>  $results  channel → true, or the error it gave
     */
    public function record(?int $issueId, string $reason, string $headline, array $results): void
    {
        if ($results === []) {
            return;
        }

        $channels = app(AlertChannels::class)->all();
        $now      = now()->toDateTimeString();
        $rows     = [];
        foreach ($results as $channel => $result) {
            $rows[] = [
                'issue_id'     => $issueId ?: null,
                'reason'       => mb_substr($reason, 0, 50),
                'headline'     => mb_substr($headline, 0, 255),
                'channel'      => mb_substr((string) $channel, 0, 100),
                'channel_type' => mb_substr((string) ($channels[$channel]['type'] ?? ''), 0, 20),
                'delivered'    => $result === true,
                'error'        => $result === true ? null : mb_substr((string) $result, 0, self::MAX_ERROR),
                'sent_at'      => $now,
            ];
        }

        try {
            $this->bestEffort(fn () => $this->telescopeQuery('telescope_lens_alerts_sent')->insert($rows));
        } catch (\Throwable) {
            // Not migrated yet: the alert went out all the same.
        }
    }

    /**
     * The latest sends, newest first, and per channel how many got there.
     *
     * @return array{sent: list<array<string, mixed>>, channels: list<array<string, mixed>>, summary: array<string, int>}
     */
    public function recent(int $hours = 168, ?string $channel = null, ?bool $delivered = null, int $limit = 200): array
    {
        $since = now()->subHours(max(1, min($hours, 24 * 90)))->toDateTimeString();
        $base  = fn () => $this->telescopeQuery('telescope_lens_alerts_sent')->where('sent_at', '>=', $since);

        $sent = $base()
            ->when($channel !== null && $channel !== '', fn ($q) => $q->where('channel', $channel))
            ->when($delivered !== null, fn ($q) => $q->where('delivered', $delivered))
            ->orderByDesc('sent_at')->orderByDesc('id')->limit(max(1, min($limit, 500)))->get();

        $iso = fn ($v) => $v ? \Carbon\Carbon::parse($v, config('app.timezone'))->toIso8601String() : null;

        $channels = $base()->selectRaw('channel, channel_type, count(*) as sent, sum(case when delivered then 0 else 1 end) as failed, max(sent_at) as last_sent_at')
            ->groupBy('channel', 'channel_type')->orderBy('channel')->get()
            ->map(fn ($r) => ['channel' => $r->channel, 'type' => $r->channel_type, 'sent' => (int) $r->sent, 'failed' => (int) $r->failed, 'last_sent_at' => $iso($r->last_sent_at)])
            ->all();

        return [
            'sent' => $sent->map(fn ($r) => [
                'id'        => (int) $r->id,
                'issue_id'  => $r->issue_id !== null ? (int) $r->issue_id : null,
                'reason'    => $r->reason,
                'headline'  => $r->headline,
                'channel'   => $r->channel,
                'type'      => $r->channel_type,
                'delivered' => (bool) $r->delivered,
                'error'     => $r->error,
                'sent_at'   => $iso($r->sent_at),
            ])->all(),
            'channels' => $channels,
            'summary'  => [
                'sent'   => array_sum(array_column($channels, 'sent')),
                'failed' => array_sum(array_column($channels, 'failed')),
            ],
        ];
    }

    /** How many deliveries failed in the last hours: the nav's count. */
    public function failed(int $hours = 24): int
    {
        return $this->telescopeQuery('telescope_lens_alerts_sent')
            ->where('sent_at', '>=', now()->subHours(max(1, $hours))->toDateTimeString())
            ->where('delivered', false)
            ->count();
    }

    public function prune(int $days): int
    {
        return $days > 0
            ? $this->telescopeQuery('telescope_lens_alerts_sent')->where('sent_at', '<', now()->subDays($days)->toDateTimeString())->delete()
            : 0;
    }
}
