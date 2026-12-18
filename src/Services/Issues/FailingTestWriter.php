<?php

namespace DevSarto\TelescopeLens\Services\Issues;

use DevSarto\TelescopeLens\Services\BatchViewService;
use DevSarto\TelescopeLens\Services\Privacy\Redactor;
use Illuminate\Support\Str;

/**
 * Turns an issue into a Pest test that fails while the bug is there.
 *
 * It replays what Telescope recorded for the issue's latest occurrence: the HTTP request
 * (method, URI, payload) or the artisan command, and lists the queries that ran, which
 * say what data to seed. No AI is involved. Recorded values are written with var_export,
 * so a payload cannot break out of the generated code. The output can go to an AI assistant
 * (the MCP tool), so recorded values pass through the Redactor as on the LLM path; values
 * Telescope masked stay masked, and headers and cookies are left out.
 *
 * When Telescope no longer holds the occurrence (pruned, or recorded by an agent on
 * another server) the test is a skeleton that says what is missing.
 */
class FailingTestWriter
{
    /** Queries listed in the test, at most. */
    public const QUERIES_SHOWN = 15;

    public function __construct(
        private readonly IssueRepository $issues,
        private readonly BatchViewService $batches,
        private readonly Redactor $redactor,
    ) {
    }

    /** The test's PHP source; null when there is no such issue. */
    public function write(int $issueId): ?string
    {
        $issue = $this->issues->find($issueId);
        if ($issue === null) {
            return null;
        }

        $entries = $this->recordedEntries($issue);
        $request = $this->first($entries, 'request');
        $command = $this->first($entries, 'command');
        $type    = (string) ($issue['type'] ?? 'exception');

        $body = match (true) {
            $type !== 'exception' => $this->skeleton($issue, "This is a {$type} issue, not an exception, so a replay has nothing to assert."),
            $request !== null     => $this->requestTest($issue, $request, $entries),
            $command !== null     => $this->commandTest($issue, $command, $entries),
            $entries === []       => $this->skeleton($issue, 'Telescope no longer holds an occurrence of this issue (pruned, or recorded by an agent on another server), so there is nothing to replay.'),
            default               => $this->skeleton($issue, 'The occurrence came from neither an HTTP request nor an artisan command (a queued job, say), so it cannot be replayed here.'),
        };

        return "<?php\n\nuse Illuminate\\Support\\Facades\\Exceptions;\n\n" . implode("\n", $this->header($issue)) . "\n\n" . $body;
    }

    /** Entries of the most recent occurrence Telescope still holds, oldest first. */
    private function recordedEntries(array $issue): array
    {
        $batchId = null;
        foreach ($issue['events'] ?? [] as $event) {
            if (! empty($event['in_telescope']) && ! empty($event['batch_id'])) {
                $batchId = (string) $event['batch_id'];
                break;
            }
        }

        if ($batchId === null) {
            return [];
        }

        return array_reverse($this->batches->getRecentEntries(['batch_id' => $batchId], 500));
    }

    private function first(array $entries, string $type): ?array
    {
        foreach ($entries as $entry) {
            if (($entry['type'] ?? null) === $type) {
                return $this->content($entry);
            }
        }

        return null;
    }

    private function content(array $entry): array
    {
        $content = $entry['content'] ?? [];

        return is_array($content) ? $content : (json_decode((string) $content, true) ?: []);
    }

    /** @return list<string> */
    private function header(array $issue): array
    {
        $lines = [
            sprintf('// Issue #%d: %s: %s', $issue['id'], $issue['exception_class'], $this->redactor->redact((string) $issue['message'])),
            sprintf('// Seen %d %s by %d %s in %s, last at %s%s.', $issue['occurrences'], Str::plural('time', (int) $issue['occurrences']), $issue['users_affected'], Str::plural('user', (int) $issue['users_affected']),
                $issue['environment'], $issue['last_seen_at'], $issue['last_release'] ? " (release {$issue['last_release']})" : ''),
        ];
        if (! empty($issue['file'])) {
            $lines[] = "// Thrown at {$issue['file']}:{$issue['line']}";
        }
        $lines[] = '// Written by telescope-lens from what Telescope recorded. It fails while the exception is still';
        $lines[] = "// reported, or is marked incomplete where it needs you first. Needs Laravel 11.4+ (Exceptions::fake).";

        return array_map(fn (string $line) => $this->comment($line), $lines);
    }

    private function requestTest(array $issue, array $request, array $entries): string
    {
        $method  = strtoupper((string) ($request['method'] ?? 'GET'));
        $uri     = $this->redactor->redact((string) ($request['uri'] ?? '/'));
        $payload = $this->redactor->redactArray(is_array($request['payload'] ?? null) ? $request['payload'] : []);
        $status  = (int) ($request['response_status'] ?? 0);

        // Answers that mean the request stopped before the code that failed. The one it gave
        // when the issue was recorded is left out: it may be what the code answers on purpose.
        $blocked = array_values(array_diff([401, 403, 404, 419], [$status]));

        $lines = ['    Exceptions::fake();', ''];
        $lines[] = '    // The request as Telescope recorded it. Masked values (********, [email], [redacted]…) need real ones.';
        $lines[] = '    $payload = ' . $this->export($payload, 1) . ';';
        $lines[] = '';
        $lines = array_merge($lines, $this->userLines($request), $this->queryLines($entries));
        $lines[] = '    $response = $this->json(' . $this->export($method) . ', ' . $this->export($uri) . ', $payload);';
        $lines[] = '';
        $lines[] = $this->comment("    // When the issue was recorded it answered {$status}.");
        $lines[] = '    expect(in_array($response->status(), [' . implode(', ', $blocked) . '], true))->toBeFalse('
            . $this->export('The request did not reach the code: sign in, seed the rows it reads, or pass the check first.') . ');';
        $lines[] = '    Exceptions::assertNotReported(' . $this->export((string) $issue['exception_class']) . ');';

        return $this->test("does not fail like issue #{$issue['id']} on {$method} " . strtok($uri, '?'), $lines);
    }

