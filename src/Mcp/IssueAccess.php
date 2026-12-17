<?php

namespace DevSarto\TelescopeLens\Mcp;

use DevSarto\TelescopeLens\Services\Issues\IssueRepository;
use RuntimeException;

/** The issue tools' way in, refused when the application has issue tracking off. */
class IssueAccess
{
    public static function repository(): IssueRepository
    {
        if (! config('telescope-lens.issues.enabled', true)) {
            throw new RuntimeException('Issue tracking is disabled in this application (telescope-lens.issues.enabled).');
        }

        return app(IssueRepository::class);
    }
}
