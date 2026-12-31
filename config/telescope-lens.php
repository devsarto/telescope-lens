<?php

return [

    // Leave unset to honour an existing Telescope configuration.
    'storage_connection' => env('TELESCOPE_DB_CONNECTION'),
    'async_events' => env('TELESCOPE_LENS_ASYNC_EVENTS', false),
    'forward_events' => env('TELESCOPE_LENS_FORWARD_EVENTS', false),
    'event_queue' => env('TELESCOPE_LENS_EVENT_QUEUE'),

    /*
    |--------------------------------------------------------------------------
    | Vector Store Driver
    |--------------------------------------------------------------------------
    | Choose where to store entry vectors:
    |   'qdrant'   — Qdrant vector database (default, recommended for most setups)
    |   'pgvector' — PostgreSQL pgvector extension (no extra service if you already use Postgres)
    */
    'vector_store' => [
        'driver' => env('TELESCOPE_VECTOR_STORE', 'qdrant'),
    ],

    'qdrant' => [
        'enabled'    => env('TELESCOPE_LENS_QDRANT_ENABLED', env('TELESCOPE_AI_QDRANT_ENABLED', true)),
        'url'        => env('QDRANT_URL', 'http://localhost:6333'),
        'collection' => env('QDRANT_COLLECTION', 'telescope_entries'),
        'api_key'    => env('QDRANT_API_KEY'),  // optional — required for Qdrant Cloud
    ],

    /*
    |--------------------------------------------------------------------------
    | pgvector settings (only used when vector_store.driver = 'pgvector')
    |--------------------------------------------------------------------------
    | Requires: `CREATE EXTENSION IF NOT EXISTS vector;` on your Postgres DB.
    | The vector column is added by telescope-lens:configure and telescope-lens:sync-entries.
    */
    'pgvector' => [
        'connection' => env('TELESCOPE_PGVECTOR_CONNECTION', null), // null = the telemetry (Telescope) connection
    ],

    'embedding' => [
        // Nothing set: none — keyword search, and nothing is sent anywhere. A key such as HF_TOKEN or
        // OPENAI_API_KEY that the app holds for its own use does not turn AI on; only a provider chosen
        // here does. (Before 1.2 those keys switched it on.)
        'provider'    => env('TELESCOPE_LENS_EMBEDDING_PROVIDER', env('TELESCOPE_AI_EMBEDDING_PROVIDER', env('TELESCOPE_LENS_PROVIDER', env('TELESCOPE_AI_PROVIDER', 'none')))),
        // Every TELESCOPE_LENS_* variable also accepts its older TELESCOPE_AI_* name; TELESCOPE_LENS_* wins.
        // The model also accepts the legacy TELESCOPE_AI_EMBEDDING_MODEL.
        // Embedding and LLM use different model families and API endpoints — they CAN share a provider
        // (and API key) but need separate model configs.
        // Use TELESCOPE_LENS_PROVIDER=openai to default both embedding and LLM to the same provider at once.
        // Empty: the provider's own default (OpenAI: text-embedding-3-small; the list is in Support\EmbeddingModels).
        'model'       => env('TELESCOPE_LENS_EMBED_MODEL', env('TELESCOPE_AI_EMBED_MODEL', env('TELESCOPE_AI_EMBEDDING_MODEL'))),
        // Vector dimension, for a model this package does not know. A known model's own dimension is
        // used whatever is set here. The pgvector column or Qdrant collection is created for it; after
        // changing to a model with another dimension: php artisan telescope-lens:sync-entries --reindex
        'dimensions'  => (int) env('TELESCOPE_LENS_EMBED_DIM', env('TELESCOPE_AI_EMBED_DIM', 0)),
        // Circuit breaker: after this many consecutive failures, stop calling the provider
        // for `failure_cooldown` seconds so a provider outage does not slow every request.
        'failure_threshold' => (int) env('TELESCOPE_LENS_EMBED_FAILURE_THRESHOLD', env('TELESCOPE_AI_EMBED_FAILURE_THRESHOLD', 3)),
        'failure_cooldown'  => (int) env('TELESCOPE_LENS_EMBED_FAILURE_COOLDOWN', env('TELESCOPE_AI_EMBED_FAILURE_COOLDOWN', 300)),   // 0 disables the breaker
        'hf_api_key'  => env('HF_TOKEN', env('HF_API_KEY')), // HF_TOKEN is the canonical HuggingFace env var
        'ollama_url'   => env('OLLAMA_URL', 'http://localhost:11434'),
        'ollama_model' => env('OLLAMA_EMBED_MODEL', 'nomic-embed-text'),
        'custom_url'   => env('TELESCOPE_LENS_EMBED_URL', env('TELESCOPE_AI_EMBED_URL')),
        // Provider-specific API keys
        'openai_api_key'  => env('OPENAI_API_KEY', env('TELESCOPE_LENS_API_KEY', env('TELESCOPE_AI_API_KEY'))),
        'mistral_api_key' => env('MISTRAL_API_KEY'),
        'jina_api_key'    => env('JINA_API_KEY'),
        'voyage_api_key'  => env('VOYAGE_API_KEY'),
        'cohere_api_key'  => env('COHERE_API_KEY'),
        'cache_ttl'    => 86400,
    ],

    'llm' => [
        // Nothing set: none. TELESCOPE_LENS_API_KEY, the key given to this package alone, selects OpenAI;
        // an OPENAI_API_KEY the app holds for its own use does not.
        'driver'    => env('TELESCOPE_LENS_LLM_DRIVER', env('TELESCOPE_AI_LLM_DRIVER', env('TELESCOPE_LENS_PROVIDER', env('TELESCOPE_AI_PROVIDER', env('TELESCOPE_LENS_API_KEY', env('TELESCOPE_AI_API_KEY')) ? 'openai' : 'none')))),
        // Providers retire models: set the *_LLM_MODEL variable to one your account can use.
        // drivers: 'openai' | 'anthropic' | 'openrouter' | 'ollama' | 'huggingface' | 'groq' | 'gemini' | 'mistral'

        'openai' => [
            'api_key'  => env('OPENAI_API_KEY', env('TELESCOPE_LENS_API_KEY', env('TELESCOPE_AI_API_KEY'))),
            'model'    => env('OPENAI_LLM_MODEL', 'gpt-6-luna'),
            'base_url' => 'https://api.openai.com/v1',
        ],

        'anthropic' => [
            'api_key' => env('ANTHROPIC_API_KEY'),
            'model'   => env('ANTHROPIC_LLM_MODEL', 'claude-haiku-5-5'),
        ],

        'openrouter' => [
            'api_key' => env('OPENROUTER_API_KEY'),
            'model'   => env('OPENROUTER_LLM_MODEL', 'openrouter/free'),
        ],

        'ollama' => [
            'url'   => env('OLLAMA_URL', 'http://localhost:11434'),
            'model' => env('OLLAMA_LLM_MODEL', 'llama3.2'),
        ],

        'huggingface' => [
            'api_key' => env('HF_TOKEN', env('HF_API_KEY')),
            'model'   => env('HF_LLM_MODEL', 'meta-llama/Llama-3.1-8B-Instruct'),
        ],

        // Groq — ultra-fast inference, OpenAI-compatible API
        'groq' => [
            'api_key' => env('GROQ_API_KEY'),
            'model'   => env('GROQ_LLM_MODEL', 'openai/gpt-oss-20b'),
        ],

        // Google Gemini
        'gemini' => [
            'api_key' => env('GEMINI_API_KEY'),
            'model'   => env('GEMINI_LLM_MODEL', 'gemini-3.5-flash-lite'),
        ],

        // Mistral AI — OpenAI-compatible with JSON mode
        'mistral' => [
            'api_key' => env('MISTRAL_API_KEY'),
            'model'   => env('MISTRAL_LLM_MODEL', 'mistral-small-latest'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue settings for IndexBatchJob
    |--------------------------------------------------------------------------
    | Indexing (search text, and embeddings when a provider is configured) runs
    | once per stored Telescope batch, on your application's default queue
    | connection. With the `sync` driver that means inside the request, after
    | the response has been sent.
    |
    |   TELESCOPE_LENS_QUEUE_CONNECTION=redis     (another connection)
    |   TELESCOPE_LENS_QUEUE=telescope            (a dedicated queue)
    |   TELESCOPE_LENS_QUEUE_CONNECTION=sync      (always inline, no worker needed)
    */
    'queue' => [
        'connection' => env('TELESCOPE_LENS_QUEUE_CONNECTION'),   // null = the app's default connection
        'name'       => env('TELESCOPE_LENS_QUEUE'),              // null = that connection's default queue
    ],

    'query_processing' => [
        'enabled'   => env('TELESCOPE_LENS_QUERY_PROCESSING', env('TELESCOPE_AI_QUERY_PROCESSING', true)),
        'cache_ttl' => 3600,
    ],

    'batch_expansion' => [
        'enabled'        => true,
        'max_siblings'   => 50,
        'priority_types' => ['exception', 'request', 'job', 'query'],
    ],

    'route' => [
        'enabled'              => true,
        'prefix'               => env('TELESCOPE_LENS_ROUTE_PREFIX', env('TELESCOPE_AI_ROUTE_PREFIX', 'telescope-lens')),
        'middleware'           => ['web'],
        'production_enabled'   => env('TELESCOPE_LENS_ROUTE_PRODUCTION', env('TELESCOPE_AI_ROUTE_PRODUCTION', false)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authorization
    |--------------------------------------------------------------------------
    | Emails that are allowed to access the Telescope Lens dashboard.
    | When empty, access is granted to anyone who can pass the gate named
    | in 'gate'. Set 'gate' to null to disable gate checking entirely
    | (not recommended for production).
    |
    | Mirrors the pattern used by Laravel Telescope and Horizon.
    */
    'authorization' => [
        // A second gate for changing issues (resolve, assign, merge, delete). Empty = everyone
        // who can view can change. Define it yourself: Gate::define('manageTelescopeLens', …).
        'manage_gate' => env('TELESCOPE_LENS_MANAGE_GATE'),
        'gate'           => env('TELESCOPE_LENS_GATE', env('TELESCOPE_AI_GATE', 'viewTelescopeLens')),
        'allowed_emails' => [],
    ],

    'rate_limit' => [
        'search'      => 100,
        'similar'     => 60,
        'inspect'     => 120,
        'ai_explain'  => 20,
        'default'     => 120,
        'per_minutes' => 1,
    ],

    /*
    |--------------------------------------------------------------------------
    | MCP server runtime limits
    |--------------------------------------------------------------------------
    | These limits protect stdio MCP clients from oversized responses and
    | accidental heavy queries.
    */
    'mcp' => [
        'max_results'        => (int) env('TELESCOPE_LENS_MCP_MAX_RESULTS', env('TELESCOPE_AI_MCP_MAX_RESULTS', 100)),
        'max_response_chars' => (int) env('TELESCOPE_LENS_MCP_MAX_RESPONSE_CHARS', env('TELESCOPE_AI_MCP_MAX_RESPONSE_CHARS', 50000)),
        'stderr_banner'      => filter_var(env('TELESCOPE_LENS_MCP_STDERR_BANNER', env('TELESCOPE_AI_MCP_STDERR_BANNER', true)), FILTER_VALIDATE_BOOLEAN),
        // Lets AI assistants resolve / ignore / reopen issues through the MCP server.
        // Off by default: reading is safe, changing your triage state is a decision.
        'allow_writes'       => filter_var(env('TELESCOPE_LENS_MCP_ALLOW_WRITES', false), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    |--------------------------------------------------------------------------
    | Mode — where issues are kept
    |--------------------------------------------------------------------------
    |   standalone  Issues live in this application's own database (default).
    |   agent       This application only reports. Events go over HTTPS to a
    |               monitor server, after the response has been sent. Nothing
    |               about issues is written to this application's database.
    |   monitor     This installation receives events from agents, groups them,
    |               sends the alerts and serves the dashboard. It notices when
    |               an agent stops reporting.
    |
    | Use agent + monitor when the tracker must survive what happens to the
    | application: its database down, its server gone. See docs/MONITOR_SERVER.md.
    */
    'mode' => env('TELESCOPE_LENS_MODE', 'standalone'),

    // Agent: the name this application reports under. Must match a key of
    // `monitor.apps` on the monitor.
    'app_name' => env('TELESCOPE_LENS_APP_NAME', env('APP_NAME', 'Laravel')),

    'agent' => [
        // The monitor's dashboard URL, e.g. https://monitor.example.com/telescope-lens
        'url'        => env('TELESCOPE_LENS_MONITOR_URL'),
        'token'      => env('TELESCOPE_LENS_MONITOR_TOKEN'),
        'timeout'    => (int) env('TELESCOPE_LENS_MONITOR_TIMEOUT', 2),
        'verify_tls' => filter_var(env('TELESCOPE_LENS_MONITOR_VERIFY_TLS', true), FILTER_VALIDATE_BOOLEAN),
        // Send a heartbeat every minute from the scheduler.
        'heartbeat'  => filter_var(env('TELESCOPE_LENS_HEARTBEAT', true), FILTER_VALIDATE_BOOLEAN),
    ],

    'monitor' => [
        // Applications allowed to report here, each with its own token (16+ characters):
        //   'shop' => ['token' => env('LENS_TOKEN_SHOP'), 'health_url' => 'https://shop.example.com/up'],
        // or in one variable: TELESCOPE_LENS_MONITOR_APPS="shop:token-one,billing:token-two"
        'apps' => env('TELESCOPE_LENS_MONITOR_APPS', []),

        // Events accepted per application per minute.
        'rate_limit'     => (int) env('TELESCOPE_LENS_MONITOR_RATE_LIMIT', 600),
        'max_payload_kb' => 512,
        // Per application, for the browser endpoint (`public_key` is safe to print in a page):
        //   'shop' => ['token' => '…', 'public_key' => 'lens_pk_…', 'allowed_origins' => ['https://shop.example.com', 'https://*.shop.example.com'],
        //              'environments' => ['production', 'staging'], 'browser_alerts' => false],

        // No heartbeat for this long = the application is reported as silent.
        'silent_after_minutes' => (int) env('TELESCOPE_LENS_SILENT_AFTER', 5),
        // Timeout of a health URL check, in seconds.
        'check_timeout'  => 5,
        // Run `telescope-lens:monitor:check` every minute from the scheduler.
        'schedule'       => filter_var(env('TELESCOPE_LENS_SCHEDULE_MONITOR', true), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    |--------------------------------------------------------------------------
    | Browser errors
    |--------------------------------------------------------------------------
    | `@lensErrors` in a layout loads a small script that reports JavaScript errors to
    | POST /api/v1/ingest/errors. The public key is not a secret: it names the application,
    | and only the listed origins may use it. In monitor mode keys and origins are set per
    | application in `monitor.apps`; here they are for this application (standalone), or for
    | the one this agent reports as (agent: set `endpoint` to the monitor's URL).
    */
    'browser' => [
        'public_key'      => env('TELESCOPE_LENS_BROWSER_KEY'),
        'allowed_origins' => array_filter(array_map('trim', explode(',', (string) env('TELESCOPE_LENS_BROWSER_ORIGINS', '')))),
        'endpoint'        => env('TELESCOPE_LENS_BROWSER_ENDPOINT'),
        // Browser errors alert only when asked to (on a monitor: `browser_alerts` per application).
        'alerts'          => filter_var(env('TELESCOPE_LENS_BROWSER_ALERTS', false), FILTER_VALIDATE_BOOLEAN),
        // Requests per minute from one IP address, and a ceiling of events per minute for one
        // key: a batch that would cross it is refused whole (429) and is not counted.
        'rate_limit_ip'   => (int) env('TELESCOPE_LENS_BROWSER_RATE_IP', 60),
        'rate_limit_key'  => (int) env('TELESCOPE_LENS_BROWSER_RATE_KEY', 600),
        'max_events'      => 20,
    ],

    /*
    |--------------------------------------------------------------------------
    | Spool and fatal errors
    |--------------------------------------------------------------------------
    | An event that cannot be recorded (database down) or sent (monitor down)
    | is kept as a small file and delivered later, by the scheduler and by the
    | next request that succeeds. Fatal errors, exhausted memory and time-limit
    | kills are written there directly by a shutdown handler.
    */
    'spool' => [
        'enabled'       => filter_var(env('TELESCOPE_LENS_SPOOL', true), FILTER_VALIDATE_BOOLEAN),
        'path'          => env('TELESCOPE_LENS_SPOOL_PATH'),   // default: storage/telescope-lens/spool
        'max_files'     => 5000,
        'max_age_hours' => 72,
        // Run `telescope-lens:spool:flush` every minute from the scheduler.
        'schedule'      => filter_var(env('TELESCOPE_LENS_SCHEDULE_SPOOL', true), FILTER_VALIDATE_BOOLEAN),
    ],

    'fatal' => [
        'capture'     => filter_var(env('TELESCOPE_LENS_CAPTURE_FATAL', true), FILTER_VALIDATE_BOOLEAN),
        // Memory held back for the shutdown handler, so it can still work after the limit is hit.
        'reserved_kb' => 256,
    ],

    /*
    |--------------------------------------------------------------------------
    | Issues — grouped exceptions that outlive `telescope:prune`
    |--------------------------------------------------------------------------
    | Every exception Telescope records is grouped into an issue by exception
    | class plus the application code that threw it. Issues keep their count,
    | first/last seen, affected users, status and a snapshot of the latest
    | occurrence in their own tables, so they survive Telescope pruning.
    */
    'issues' => [
        'enabled' => filter_var(env('TELESCOPE_LENS_ISSUES', true), FILTER_VALIDATE_BOOLEAN),

        // Exception classes (or parent classes / interfaces) that never become issues.
        'ignore_exceptions' => [
            // \Illuminate\Validation\ValidationException::class,
            // \Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class,
        ],

        // Events that never become issues, on top of the classes above.
        'ignore' => [
            // Part of the message (case-insensitive), or a regular expression: '/^Deadlock found/'.
            'messages'    => [],
            // Request paths, with * as a wildcard: 'health', 'webhooks/*'.
            'paths'       => [],
            // Part of the User-Agent header: 'UptimeRobot', 'bot'.
            'user_agents' => [],
        ],

        // Capture exceptions straight from the application's exception handler, not only
        // the ones Telescope stores. This is what gives an issue function names for every
        // frame, the chain of previous exceptions and handled / unhandled — and what keeps
        // issues coming when Telescope is not recording.
        'capture' => filter_var(env('TELESCOPE_LENS_CAPTURE', true), FILTER_VALIDATE_BOOLEAN),

        // Log lines at these levels, written without an exception, become issues too,
        // grouped by their wording. Empty array = off.
        'log_levels' => array_values(array_filter(array_map('trim', explode(',', (string) env('TELESCOPE_LENS_LOG_LEVELS', 'error,critical,alert,emergency'))))),

        // The trail shown with an issue: queries (without their values), log lines, outgoing
        // HTTP calls, queued jobs. Kept in memory and written only when an issue is recorded.
        'breadcrumbs' => [
            'enabled' => filter_var(env('TELESCOPE_LENS_BREADCRUMBS', true), FILTER_VALIDATE_BOOLEAN),
            'max'     => 30,
        ],

        // Count visitors who are not signed in as affected users. Their IP address is
        // stored only as a keyed hash.
        'count_guests' => filter_var(env('TELESCOPE_LENS_COUNT_GUESTS', true), FILTER_VALIDATE_BOOLEAN),

        // Recent occurrences kept per issue (each links back to its Telescope batch).
        'max_events_per_issue' => 50,

        // During an exception storm: how many occurrences of one issue are recorded in full
        // per minute. Beyond that they are only counted. 0 = always record in full.
        'detail_per_minute' => (int) env('TELESCOPE_LENS_ISSUE_DETAIL_PER_MINUTE', 60),

        // Stack frames stored in the issue snapshot.
        'trace_frames' => 30,

        // Used by `telescope-lens:issues:prune`.
        'retention' => [
            'resolved_days' => 90,   // delete resolved / ignored issues not seen for this long
            'stats_days'    => 30,   // keep hourly trend data this long
            // Run `telescope-lens:issues:prune` daily from the application's scheduler.
            'schedule'      => filter_var(env('TELESCOPE_LENS_SCHEDULE_PRUNE', true), FILTER_VALIDATE_BOOLEAN),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Release
    |--------------------------------------------------------------------------
    | Recorded on each issue (first seen in / last seen in). Set it from your
    | deploy script, e.g. TELESCOPE_LENS_RELEASE=$(git rev-parse --short HEAD).
    | When empty, the short git commit is read from `.git` if it exists.
    */
    'release' => env('TELESCOPE_LENS_RELEASE'),

    /*
    |--------------------------------------------------------------------------
    | Source links
    |--------------------------------------------------------------------------
    | With the repository's web address set, stack frames in your own code link
    | to the file and line on GitHub, GitLab or Bitbucket — at the release's
    | commit when the release is a commit hash, otherwise at `repository_ref`.
    */
    'source' => [
        'repository_url' => env('TELESCOPE_LENS_REPOSITORY_URL'),   // https://github.com/acme/shop
        'repository_ref' => env('TELESCOPE_LENS_REPOSITORY_REF', 'main'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Alerts — mail, Slack and webhook
    |--------------------------------------------------------------------------
    | Nothing is sent until at least one destination below is configured.
    |
    |   new        — the first time an issue is seen (once per issue)
    |   regression — an issue you resolved has happened again
    |   spike      — an open issue crossed `spike.threshold` occurrences in the
    |                current hour (at most once per `throttle_minutes`)
    |
    | Delivery runs in a queued job. With the `sync` queue driver it runs inline
    | after the response is sent — use a real queue in production.
    | Verify your setup with: php artisan telescope-lens:alerts:test
    */
    'alerts' => [
        'enabled' => filter_var(env('TELESCOPE_LENS_ALERTS', true), FILTER_VALIDATE_BOOLEAN),

        // Days the Alerts page keeps what was sent, to which channel, and whether it got there.
        'history_days' => (int) env('TELESCOPE_LENS_ALERT_HISTORY_DAYS', 30),

        'on' => [
            'new'        => true,
            'regression' => true,
            'spike'      => true,
        ],

        'mail' => [
            // Comma-separated list: TELESCOPE_LENS_ALERT_MAIL_TO="dev@acme.com,oncall@acme.com"
            'to'     => array_values(array_filter(array_map('trim', explode(',', (string) env('TELESCOPE_LENS_ALERT_MAIL_TO', ''))))),
            'mailer' => env('TELESCOPE_LENS_ALERT_MAILER'),   // null = default mailer
        ],

        'slack' => [
            // Slack "Incoming Webhook" URL: https://hooks.slack.com/services/…
            'webhook_url' => env('TELESCOPE_LENS_ALERT_SLACK_WEBHOOK'),
        ],

        'webhook' => [
            // Receives the alert as JSON. When a secret is set, the body is signed:
            //   X-Telescope-Lens-Signature: t=<unix time>,v1=<hex hmac-sha256 of "<t>.<raw body>">
            // Verify with AlertSender::verifySignature($body, $header, $secret).
            'url'    => env('TELESCOPE_LENS_ALERT_WEBHOOK_URL'),
            'secret' => env('TELESCOPE_LENS_ALERT_WEBHOOK_SECRET'),
        ],

        'spike' => [
            'threshold' => (int) env('TELESCOPE_LENS_ALERT_SPIKE_THRESHOLD', 50),   // per hour; 0 disables
        ],

        // More destinations, by name, of any type: mail, slack, webhook, teams, discord, pagerduty.
        // The settings above are channels too, named "mail", "slack" and "webhook".
        //   'oncall'  => ['type' => 'pagerduty', 'routing_key' => env('PAGERDUTY_ROUTING_KEY')],
        //   'backend' => ['type' => 'slack', 'webhook_url' => env('SLACK_BACKEND_WEBHOOK')],
        //   'teams'   => ['type' => 'teams', 'webhook_url' => env('TEAMS_WEBHOOK')],
        //   'discord' => ['type' => 'discord', 'webhook_url' => env('DISCORD_WEBHOOK')],
        //   'leads'   => ['type' => 'mail', 'to' => 'cto@acme.com,lead@acme.com'],
        'channels' => [],

        // Empty = new issues, regressions and spikes go to every channel (the `on` switches
        // above apply). With rules, each says when it fires, for which issues, and where to:
        //   ['name' => 'prod-new', 'when' => 'new', 'environment' => 'production', 'channels' => ['backend']],
        //   ['name' => 'payments', 'when' => 'new', 'class' => 'App\Exceptions\Payment*', 'channels' => ['oncall']],
        //   ['name' => 'busy',     'when' => 'spike', 'threshold' => 200, 'throttle_minutes' => 60],
        //   ['name' => 'wide',     'when' => 'users', 'threshold' => 25, 'channels' => ['oncall']],
        //   ['name' => 'escalate', 'when' => 'unresolved_for', 'hours' => 4, 'level' => 'fatal', 'channels' => ['oncall']],
        //   ['name' => 'dead-app', 'when' => 'app_silent', 'channels' => ['oncall']],
        // Filters: environment, app, level, type, class / culprit (* wildcards), handled, tag (['tenant' => 'acme']).
        'rules' => [],

        // `telescope-lens:alerts:evaluate` every five minutes: "unresolved_for" rules and snoozes that end on a date.
        'evaluate_schedule' => filter_var(env('TELESCOPE_LENS_SCHEDULE_ALERTS', true), FILTER_VALIDATE_BOOLEAN),

        'digest' => [
            'schedule' => env('TELESCOPE_LENS_DIGEST'),          // null, "daily" or "weekly" (Mondays)
            'at'       => env('TELESCOPE_LENS_DIGEST_AT', '09:00'),
            'channels' => null,                                   // null = all
        ],

        'throttle_minutes' => (int) env('TELESCOPE_LENS_ALERT_THROTTLE', 30),
        'max_per_hour'     => (int) env('TELESCOPE_LENS_ALERT_MAX_PER_HOUR', 30),   // across all issues; 0 = no cap
        'timeout'          => 5,                                                     // seconds, Slack / webhook

        'queue' => [
            'connection' => env('TELESCOPE_LENS_ALERT_QUEUE_CONNECTION'),   // null = the app's default queue
            'name'       => env('TELESCOPE_LENS_ALERT_QUEUE'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Performance
    |--------------------------------------------------------------------------
    | Off by default: when on, each sampled web request adds one UPDATE to an
    | hourly per-route rollup (count, errors, p50 / p95 / p99). Slow requests,
    | slow queries and N+1 queries become issues (type "performance") whatever
    | the sample rate. Agents keep the issues and skip the rollups.
    */
    'performance' => [
        'enabled'              => filter_var(env('TELESCOPE_LENS_PERFORMANCE', false), FILTER_VALIDATE_BOOLEAN),
        'sample_rate'          => (float) env('TELESCOPE_LENS_PERFORMANCE_SAMPLE', 1.0),   // 0.1 = one request in ten
        'issues'               => filter_var(env('TELESCOPE_LENS_PERFORMANCE_ISSUES', true), FILTER_VALIDATE_BOOLEAN),
        'slow_request_ms'      => (int) env('TELESCOPE_LENS_SLOW_REQUEST_MS', 3000),        // 0 = off
        'slow_query_ms'        => (int) env('TELESCOPE_LENS_SLOW_QUERY_MS', 1000),          // 0 = off
        'n_plus_one_threshold' => (int) env('TELESCOPE_LENS_N_PLUS_ONE', 10),               // same query this often in one request; 0 = off
        'retention_days'       => 14,
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduled tasks
    |--------------------------------------------------------------------------
    | Every task in your schedule is watched: last run, duration, failures, and
    | runs that were due and never started (checked every five minutes by
    | `telescope-lens:alerts:evaluate`). Alert rules with 'when' => 'cron' decide
    | where the notices go; without one they go to every channel.
    */
    'cron' => [
        'enabled'       => filter_var(env('TELESCOPE_LENS_CRON', true), FILTER_VALIDATE_BOOLEAN),
        'grace_minutes' => (int) env('TELESCOPE_LENS_CRON_GRACE', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Trackers — "Create GitHub issue" / "Create Jira ticket" on an issue
    |--------------------------------------------------------------------------
    */
    'integrations' => [
        'github' => [
            'token'      => env('TELESCOPE_LENS_GITHUB_TOKEN'),        // fine-grained token with Issues: write
            'repository' => env('TELESCOPE_LENS_GITHUB_REPOSITORY'),   // acme/shop
            'labels'     => ['bug'],
            'api_url'    => env('TELESCOPE_LENS_GITHUB_API', 'https://api.github.com'),
            'auto'       => env('TELESCOPE_LENS_GITHUB_AUTO', 'off'),       // off | high | medium | all
            'assignee'   => env('TELESCOPE_LENS_GITHUB_ASSIGNEE'),          // GitHub username
        ],
        'jira' => [
            'url'        => env('TELESCOPE_LENS_JIRA_URL'),            // https://acme.atlassian.net
            'email'      => env('TELESCOPE_LENS_JIRA_EMAIL'),
            'token'      => env('TELESCOPE_LENS_JIRA_TOKEN'),          // API token
            'project'    => env('TELESCOPE_LENS_JIRA_PROJECT'),        // project key, e.g. OPS
            'issue_type' => env('TELESCOPE_LENS_JIRA_ISSUE_TYPE', 'Bug'),
            'labels'     => [],

            // Open a bug by itself for issues this serious (comment on it when one comes back):
            //   high   — crashes, critical / alert / emergency logs, unhandled exceptions
            //   medium — the above plus every other error (handled exceptions, error logs)
            //   all    — also warnings: slow requests, slow queries, N+1
            //   off    — only from the "Create ticket" button (default)
            'auto'       => env('TELESCOPE_LENS_JIRA_AUTO', 'off'),
            // Jira account ID to assign automatic and manual tickets to. Empty: the project default.
            'assignee'   => env('TELESCOPE_LENS_JIRA_ASSIGNEE'),
            // When the issue is assigned in the dashboard to an e-mail Jira knows, give it to that person.
            'assign_from_dashboard' => env('TELESCOPE_LENS_JIRA_ASSIGN_FROM_DASHBOARD', true),
        ],

        // Where automatic tickets may come from ('*' for anywhere), and how many an hour at most.
        'auto_environments' => env('TELESCOPE_LENS_TICKET_AUTO_ENVIRONMENTS', 'production'),
        'auto_max_per_hour' => (int) env('TELESCOPE_LENS_TICKET_AUTO_MAX_PER_HOUR', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Privacy — what may leave your infrastructure
    |--------------------------------------------------------------------------
    | "AI explain" (per batch) and "AI root cause" (per issue) send a digest of
    | the telemetry — SQL, exception messages, URIs and, for issues, a few lines
    | of source around each application frame — to the configured LLM provider.
    |
    |   llm_analysis — false turns both features off. Search-intent parsing
    |                  (which only sends the text typed into the search box)
    |                  keeps working.
    |   redact       — mask e-mail addresses, tokens, keys and long secrets
    |                  before anything is sent to the LLM.
    |   redact_alerts — the same masking for alert text.
    |   send_source  — include source snippets in issue analysis.
    */
    'privacy' => [
        'llm_analysis'    => filter_var(env('TELESCOPE_LENS_LLM_ANALYSIS', true), FILTER_VALIDATE_BOOLEAN),
        'redact'          => filter_var(env('TELESCOPE_LENS_REDACT', true), FILTER_VALIDATE_BOOLEAN),
        // Mask the same things in alert text (mail, Slack, webhooks). Exception messages
        // often carry SQL with bound values.
        'redact_alerts'   => filter_var(env('TELESCOPE_LENS_REDACT_ALERTS', true), FILTER_VALIDATE_BOOLEAN),
        // Mask them in what is stored about an issue as well (message, breadcrumbs, context).
        // Defaults to on in production and in agent mode.
        'redact_stored'   => env('TELESCOPE_LENS_REDACT_STORED'),
        'send_source'     => filter_var(env('TELESCOPE_LENS_SEND_SOURCE', true), FILTER_VALIDATE_BOOLEAN),
        // Extra PCRE patterns to mask, e.g. '/acct_[A-Za-z0-9]+/'.
        'redact_patterns' => [],
    ],

];
