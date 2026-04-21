# Telescope Sarto

AI-powered search and filtering for [Laravel Telescope](https://laravel.com/docs/telescope). Adds semantic search, rich classic filters, and LLM query understanding on top of your existing Telescope data.

## Requirements

| Package | Version |
|---------|---------|
| PHP | `^8.1` |
| Laravel | `9 / 10 / 11 / 12 / 13` |
| Laravel Telescope | `^4 / ^5 / ^6` |
| Qdrant | `^1.x` (for semantic search) |

## Features

- **Classic filtering** — filter by type, date range, user, tag, batch ID, family hash, HTTP status, SQL content, log level, queue, and more
- **Semantic search** — vector embeddings via HuggingFace, Ollama, or a custom endpoint; stored in Qdrant
- **LLM query understanding** — raw natural-language query → structured intent (cleaned query + hard filters + time hint) via OpenAI, Anthropic, OpenRouter, Ollama, or HuggingFace
- **Batch expansion** — a match on one entry automatically pulls in all sibling entries from the same request lifecycle (same `batch_id`)
- **User identity search** — find all entries for a user via `?user_id=1` (uses `Auth:{id}` Telescope tag)
- **Cursor pagination** — `?before_sequence=N` for efficient paging through large result sets
- **Laravel 9–13 compatible** — tested against all supported versions via Orchestra Testbench

## Installation

```bash
composer require devsarto/telescope-sarto
```

Publish the config file:

```bash
php artisan telescope-sarto:install
```

To inject Telescope Sarto directly into the default Telescope UI, publish the override layout:

```bash
php artisan vendor:publish --tag=telescope-sarto-telescope-views
```

Run the migration to add the `search_text` column:

```bash
php artisan migrate
```

## Configuration

After publishing, edit `config/telescope-sarto.php`:

```php
return [
    'qdrant' => [
        'enabled'    => env('TELESCOPE_AI_QDRANT_ENABLED', true),
        'url'        => env('QDRANT_URL', 'http://localhost:6333'),
        'collection' => env('QDRANT_COLLECTION', 'telescope_entries'),
        'api_key'    => env('QDRANT_API_KEY'),           // optional, for hosted Qdrant
    ],

    'embedding' => [
        'provider' => env('TELESCOPE_AI_EMBEDDING_PROVIDER', 'huggingface'),
        // providers: 'huggingface' | 'ollama' | 'custom' | 'local' | 'auto'
        'model'    => env('TELESCOPE_AI_EMBEDDING_MODEL', 'all-MiniLM-L6-v2'),
        'hf_api_key'    => env('HF_API_KEY'),
        'ollama_url'    => env('OLLAMA_URL', 'http://localhost:11434'),
        'ollama_model'  => env('OLLAMA_EMBED_MODEL', 'nomic-embed-text'),
    ],

    'llm' => [
        'driver' => env('TELESCOPE_AI_LLM_DRIVER', 'openai'),
        // drivers: 'openai' | 'anthropic' | 'openrouter' | 'ollama' | 'huggingface'

        'openai' => [
            'api_key' => env('OPENAI_API_KEY'),
            'model'   => env('OPENAI_LLM_MODEL', 'gpt-4o-mini'),
        ],
        'anthropic' => [
            'api_key' => env('ANTHROPIC_API_KEY'),
            'model'   => env('ANTHROPIC_LLM_MODEL', 'claude-3-haiku-20240307'),
        ],
        'openrouter' => [
            'api_key' => env('OPENROUTER_API_KEY'),
            'model'   => env('OPENROUTER_LLM_MODEL', 'mistralai/mistral-7b-instruct'),
        ],
        'ollama' => [
            'url'   => env('OLLAMA_URL', 'http://localhost:11434'),
            'model' => env('OLLAMA_LLM_MODEL', 'llama3'),
        ],
    ],

    'query_processing' => [
        'enabled'   => env('TELESCOPE_AI_QUERY_PROCESSING', true),
        'cache_ttl' => 3600,   // seconds to cache parsed intent per unique query
    ],

    'batch_expansion' => [
        'enabled'      => true,
        'max_siblings' => 50,  // max entries to include from the same batch
    ],

    'route' => [
        'enabled'    => true,
        'prefix'     => env('TELESCOPE_AI_ROUTE_PREFIX', 'telescope-sarto'),
        'middleware' => ['web'],
    ],
];
```

### Minimal `.env` (OpenAI + HuggingFace embeddings + local Qdrant)

```dotenv
QDRANT_URL=http://localhost:6333
TELESCOPE_AI_EMBEDDING_PROVIDER=huggingface
HF_API_KEY=hf_...

TELESCOPE_AI_LLM_DRIVER=openai
OPENAI_API_KEY=sk-...
```

### Ollama only (fully local, no API keys)

```dotenv
TELESCOPE_AI_EMBEDDING_PROVIDER=ollama
OLLAMA_URL=http://localhost:11434
OLLAMA_EMBED_MODEL=nomic-embed-text

TELESCOPE_AI_LLM_DRIVER=ollama
OLLAMA_LLM_MODEL=llama3
```

## Backfill existing entries

After installing, sync your existing Telescope entries to Qdrant:

```bash
php artisan telescope-sarto:sync-entries
```

Add `--dry-run` to preview without writing to Qdrant or updating `search_text`:

```bash
php artisan telescope-sarto:sync-entries --dry-run
```

## API Endpoints

All endpoints are served under the configured prefix (default: `/telescope-sarto`).

### `GET /telescope-sarto/entries`

List recent entries with optional filters.

| Parameter | Type | Description |
|-----------|------|-------------|
| `type` | string | Entry type: `request`, `query`, `exception`, `job`, `log`, `cache`, `command`, `gate`, `model`, `notification`, `event`, `mail`, `schedule`, `redis`, `client_request` |
| `batch_id` | string | Exact batch UUID |
| `family_hash` | string | Recurring-entry family hash |
| `user_id` | int | Filter by authenticated user ID (matches `Auth:{id}` Telescope tag — only works for web request entries) |
| `user_email` | string | Filter by user email in `content.user.email` (MySQL JSON_EXTRACT; request entries only) |
| `tag` | string | Any Telescope tag (e.g. `App\Models\Order:42`, `Auth:1`, `192.168.1.1`) |
| `status` | string/int | HTTP response status code |
| `method` | string | HTTP method: `GET`, `POST`, etc. |
| `level` | string | Log level: `debug`, `info`, `warning`, `error`, `critical` |
| `queue` | string | Job queue name |
| `connection` | string | DB connection or queue connection name |
| `ability` | string | Gate/policy ability name |
| `slow` | bool | `true` to show only slow queries |
| `uri_contains` | string | Partial URI match |
| `sql_contains` | string | Partial SQL match |
| `exception_class` | string | Exception class name |
| `date_from` | date | Start date `YYYY-MM-DD` |
| `date_to` | date | End date `YYYY-MM-DD` |
| `time_from` | time | Start time `HH:MM:SS` (used with `date_from`) |
| `time_to` | time | End time `HH:MM:SS` (used with `date_to`) |
| `time_range` | string | Shorthand: `1h`, `24h`, `7d`, `30d` |
| `before_sequence` | int | Cursor pagination — entries with `sequence < N` |
| `index_only` | bool | Only return entries with `should_display_on_index=true` (default `false`) |
| `limit` | int | Max results, 1–100 (default 50) |

**Example:**

```bash
GET /telescope-sarto/entries?type=exception&time_range=24h&limit=20
GET /telescope-sarto/entries?user_id=1&type=request
GET /telescope-sarto/entries?slow=true&date_from=2024-01-01&date_to=2024-01-31
```

### `GET /telescope-sarto/entries/{uuid}`

Get full details of a single entry, including related entries from the same batch and same family hash.

```json
{
  "entry": { "uuid": "...", "type": "request", "content": {}, ... },
  "related": {
    "same_batch":  [ { "uuid": "...", "type": "query", ... } ],
    "same_family": [ { "uuid": "...", "type": "exception", ... } ]
  }
}
```

### `GET /telescope-sarto/search?q=...`

Semantic + LLM-assisted search.

1. The raw query is sent to the configured LLM which extracts `cleaned_query`, `filters`, and a `time_hint`
2. `cleaned_query` is embedded and searched in Qdrant
3. Matched batch IDs are expanded to include full request lifecycles
4. Falls back to keyword search if Qdrant or LLM is unavailable

| Parameter | Description |
|-----------|-------------|
| `q` | Search query (natural language) |
| `index_only` | `true` to search only `should_display_on_index` entries (default `true`) |
| `limit` | Max results (default 50) |
| All filter params | Same as `/entries` — override LLM-detected filters |

**Examples:**

```bash
GET /telescope-sarto/search?q=payment+gateway+timeout+errors
GET /telescope-sarto/search?q=failed+jobs+last+hour
GET /telescope-sarto/search?q=slow+database+queries&type=query
```

### `GET /telescope-sarto/types`

Returns all entry types with counts.

```json
{ "types": [{ "type": "request", "count": 1420 }, ...] }
```

### `GET /telescope-sarto/tags?q=`

Returns Telescope tags with counts. Optional `q` filter for autocomplete.

```json
{ "tags": [{ "tag": "Auth:1", "count": 42 }, ...] }
```

### `GET /telescope-sarto/family?family_hash=`

All Qdrant entries sharing the same `family_hash` (recurring exceptions, repeated slow queries).

### `GET /telescope-sarto/batch?batch_id=`

All Qdrant entries from the same HTTP request lifecycle (same `batch_id`).

### `GET /telescope-sarto/suggestions?q=`

Autocomplete for entry type names.

## How user identity search works

Telescope only records `content.user.{id,name,email}` and an `Auth:{user_id}` tag on **authenticated HTTP request entries**. Jobs, commands, and scheduled tasks run in a separate process with no user context.

To find all activity for a user:
- `?user_id=1` matches via the `Auth:1` tag (fast, indexed)
- The batch expander then pulls in all DB queries, cache hits, gate checks, etc. from those same request batches

## Running tests

```bash
composer install
./vendor/bin/pest
```

## Artisan commands

| Command | Description |
|---------|-------------|
| `telescope-sarto:install` | Publish config, optionally inject Telescope UI override, and optionally run migrations |
| `telescope-sarto:sync-entries` | Backfill all existing Telescope entries to Qdrant |
| `telescope-sarto:sync-entries --dry-run` | Preview sync without writing |
| `telescope-sarto:prune` | Remove old entries from Qdrant |
