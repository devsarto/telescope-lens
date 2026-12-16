<?php

namespace DevSarto\TelescopeLens\Services\Integrations;

use DevSarto\TelescopeLens\Services\Alerts\AlertSender;
use DevSarto\TelescopeLens\Services\Issues\IssueRepository;
use DevSarto\TelescopeLens\Services\Issues\IssueWorkflow;
use DevSarto\TelescopeLens\Services\Privacy\Redactor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Opens a ticket for an issue in GitHub Issues or Jira, and links it back.
 *
 * The ticket text is what an alert would carry: masked the same way, because
 * a tracker is read by more people than the error dashboard.
 */
class TicketCreator
{
    public const TARGETS = ['github', 'jira'];

    public function __construct(
        private readonly IssueRepository $issues,
        private readonly IssueWorkflow   $workflow,
        private readonly AlertSender     $alerts,
        private readonly TicketDeliveries $deliveries,
    ) {}

    /** @return list<string> Targets with their credentials set. */
    public function available(): array
    {
        return array_values(array_filter(self::TARGETS, fn ($t) => $this->configured($t)));
    }

    public function configured(string $target): bool
    {
        return match ($target) {
            'github' => (bool) config('telescope-lens.integrations.github.token') && (bool) config('telescope-lens.integrations.github.repository'),
            'jira'   => (bool) config('telescope-lens.integrations.jira.url') && (bool) config('telescope-lens.integrations.jira.email')
                && (bool) config('telescope-lens.integrations.jira.token') && (bool) config('telescope-lens.integrations.jira.project'),
            default  => false,
        };
    }

    /** Which tracker a ticket address belongs to. */
    public static function targetOf(string $url): ?string
    {
        if (preg_match('#/browse/[A-Z][A-Z0-9_]*-\d+$#', $url)) {
            return 'jira';
        }

        return preg_match('#/issues/\d+$#', $url) ? 'github' : null;
    }

    /** For the automatic path: skip issues someone linked in the meantime. */
    public function createIfMissing(int $issueId, string $target, ?string $by = null): ?string
    {
        return $this->openTicket($issueId, $target, $by, true);
    }

    /** The issue came back after being resolved: say so on its ticket. */
    public function commentRegression(int $issueId, ?string $target = null, ?int $regression = null): void
    {
        $row = $this->issues->findRow($issueId);
        $url = (string) ($row->external_url ?? '');
        $target ??= self::targetOf($url);
        if ($row === null || $target === null || self::targetOf($url) !== $target || ! $this->configured($target)) {
            return;
        }

        // Both the rule and the automatic job can deliver the same regression.
        $regression ??= (int) $row->regressions;
        $sent = false;
        $this->deliveries->deliver($issueId, $target, "comment:{$regression}", function () use ($row, $target, $url, &$sent) {
            $this->postRegression($row, $target, $url);
            $sent = true;

            return 'commented';
        });
        if ($sent) {
            $this->workflow->log($issueId, 'ticket_comment', 'auto', data: ['target' => $target, 'url' => $url, 'regression' => $regression]);
        }
    }