    private function commandTest(array $issue, array $command, array $entries): string
    {
        $name       = (string) ($command['command'] ?? '');
        $parameters = [];
        foreach ((array) ($command['arguments'] ?? []) as $key => $value) {
            if ($key !== 'command' && $value !== null && $value !== []) {
                $parameters[$key] = $value;
            }
        }
        foreach ((array) ($command['options'] ?? []) as $key => $value) {
            if ($value !== null && $value !== false && $value !== []) {
                $parameters['--' . $key] = $value;
            }
        }

        $lines = ['    Exceptions::fake();', ''];
        $lines = array_merge($lines, $this->queryLines($entries));
        $lines[] = '    $this->artisan(' . $this->export($name) . ', ' . $this->export($this->redactor->redactArray($parameters), 1) . ')->assertSuccessful();';
        $lines[] = '    Exceptions::assertNotReported(' . $this->export((string) $issue['exception_class']) . ');';

        return $this->test("does not fail like issue #{$issue['id']} in artisan {$name}", $lines);
    }

    private function skeleton(array $issue, string $why): string
    {
        $lines = [
            $this->comment("    // {$why}"),
            $this->comment('    // It happened while: ' . $this->redactor->redact((string) ($issue['culprit'] ?: 'unknown'))),
            '    // Write the steps that lead to it, then assert what should happen instead.',
            '    $this->markTestIncomplete(' . $this->export('Reproduce ' . $issue['exception_class'] . ': ' . $this->redactor->redact((string) $issue['message'])) . ');',
        ];

        return $this->test("does not fail like issue #{$issue['id']}", $lines);
    }

    /** A request made by a signed-in user cannot reach the code until the test signs someone in. */
    private function userLines(array $request): array
    {
        $id = $request['user']['id'] ?? null;
        if ($id === null || $id === '') {
            return [];
        }

        return [
            $this->comment("    // It failed for user {$id}. Sign in as a user like them, then delete the incomplete mark:"),
            '    // $this->actingAs(User::factory()->create());',
            '    $this->markTestIncomplete(' . $this->export("Sign in as a user like user {$id} first.") . ');',
            '',
        ];
    }

    /** @return list<string> */
    private function queryLines(array $entries): array
    {
        $queries = [];
        foreach ($entries as $entry) {
            $sql = (string) ($this->content($entry)['sql'] ?? '');
            if (($entry['type'] ?? null) === 'query' && ! $this->isBookkeeping($sql)) {
                $queries[] = $this->redactor->redact($sql);
            }
        }
        if ($queries === []) {
            return [];
        }

        $lines = ['    // Queries it ran, in order. Seed the rows they read:'];
        foreach (array_slice($queries, 0, self::QUERIES_SHOWN) as $sql) {
            $lines[] = $this->comment('    //   ' . mb_substr($sql, 0, 300));
        }
        if (count($queries) > self::QUERIES_SHOWN) {
            $lines[] = '    //   … and ' . (count($queries) - self::QUERIES_SHOWN) . ' more';
        }
        $lines[] = '';

        return $lines;
    }

    /**
     * The framework's own bookkeeping — sessions, cache, queue and Telescope tables — is
     * not data the test has to seed, and a session query carries the visitor's session id.
     */
    private function isBookkeeping(string $sql): bool
    {
        $tables = array_filter([
            config('session.table', 'sessions'),
            config('cache.stores.database.table', 'cache'),
            config('cache.stores.database.lock_table', 'cache_locks'),
            config('queue.connections.database.table', 'jobs'),
            config('queue.batching.table', 'job_batches'),
            config('queue.failed.table', 'failed_jobs'),
        ], fn ($table) => is_string($table) && $table !== '');
        $names = implode('|', array_map(fn (string $table) => preg_quote($table, '/'), $tables));

        return preg_match('/\b(?:from|into|update|join)\s+[`"\[]?(?:' . $names . '|telescope_\w+)[`"\]]?(?:\s|$|\()/i', $sql) === 1;
    }

    private function test(string $description, array $lines): string
    {
        return 'it(' . $this->export($description) . ", function () {\n" . implode("\n", $lines) . "\n});\n";
    }

    /** A PHP literal for a recorded value, indented to sit inside the test. */
    private function export(mixed $value, int $depth = 0): string
    {
        if (! is_array($value)) {
            // var_export writes scalars as literals: a string cannot escape its quotes.
            return is_object($value) ? 'null' : var_export($value, true);
        }
        if ($value === []) {
            return '[]';
        }

        $indent = str_repeat('    ', $depth + 1);
        $list   = array_is_list($value);
        $items  = [];
        foreach ($value as $key => $item) {
            $items[] = $indent . ($list ? '' : var_export($key, true) . ' => ') . $this->export($item, $depth + 1) . ',';
        }

        return "[\n" . implode("\n", $items) . "\n" . str_repeat('    ', $depth) . ']';
    }

    /** One line of comment: recorded text cannot end it, or leave PHP mode with `?>`. */
    private function comment(string $line): string
    {
        return str_replace('?>', '? >', preg_replace('/[\r\n\x{2028}\x{2029}]+/u', ' ', $line) ?? '');
    }
}
