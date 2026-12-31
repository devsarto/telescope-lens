<?php

namespace DevSarto\TelescopeLens\Services\Issues;

use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Support\Facades\Cache;

/**
 * Which releases have been seen, and what each one brought: issues that first
 * appeared in it, issues that came back in it, and issues still open that were last seen in it.
 */
class ReleaseTracker
{
    use UsesTelescopeDatabase;

    /** An event carried this release. Touches the database at most once an hour per release. */
    public function seen(string $app, string $environment, string $version, string $at): void
    {
        try {
            if (! Cache::add('telescope-lens:release:' . sha1("{$app}|{$environment}|{$version}"), 1, 3600)) {
                return;
            }
        } catch (\Throwable) {
            // No cache: fall through and write.
        }

        $this->upsert($app, $environment, $version, $at);
    }

    /** `telescope-lens:release`: this version was deployed now. */
    public function deployed(string $version, ?string $environment = null, string $app = ''): void
    {
        $environment ??= (string) app()->environment();
        $now = now()->toDateTimeString();

        $this->upsert($app, $environment, $version, $now);
        $this->telescopeQuery('telescope_lens_releases')
            ->where('app', $app)->where('environment', $environment)->where('version', $version)
            ->update(['deployed_at' => $now]);
    }

    /** @return list<array> Newest first. */
    public function list(int $limit = 50): array
    {
        $releases = $this->telescopeQuery('telescope_lens_releases')
            ->orderByDesc('last_seen_at')->orderByDesc('id')->limit($limit)->get();

        if ($releases->isEmpty()) {
            return [];
        }

        $versions = $releases->pluck('version')->unique()->all();
        $count    = fn (string $column, bool $openOnly) => $this->telescopeQuery('telescope_lens_issues')
            ->whereIn($column, $versions)
            ->when($openOnly, fn ($q) => $q->where('status', IssueRecorder::STATUS_UNRESOLVED))
            ->selectRaw("app, environment, {$column} as version, COUNT(*) as total")
            ->groupBy('app', 'environment', $column)->get()
            ->mapWithKeys(fn ($row) => ["{$row->app}|{$row->environment}|{$row->version}" => (int) $row->total]);

        $new  = $count('first_release', false);
        $open = $count('last_release', true);
        $iso  = fn ($value) => $value ? \Carbon\Carbon::parse($value, config('app.timezone'))->toIso8601String() : null;

        return $releases->map(fn ($r) => [
            'app'           => $r->app,
            'environment'   => $r->environment,
            'version'       => $r->version,
            'first_seen_at' => $iso($r->first_seen_at),
            'last_seen_at'  => $iso($r->last_seen_at),
            'deployed_at'   => $iso($r->deployed_at),
            'new_issues'    => $new["{$r->app}|{$r->environment}|{$r->version}"] ?? 0,
            'open_issues'   => $open["{$r->app}|{$r->environment}|{$r->version}"] ?? 0,
        ])->all();
    }

    /**
     * What a release brought: the issues first seen in it, and those that came back in it
     * (resolved, then seen again while this release ran: `regressed_in_release`), each with its
     * counts. An issue that came back stays under the release it came back in, whichever
     * releases see it afterwards.
     *
     * @return array{new: list<array<string, mixed>>, regressed: list<array<string, mixed>>}
     */
    public function issues(string $app, string $environment, string $version, int $limit = 50): array
    {
        $base = fn () => $this->telescopeQuery('telescope_lens_issues')
            ->where('app', $app)->where('environment', $environment);
        $iso  = fn ($value) => $value ? \Carbon\Carbon::parse($value, config('app.timezone'))->toIso8601String() : null;
        $row  = fn ($i) => [
            'id'            => (int) $i->id,
            'short_class'   => class_basename(str_replace('\\', '/', (string) $i->exception_class)),
            'message'       => mb_substr((string) $i->message, 0, 200),
            'level'         => $i->level,
            'status'        => $i->status,
            'culprit'       => $i->culprit,
            'occurrences'   => (int) $i->occurrences,
            'users'         => (int) $i->users_affected,
            'first_seen_at' => $iso($i->first_seen_at),
            'last_seen_at'  => $iso($i->last_seen_at),
            'regressed_at'  => $iso($i->regressed_at),
        ];
        $columns = ['id', 'exception_class', 'message', 'level', 'status', 'culprit', 'occurrences', 'users_affected', 'first_seen_at', 'last_seen_at', 'regressed_at'];

        return [
            'new'       => $base()->where('first_release', $version)->orderByDesc('occurrences')->limit($limit)->get($columns)->map($row)->all(),
            'regressed' => $this->orNone(fn () => $base()->where('regressed_in_release', $version)
                ->orderByDesc('regressed_at')->limit($limit)->get($columns)->map($row)->all()),
        ];
    }

    /** A list that needs a column of a later migration: none until it has run. */
    private function orNone(\Closure $read): array
    {
        try {
            return $read();
        } catch (\Throwable) {
            return [];
        }
    }

    private function upsert(string $app, string $environment, string $version, string $at): void
    {
        $key = ['app' => mb_substr($app, 0, 100), 'environment' => mb_substr($environment, 0, 50), 'version' => mb_substr($version, 0, 100)];

        if ($this->telescopeQuery('telescope_lens_releases')->insertOrIgnore($key + ['first_seen_at' => $at, 'last_seen_at' => $at]) !== 1) {
            $this->telescopeQuery('telescope_lens_releases')->where($key)->update(['last_seen_at' => $at]);
        }
    }
}
