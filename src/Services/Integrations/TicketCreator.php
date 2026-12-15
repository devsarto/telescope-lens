<?php

namespace DevSarto\TelescopeLens\Services\Integrations;

use DevSarto\TelescopeLens\Services\Alerts\AlertSender;
use DevSarto\TelescopeLens\Services\Issues\IssueRepository;
use DevSarto\TelescopeLens\Services\Issues\IssueWorkflow;
use DevSarto\TelescopeLens\Services\Privacy\Redactor;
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

    /**
     * @return string  The ticket's web address.
     *
     * @throws \RuntimeException  When the target is not configured or refuses the ticket.
     */
    public function create(int $issueId, string $target, ?string $by = null): string
    {
        $row = $this->issues->findRow($issueId);
        if ($row === null) {
            throw new \RuntimeException('Issue not found.');
        }
        if (! $this->configured($target)) {
            throw new \RuntimeException("{$target} is not configured.");
        }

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

        $url = $target === 'github'
            ? $this->github($title, $message, $facts, $link)
            : $this->jira($title, $message, $facts, $link);

        $this->telescopeIssues()->where('id', $issueId)->update(['external_url' => mb_substr($url, 0, 500), 'updated_at' => now()->toDateTimeString()]);
        $this->workflow->log($issueId, 'linked', $by, data: ['target' => $target, 'url' => $url]);

        return $url;
    }

    private function github(string $title, string $message, array $facts, string $link): string
    {
        $body = "```\n" . str_replace('```', "'''", $message) . "\n```\n\n";
        foreach ($facts as $label => $value) {
            $body .= "- **{$label}:** " . str_replace(['<', '>'], ['&lt;', '&gt;'], (string) $value) . "\n";
        }
        $body .= "\n[Open in Telescope Lens]({$link})\n";

        $response = Http::timeout(10)
            ->withToken((string) config('telescope-lens.integrations.github.token'))
            ->withHeaders(['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28'])
            ->post(rtrim((string) config('telescope-lens.integrations.github.api_url', 'https://api.github.com'), '/')
                . '/repos/' . trim((string) config('telescope-lens.integrations.github.repository'), '/') . '/issues', array_filter([
                'title'  => $title,
                'body'   => $body,
                'labels' => array_values((array) config('telescope-lens.integrations.github.labels', [])) ?: null,
            ]));

        if (! $response->successful() || ! is_string($response->json('html_url'))) {
            throw new \RuntimeException('GitHub refused the issue: HTTP ' . $response->status() . ' ' . mb_substr((string) $response->json('message', ''), 0, 200));
        }

        return $response->json('html_url');
    }

    private function jira(string $title, string $message, array $facts, string $link): string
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

        $response = Http::timeout(10)
            ->withBasicAuth((string) config('telescope-lens.integrations.jira.email'), (string) config('telescope-lens.integrations.jira.token'))
            ->acceptJson()
            ->post($base . '/rest/api/3/issue', ['fields' => [
                'project'     => ['key' => (string) config('telescope-lens.integrations.jira.project')],
                'issuetype'   => ['name' => (string) config('telescope-lens.integrations.jira.issue_type', 'Bug')],
                'summary'     => $title,
                'labels'      => array_values((array) config('telescope-lens.integrations.jira.labels', [])),
                'description' => ['type' => 'doc', 'version' => 1, 'content' => array_values(array_filter([
                    $message !== '' ? ['type' => 'codeBlock', 'content' => [['type' => 'text', 'text' => $message]]] : null,
                    ['type' => 'bulletList', 'content' => $items],
                    ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Open in Telescope Lens', 'marks' => [['type' => 'link', 'attrs' => ['href' => $link]]]]]],
                ]))],
            ]]);

        if (! $response->successful() || ! is_string($response->json('key'))) {
            $errors = $response->json('errors') ?: $response->json('errorMessages') ?: [];
            throw new \RuntimeException('Jira refused the ticket: HTTP ' . $response->status() . ' ' . mb_substr(json_encode($errors) ?: '', 0, 200));
        }

        return $base . '/browse/' . $response->json('key');
    }

    private function telescopeIssues()
    {
        return \Illuminate\Support\Facades\DB::connection($this->issues->connectionName())->table('telescope_lens_issues');
    }
}
