<?php

namespace DevSarto\TelescopeLens\Services\Issues\Capture;

/**
 * What the application and the framework said before something went wrong:
 * custom context and tags set through the TelescopeLens facade-style API, plus
 * a short trail of breadcrumbs (queries, log lines, outgoing HTTP calls, jobs).
 *
 * Lives in memory for one request / job / command and is attached to an event
 * only when one is captured — nothing here touches the database.
 */
class Scope
{
    /** @var array<string, mixed> */
    private array $context = [];

    /** @var array<string, string> */
    private array $tags = [];

    /** @var list<array{t: int, type: string, message: string, data?: array}> */
    private array $breadcrumbs = [];

    /** @var array<string, string> Set by the package itself: job name, queue, command. */
    private array $runtime = [];

    public function context(array $context): void
    {
        $this->context = array_merge($this->context, $context);
    }

    public function tag(string $key, mixed $value): void
    {
        $key = substr(preg_replace('/[^A-Za-z0-9_.-]/', '_', $key) ?? '', 0, 50);

        if ($key !== '' && is_scalar($value) && (string) $value !== '') {
            $this->tags[$key] = mb_substr((string) $value, 0, 150);
        }
    }

    public function runtime(array $runtime): void
    {
        $this->runtime = array_merge($this->runtime, array_filter($runtime, fn ($v) => $v !== null && $v !== ''));
    }

    public function breadcrumb(string $type, string $message, array $data = []): void
    {
        $max = (int) config('telescope-lens.issues.breadcrumbs.max', 30);
        if ($max <= 0) {
            return;
        }

        $crumb = ['t' => (int) round(microtime(true) * 1000), 'type' => $type, 'message' => mb_substr($message, 0, 300)];
        if ($data !== []) {
            $crumb['data'] = $data;
        }

        $this->breadcrumbs[] = $crumb;

        if (count($this->breadcrumbs) > $max) {
            $this->breadcrumbs = array_slice($this->breadcrumbs, -$max);
        }
    }

    /** @return array<string, mixed> */
    public function getContext(): array
    {
        return $this->context;
    }

    /** @return array<string, string> */
    public function getTags(): array
    {
        return $this->tags;
    }

    /** @return array<string, string> */
    public function getRuntime(): array
    {
        return $this->runtime;
    }

    /** @return list<array> Oldest first. */
    public function getBreadcrumbs(): array
    {
        return $this->breadcrumbs;
    }

    /** Start of a new request / job in a long-lived worker. */
    public function reset(): void
    {
        $this->context     = [];
        $this->tags        = [];
        $this->breadcrumbs = [];
        $this->runtime     = [];
    }
}
