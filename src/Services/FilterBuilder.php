<?php

namespace DevSarto\TelescopeLens\Services;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

/**
 * Builds normalized filter arrays from HTTP requests and applies them to query builders.
 *
 * Contains no DB queries of its own — it only constructs WHERE clauses on builders
 * handed to it by callers, plus maps filters to Qdrant payload format.
 */
class FilterBuilder
{
    use UsesTelescopeDatabase;

    /**
     * Parse all supported filter parameters from an HTTP request into a normalized array.
     */
    public function buildFilters(Request $request): array
    {
        $filters = [];

        foreach (['type', 'batch_id', 'family_hash'] as $param) {
            if ($v = $request->query($param)) {
                $filters[$param] = $v;
            }
        }

        if ($before = $request->query('before_sequence')) {
            $filters['before_sequence'] = (int) $before;
        }

        if ($request->has('index_only')) {
            $filters['index_only'] = $request->query('index_only') !== 'false';
        }

        // Kept as text: user ids may be UUIDs or ULIDs, and the match is on the exact Auth:<id> tag.
        if (($userId = trim((string) $request->query('user_id'))) !== '') {
            $filters['user_id'] = $userId;
        }
        if ($email = $request->query('user_email')) {
            $filters['user_email'] = $email;
        }
        if ($name = $request->query('user_name')) {
            $filters['user_name'] = $name;
        }

        if ($tag = $request->query('tag')) {
            $filters['tag'] = $tag;
        }

        foreach (['status', 'method', 'queue', 'connection', 'ability', 'command'] as $field) {
            if ($v = $request->query($field)) {
                $filters[$field] = $v;
            }
        }

        // log_level param maps to 'level' (the content JSON key)
        if ($v = $request->query('log_level') ?: $request->query('level')) {
            $filters['level'] = $v;
        }
        if ($request->has('slow')) {
            $filters['slow'] = $request->boolean('slow');
        }
        if ($uriContains = $request->query('uri_contains')) {
            $filters['uri_contains'] = $uriContains;
        }
        if ($sqlContains = $request->query('sql_contains')) {
            $filters['sql_contains'] = $sqlContains;
        }
        if ($exClass = $request->query('exception_class')) {
            $filters['exception_class'] = $exClass;
        }

        $filters['date_range'] = $this->getDateTimeFilter($request);

        return $filters;
    }

    /**
     * Resolve a time-range shorthand string (e.g. '1h', '7d') to an absolute datetime string.
     */
    public function resolveTimeRange(string $timeRange): ?string
    {
        return match ($timeRange) {
            '15m' => now()->subMinutes(15)->toDateTimeString(),
            '1h'  => now()->subHour()->toDateTimeString(),
            '6h'  => now()->subHours(6)->toDateTimeString(),
            '24h' => now()->subDay()->toDateTimeString(),
            '7d'  => now()->subDays(7)->toDateTimeString(),
            '30d' => now()->subDays(30)->toDateTimeString(),
            default => null,
        };
    }

    /**
     * Parse date/time filter params from a request into a ['from' => ..., 'to' => ...] range.
     */
    public function getDateTimeFilter(Request $request): ?array
    {
        if ($timeRange = $request->query('time_range')) {
            $since = $this->resolveTimeRange($timeRange);
            if ($since) {
                return ['from' => $since];
            }
        }

        $result   = [];
        $dateFrom = $request->query('date_from');
        $dateTo   = $request->query('date_to');

        if ($dateFrom) {
            try {
                $result['from'] = Carbon::parse($dateFrom . ' ' . $request->query('time_from', '00:00:00'))->toDateTimeString();
            } catch (\Exception) {
            }
        }
        if ($dateTo) {
            try {
                $result['to'] = Carbon::parse($dateTo . ' ' . $request->query('time_to', '23:59:59'))->toDateTimeString();
            } catch (\Exception) {
            }
        }

        return $result ?: null;
    }