    private function postRegression(object $row, string $target, string $url): void
    {
        $issueId = (int) $row->id;
        $text = 'This came back after being resolved: ' . number_format((int) $row->occurrences) . ' occurrences so far'
            . ($row->last_release ? ', now in ' . $row->last_release : '') . '. ' . $this->alerts->issueUrl($issueId);

        if ($target === 'jira') {
            $key  = substr((string) strrchr($url, '/'), 1);
            $base = rtrim((string) config('telescope-lens.integrations.jira.url'), '/');
            $response = $this->jiraClient()->post("{$base}/rest/api/3/issue/{$key}/comment", ['body' => [
                'type' => 'doc', 'version' => 1, 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]],
            ]]);
        } else {
            $number   = substr((string) strrchr($url, '/'), 1);
            $response = $this->githubClient()->post($this->githubRepoUrl() . "/issues/{$number}/comments", ['body' => $text]);
        }

        if (! $response->successful()) {
            $this->refused($response->status(), "{$target} refused the comment: HTTP " . $response->status());
        }
    }

    /**
     * Who the ticket goes to: the person the issue is assigned to in the dashboard when the
     * tracker knows that e-mail address, else the configured default, else nobody (the
     * project's own default applies).
     */
    public function assigneeFor(object $row, string $target): ?string
    {
        $dashboard = trim((string) ($row->assignee ?? ''));

        if ($target === 'jira') {
            if ($dashboard !== '' && str_contains($dashboard, '@') && config('telescope-lens.integrations.jira.assign_from_dashboard', true)) {
                try {
                    $base  = rtrim((string) config('telescope-lens.integrations.jira.url'), '/');
                    $found = $this->jiraClient()->get("{$base}/rest/api/3/user/search", ['query' => $dashboard]);
                    $users = $found->successful() ? (array) $found->json() : [];
                    // Jira matches loosely: take the user whose address is exactly this one. When
                    // Jira hides addresses, only a single match is trusted.
                    $exact = array_values(array_filter($users, fn ($u) => is_array($u) && strcasecmp((string) ($u['emailAddress'] ?? ''), $dashboard) === 0));
                    $user  = $exact[0] ?? (count($users) === 1 && ! isset($users[0]['emailAddress']) ? $users[0] : null);
                    if (is_array($user) && is_string($user['accountId'] ?? null) && $user['accountId'] !== '') {
                        return $user['accountId'];
                    }
                } catch (\Throwable) {
                }
            }

            return ((string) config('telescope-lens.integrations.jira.assignee')) ?: null;
        }

        return ((string) config('telescope-lens.integrations.github.assignee')) ?: null;
    }

    /**
     * @return string  The ticket's web address.
     *
     * @throws \RuntimeException  When the target is not configured or refuses the ticket.
     */
    public function create(int $issueId, string $target, ?string $by = null): string
    {
        return $this->openTicket($issueId, $target, $by, false);
    }

    private function openTicket(int $issueId, string $target, ?string $by, bool $onlyMissing): ?string
    {
        // Serialize the link check and remote create across manual, automatic and rule workers.
        $lock = Cache::lock("telescope-lens:ticket:open:{$issueId}", 60);
        if (! $lock->get()) {
            throw new \RuntimeException('A ticket is already being created for this issue.');
        }

        try {
            $row = $this->issues->findRow($issueId);
            if ($onlyMissing && ($row === null || ! empty($row->external_url))) {
                return null;
            }
            if ($row === null) {
                throw new \RuntimeException('Issue not found.');
            }
            if (self::targetOf((string) $row->external_url) === $target) {
                return $row->external_url;
            }

            if (! $this->configured($target)) {
                throw new \RuntimeException("{$target} is not configured.");
            }

            // Another rule may target a different tracker while the original
            // creation is awaiting reconciliation or its local link write.
            if ($onlyMissing && $this->deliveries->records()->where('issue_id', $issueId)
                ->where('operation', 'create')->where('target', '!=', $target)->exists()) {
                return null;
            }

            $url = $this->deliveries->deliver($issueId, $target, 'create', fn () => $this->publish($row, $target));
            $this->link($issueId, $target, $url, $by);

            return $url;
        } finally {
            $lock->release();
        }
    }

    public function link(int $issueId, string $target, string $url, ?string $by): void
    {
        $this->telescopeIssues()->where('id', $issueId)->update(['external_url' => $url, 'updated_at' => now()->toDateTimeString()]);
        $this->workflow->log($issueId, 'linked', $by, data: ['target' => $target, 'url' => $url]);
    }

    private function publish(object $row, string $target): string
    {
        $issueId = (int) $row->id;
        $mask    = fn (?string $s) => $s !== null && config('telescope-lens.privacy.redact_alerts', true) ? app(Redactor::class)->mask($s) : (string) $s;
        $short   = substr((string) strrchr('\\' . $row->exception_class, '\\'), 1);
        $title   = mb_substr($short . ': ' . $mask(trim((string) $row->message) ?: '(no message)'), 0, 200);
        $where   = $row->file ? $row->file . ($row->line ? ':' . $row->line : '') : null;
        $facts   = array_filter([
            'Exception'      => $row->exception_class,
            'Where'          => $where,
            'While'          => $row->culprit ? $mask($row->culprit) : null,
            'Environment'    => $row->environment . (($row->app ?? '') !== '' ? ' · ' . $row->app : ''),
            'Occurrences'    => number_format((int) $row->occurrences) . ' · ' . number_format((int) $row->users_affected) . ' user(s)',
            'First seen'     => (string) $row->first_seen_at . ($row->first_release ? ' in ' . $row->first_release : ''),
            'Last seen'      => (string) $row->last_seen_at . ($row->last_release ? ' in ' . $row->last_release : ''),
        ]);
        $link    = $this->alerts->issueUrl($issueId);
        $message = $mask(mb_substr((string) $row->message, 0, 2000));

        $assignee = $this->assigneeFor($row, $target);
        $url = $target === 'github'
            ? $this->github($title, $message, $facts, $link, $assignee)
            : $this->jira($title, $message, $facts, $link, $assignee);

        if (self::targetOf($url) !== $target || mb_strlen($url) > 500) {
            throw new \RuntimeException('Unexpected tracker response.');
        }

        return $url;
    }

    private function github(string $title, string $message, array $facts, string $link, ?string $assignee = null): string
    {
        $body = "```\n" . str_replace('```', "'''", $message) . "\n```\n\n";
        foreach ($facts as $label => $value) {
            $body .= "- **{$label}:** " . str_replace(['<', '>'], ['&lt;', '&gt;'], (string) $value) . "\n";
        }
        $body .= "\n[Open in Telescope Lens]({$link})\n";

        $response = $this->githubClient()->post($this->githubRepoUrl() . '/issues', array_filter([
                'title'     => $title,
                'body'      => $body,
                'labels'    => array_values((array) config('telescope-lens.integrations.github.labels', [])) ?: null,
                'assignees' => $assignee ? [$assignee] : null,
            ]));

        if (! $response->successful() || ! is_string($response->json('html_url'))) {
            $this->refused($response->status(), 'GitHub refused the issue: HTTP ' . $response->status() . ' ' . mb_substr((string) $response->json('message', ''), 0, 200));
        }

        return $response->json('html_url');
    }

    private function jira(string $title, string $message, array $facts, string $link, ?string $assignee = null): string
    {
        $base = rtrim((string) config('telescope-lens.integrations.jira.url'), '/');

        // Atlassian Document Format: a code block, the facts as a list, the link.
        $items = [];
        foreach ($facts as $label => $value) {
            $items[] = ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => $label . ': ', 'marks' => [['type' => 'strong']]],
                ['type' => 'text', 'text' => (string) $value],
            ]]]];
        }

        $fields = fn (?string $assignee) => ['fields' => array_filter([
                'assignee'    => $assignee ? ['accountId' => $assignee] : null,
                'project'     => ['key' => (string) config('telescope-lens.integrations.jira.project')],
                'issuetype'   => ['name' => (string) config('telescope-lens.integrations.jira.issue_type', 'Bug')],
                'summary'     => $title,
                'labels'      => array_values((array) config('telescope-lens.integrations.jira.labels', [])),
                'description' => ['type' => 'doc', 'version' => 1, 'content' => array_values(array_filter([
                    $message !== '' ? ['type' => 'codeBlock', 'content' => [['type' => 'text', 'text' => $message]]] : null,
                    ['type' => 'bulletList', 'content' => $items],
                    ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Open in Telescope Lens', 'marks' => [['type' => 'link', 'attrs' => ['href' => $link]]]]]],
                ]))],
            ], fn ($v) => $v !== null)];

        $response = $this->jiraClient()->post($base . '/rest/api/3/issue', $fields($assignee));

        // A person who cannot be assigned in that project must not cost the bug itself.
        if ($assignee !== null && $response->status() === 400 && $response->json('errors.assignee') !== null) {
            $response = $this->jiraClient()->post($base . '/rest/api/3/issue', $fields(null));
        }

        if (! $response->successful() || ! is_string($response->json('key'))) {
            $errors = $response->json('errors') ?: $response->json('errorMessages') ?: [];
            $this->refused($response->status(), 'Jira refused the ticket: HTTP ' . $response->status() . ' ' . mb_substr(json_encode($errors) ?: '', 0, 200));
        }

        return $base . '/browse/' . $response->json('key');
    }

    private function refused(int $status, string $message): never
    {
        // A gateway timeout or server error can follow a committed write.
        if ($status >= 400 && $status < 500 && $status !== 408) {
            throw new TicketRejected($message);
        }

        throw new \RuntimeException($message);
    }

    private function jiraClient(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::timeout(10)
            ->withBasicAuth((string) config('telescope-lens.integrations.jira.email'), (string) config('telescope-lens.integrations.jira.token'))
            ->acceptJson();
    }

    private function githubClient(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::timeout(10)
            ->withToken((string) config('telescope-lens.integrations.github.token'))
            ->withHeaders(['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28']);
    }

    private function githubRepoUrl(): string
    {
        return rtrim((string) config('telescope-lens.integrations.github.api_url', 'https://api.github.com'), '/')
            . '/repos/' . trim((string) config('telescope-lens.integrations.github.repository'), '/');
    }

    private function telescopeIssues()
    {
        return \Illuminate\Support\Facades\DB::connection($this->issues->connectionName())->table('telescope_lens_issues');
    }
}
