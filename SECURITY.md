# Security policy

## Reporting a vulnerability

Please do not open a public issue for a security problem.

Report it privately through GitHub: on the repository page open **Security → Report a
vulnerability**. That creates a private advisory only the maintainers can see.

Include what you need to reproduce it: the package version, the Laravel and Telescope
versions, the configuration involved and the steps. You should get a first answer within
a few working days.

## Supported versions

Security fixes are made on the latest minor release.

## What is in scope

Telescope Lens runs inside your application and shows data Telescope has recorded, so
these are the areas that matter most:

- the dashboard and its JSON routes (authorization, CSRF, rate limits);
- the event ingest endpoint used in monitor mode (token checks, payload limits);
- what leaves your server: alert text, webhook payloads and the digests sent to an LLM
  provider (redaction);
- the MCP server (`telescope-lens:mcp-server`) and what an AI assistant can read or change.

## Hardening checklist for production

- Keep the dashboard behind your own authentication and the `viewTelescopeLens` gate.
- Leave `TELESCOPE_LENS_MCP_ALLOW_WRITES` off unless assistants should change issue state.
- Leave `TELESCOPE_LENS_REDACT` and `TELESCOPE_LENS_REDACT_ALERTS` on.
- Set a webhook secret and verify the `X-Telescope-Lens-Signature` header on the receiver.