    /**
     * Apply the normalized filter array to a query builder.
     */
    public function applyFiltersToBuilder(Builder $builder, array $filters): Builder
    {
        foreach (['type', 'batch_id', 'family_hash'] as $column) {
            if (!empty($filters[$column])) {
                $builder->where($column, $filters[$column]);
            }
        }

        if (!empty($filters['before_sequence'])) {
            $builder->where('sequence', '<', $filters['before_sequence']);
        }

        if (isset($filters['index_only'])) {
            $builder->where('should_display_on_index', $filters['index_only'] ? 1 : 0);
        }

        if (!empty($filters['tag'])) {
            $builder->whereExists(function ($q) use ($filters) {
                $q->from('telescope_entries_tags')
                    ->whereColumn('telescope_entries_tags.entry_uuid', 'telescope_entries.uuid')
                    ->where('telescope_entries_tags.tag', $filters['tag']);
            });
        }

        if (!empty($filters['user_id'])) {
            $builder->whereExists(function ($q) use ($filters) {
                $q->from('telescope_entries_tags')
                    ->whereColumn('telescope_entries_tags.entry_uuid', 'telescope_entries.uuid')
                    ->where('telescope_entries_tags.tag', 'Auth:' . $filters['user_id']);
            });
        }

        $driver = config('database.connections.' . $this->getTelescopeConnection() . '.driver', 'mysql');

        if (!empty($filters['user_email'])) {
            $this->applyJsonFilter($builder, $driver, 'user.email', $filters['user_email']);
        }
        if (!empty($filters['user_name'])) {
            $this->applyJsonLikeFilter($builder, $driver, 'user.name', $filters['user_name']);
        }
        if (!empty($filters['status'])) {
            $this->applyStatusFilter($builder, $driver, (string) $filters['status']);
        }
        if (!empty($filters['method'])) {
            $this->applyJsonFilter($builder, $driver, 'method', strtoupper($filters['method']));
        }
        if (!empty($filters['level'])) {
            $this->applyJsonFilter($builder, $driver, 'level', $filters['level']);
        }
        if (isset($filters['slow'])) {
            $this->applyJsonFilter($builder, $driver, 'slow', $filters['slow'] ? 1 : 0);
        }
        if (!empty($filters['queue'])) {
            $this->applyJsonFilter($builder, $driver, 'queue', $filters['queue']);
        }
        if (!empty($filters['connection'])) {
            $this->applyJsonFilter($builder, $driver, 'connection', $filters['connection']);
        }
        if (!empty($filters['ability'])) {
            $this->applyJsonFilter($builder, $driver, 'ability', $filters['ability']);
        }
        if (!empty($filters['exception_class'])) {
            $this->applyJsonFilter($builder, $driver, 'class', $filters['exception_class']);
        }
        if (!empty($filters['uri_contains'])) {
            $this->applyJsonLikeFilter($builder, $driver, 'uri', $filters['uri_contains']);
        }
        if (!empty($filters['sql_contains'])) {
            $this->applyJsonLikeFilter($builder, $driver, 'sql', $filters['sql_contains']);
        }
        if (!empty($filters['command'])) {
            $this->applyJsonFilter($builder, $driver, 'command', $filters['command']);
        }

        if (!empty($filters['date_range'])) {
            $range = $filters['date_range'];
            if (!empty($range['from'])) {
                $builder->where('created_at', '>=', $range['from']);
            }
            if (!empty($range['to'])) {
                $builder->where('created_at', '<=', $range['to']);
            }
        }

        return $builder;
    }

    /**
     * Apply an exact-match JSON path filter.
     */
    public function applyJsonFilter(Builder $builder, string $driver, string $path, mixed $value): void
    {
        if ($driver === 'mysql' || $driver === 'mariadb') {
            $builder->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(content, '$.{$path}')) = ?", [$value]);
            return;
        }

        if ($driver === 'pgsql') {
            $builder->whereRaw("(content::jsonb #>> ?) = ?", [$this->jsonPathArray($path), (string) $value]);
            return;
        }

        if ($driver === 'sqlite') {
            // json_extract returns numbers as numbers, and SQLite never equates 500 with '500'.
            $builder->whereRaw("CAST(json_extract(content, '$.{$path}') AS TEXT) = ?", [(string) $value]);
            return;
        }

        $builder->where(function ($q) use ($path, $value) {
            $q->where('content', 'LIKE', "%\"{$path}\":\"{$value}\"%")
              ->orWhere('content', 'LIKE', "%\"{$path}\":{$value}%");
        });
    }

    /**
     * Apply a partial-match JSON path filter.
     */
    public function applyJsonLikeFilter(Builder $builder, string $driver, string $path, string $value): void
    {
        if ($driver === 'mysql' || $driver === 'mariadb') {
            $builder->whereRaw("JSON_EXTRACT(content, '$.{$path}') LIKE ?", ["%{$value}%"]);
            return;
        }

        if ($driver === 'pgsql') {
            $builder->whereRaw("(content::jsonb #>> ?) ILIKE ?", [$this->jsonPathArray($path), "%{$value}%"]);
            return;
        }

        if ($driver === 'sqlite') {
            $builder->whereRaw("json_extract(content, '$.{$path}') LIKE ?", ["%{$value}%"]);
            return;
        }

        $builder->where('content', 'LIKE', "%\"{$path}\":\"%{$value}%\"%");
    }

    /**
     * Status exists as response_status on request entries and status on job entries.
     */
    public function applyStatusFilter(Builder $builder, string $driver, string $value): void
    {
        $builder->where(function ($q) use ($driver, $value) {
            $this->applyJsonFilter($q, $driver, 'response_status', $value);
            $q->orWhere(function ($q2) use ($driver, $value) {
                $this->applyJsonFilter($q2, $driver, 'status', $value);
            });
        });
    }

    /**
     * Map the normalized filter array to Qdrant payload filter fields.
     */
    public function filtersToQdrant(array $filters): array
    {
        $qdrant = [];
        if (!empty($filters['type'])) {
            $qdrant['type'] = $filters['type'];
        }
        if (!empty($filters['batch_id'])) {
            $qdrant['batch_id'] = $filters['batch_id'];
        }
        if (!empty($filters['family_hash'])) {
            $qdrant['family_hash'] = $filters['family_hash'];
        }
        return $qdrant;
    }

    /**
     * Convert a dotted JSON path (e.g. "user.email") to the Postgres array
     * literal form (`{user,email}`) used by the `#>>` operator.
     */
    private function jsonPathArray(string $path): string
    {
        $parts = array_map(fn ($p) => str_replace([',', '{', '}'], '', $p), explode('.', $path));
        return '{' . implode(',', $parts) . '}';
    }
}
