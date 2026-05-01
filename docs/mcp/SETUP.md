# MCP Setup Guide (Telescope Lens)

This package exposes a stdio MCP server via:

```bash
php artisan telescope-sarto:mcp-server
```

Use this guide for desktop and CLI coding agents.

---

## Compatibility

| Component | Supported |
|---|---|
| PHP | `^8.1` |
| Laravel | `9 / 10 / 11 / 12 / 13` |
| Telescope | `^4 / ^5 / ^6` |
| MCP transport | stdio (JSON-RPC 2.0) |

Runtime requirements:

1. `php` CLI must be available (or configure absolute PHP path).
2. `cwd` must point to your Laravel app root (where `artisan` exists).
3. App env must access Telescope DB tables.
4. Validate before client hookup:

```bash
php artisan telescope-sarto:mcp-server --health-check
```

---

## Canonical MCP server config

Use this shape for clients that support stdio server config:

```json
{
  "type": "stdio",
  "command": "php",
  "args": ["artisan", "telescope-sarto:mcp-server"],
  "cwd": "/absolute/path/to/laravel-app"
}
```

> Common mistake: `command: "telescope-sarto:mcp-server"` is invalid.

---

## Claude Desktop

`claude_desktop_config.json`:

```json
{
  "mcpServers": {
    "telescope-lens": {
      "command": "php",
      "args": ["artisan", "telescope-sarto:mcp-server"],
      "cwd": "/absolute/path/to/laravel-app"
    }
  }
}
```

---

## Cursor

Use the same stdio MCP block in Cursor MCP settings:

```json
{
  "name": "telescope-lens",
  "type": "stdio",
  "command": "php",
  "args": ["artisan", "telescope-sarto:mcp-server"],
  "cwd": "/absolute/path/to/laravel-app"
}
```

---

## Claude Code (CLI)

Register a stdio MCP server using the same invocation:

```json
{
  "type": "stdio",
  "command": "php",
  "args": ["artisan", "telescope-sarto:mcp-server"],
  "cwd": "/absolute/path/to/laravel-app"
}
```

If your environment has multiple PHP binaries, use an absolute path:

```json
{
  "command": "/usr/bin/php",
  "args": ["artisan", "telescope-sarto:mcp-server"]
}
```

---

## opencode

`~/.config/opencode/config.json` (or project `opencode.json`):

```json
{
  "mcp": {
    "telescope-lens": {
      "type": "local",
      "command": ["php", "artisan", "telescope-sarto:mcp-server"],
      "cwd": "/absolute/path/to/laravel-app",
      "enabled": true
    }
  }
}
```

Once registered, address tools in chat via `@telescope-lens`, e.g.:

```
@telescope-lens give me the latest failed jobs for user_id 1 except auth requests
```

The model will pick `search_telescope_entries` with
`type=job`, `status=failed`, `user_id=1`, and the natural-language exclusion
will be parsed by the server's query processor (LLM if configured, else SQL).

---

## GitHub Copilot CLI / Copilot Coding Agent

Copilot CLI accepts the standard stdio MCP shape. In your Copilot MCP config
(or any OpenAI/Copilot-style CLI agent):

```json
{
  "mcpServers": {
    "telescope-lens": {
      "type": "stdio",
      "command": "php",
      "args": ["artisan", "telescope-sarto:mcp-server"],
      "cwd": "/absolute/path/to/laravel-app"
    }
  }
}
```

Then in Copilot chat:

```
@telescope-lens latest 500s on /api/* in the last hour
@telescope-lens failed jobs for user 42 today, exclude auth
```

---

## Generic stdio MCP CLI

Any CLI agent that speaks stdio MCP works with the same server definition:

```json
{
  "type": "stdio",
  "command": "php",
  "args": ["artisan", "telescope-sarto:mcp-server"],
  "cwd": "/absolute/path/to/laravel-app"
}
```

---

## Health checks and troubleshooting

### 1. Health check

```bash
php artisan telescope-sarto:mcp-server --health-check
```

Expected outcome: all checks `OK` and `MCP server is ready.`

### 2. `artisan` not found

- `cwd` is wrong. Point it to Laravel app root.

### 3. `php` not found

- Use full binary path in client config.

### 4. Empty tool results

- Ensure Telescope has data.
- Confirm DB connection in app env.

### 5. Timeouts / very large responses

Tune MCP limits in `.env`:

```dotenv
TELESCOPE_AI_MCP_MAX_RESULTS=100
TELESCOPE_AI_MCP_MAX_RESPONSE_CHARS=50000
TELESCOPE_AI_MCP_STDERR_BANNER=true
```
