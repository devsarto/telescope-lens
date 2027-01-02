# AI assistants

Your own assistant asks Lens over [MCP](https://modelcontextprotocol.io) what is broken, what is slow, and who changed the
line. Lens contacts no AI itself, opens no port for this, and only reads.

## Connect it

**Claude Code**, in the folder of your application:

```bash
claude mcp add lens -- php artisan lens:mcp
```

**Cursor** and others, such as in `.cursor/mcp.json`:

```json
{
  "mcpServers": {
    "lens": { "type": "stdio", "command": "php", "args": ["${workspaceFolder}/artisan", "lens:mcp"] }
  }
}
```

**A server**, over ssh with a key:

```bash
claude mcp add lens-production -- ssh -T deploy@shop.example.com 'cd /srv/shop && sudo -n -u www-data php artisan lens:mcp'
```

The deploy user needs the right to run this command, as for [deploys](server.md#deploys).

## Ask

- What is broken in production since yesterday?
- Which commit likely caused issue 21, and what was there before?
- Is the checkout slower than last week?
- Which queries cost the most time?

| Tool | Answers |
|---|---|
| `list_issues`, `get_issue` | What is broken, with stack, commit and timeline |
| `list_runs`, `get_run` | Requests, jobs, commands and scheduled tasks: latest, slowest, failed |
| `top_costs` | What takes the most time, runs or fails most, also compared with an earlier time |
| `find_commit` | The likely commit, and the Git commands that show who changed the lines and what was there before |
| `search` | A word or an id in all of it |

`find_commit` says "likely": who last changed a line did not always cause the error. In a shallow clone, `git blame` can name
the wrong person.

## Let it resolve issues

It changes nothing unless you add `--allow-resolve`:

```bash
php artisan lens:mcp --allow-resolve
```

## Before you connect production

> [!WARNING]
> Anybody can put text into Lens, for example in an address they open. Your assistant reads that text, and it can run commands.
> Lens marks recorded text as data, but that makes an attack harder, not impossible.

- Keep your assistant's question before it runs a command or opens an address.
- The company behind your model gets what the assistant reads: paths, user ids and log messages. Passwords and tokens are
  [masked](privacy.md).
- Connections, users and keys of Lens can never be read.

## It does not work

Run `php artisan lens:mcp < /dev/null`. It says nothing when all is well, or what is missing. If a PHP warning is in the way,
use `php -d display_errors=stderr artisan lens:mcp`.

<sub>The server was tried with a test client. Not tested yet: the settings of each editor.</sub>
