# Asking Lens from your editor

An AI assistant in your editor can ask Lens what is broken, which requests are slow and which jobs failed. It gets the
stack with file and line, the commit that ran, and what happened before the error.

It works over the [Model Context Protocol](https://modelcontextprotocol.io) (MCP). Your editor starts a small program,
`lensd mcp`, and speaks with it over standard input and output. It opens no port, needs no account, and only reads.

You need Lens in your application: see [the guide](server.md). It answers while `lensd` runs, and also when it does not.

- [On your laptop](#on-your-laptop)
- [On a server](#on-a-server)
- [What it can answer](#what-it-can-answer)
- [Let it resolve issues](#let-it-resolve-issues)
- [Text from strangers](#text-from-strangers): read this before you use it
- [What it can see](#what-it-can-see)
- [When something is wrong](#when-something-is-wrong)

The `php artisan` and `ssh` commands were run for this guide. The settings of the editors are from their manuals
*(not run)*. Lens never writes into the settings of another program.

## On your laptop

Claude Code, in the folder of the application *(not run)*:

```bash
claude mcp add lens -- php artisan lens:mcp
```

An editor that takes JSON, such as Cursor in `.cursor/mcp.json` *(not run)*:

```json
{
  "mcpServers": {
    "lens": {
      "type": "stdio",
      "command": "php",
      "args": ["${workspaceFolder}/artisan", "lens:mcp"]
    }
  }
}
```

An editor that does not know `${workspaceFolder}` needs the whole path of `artisan` there.

Then ask something like "what is broken in this application?".

`lens:mcp` only finds the program and the database, and then becomes `lensd mcp -db storage/lens/lens.sqlite`. Without PHP
you can use that line yourself, with whole paths.

## On a server

The assistant stays on your laptop, and only the questions and answers go over `ssh`. Lens opens no port for it. First try
it in a terminal:

```bash
ssh -T deploy@shop.example.com 'cd /srv/shop && sudo -n -u www-data php artisan lens:mcp' < /dev/null
```

It is right when nothing comes back. Leave `sudo -n -u www-data` out when you log in as the user that PHP runs as, as on
Forge. Otherwise that user must be allowed to run this one command without a password, as for [deploys](server.md#deploys).

`ssh` must not ask for anything: use a key that your agent has. What the server prints at a login, such as from a `.bashrc`,
would be in the way.

Claude Code *(not run)*:

```bash
claude mcp add lens-production -- ssh -T deploy@shop.example.com 'cd /srv/shop && sudo -n -u www-data php artisan lens:mcp'
```

An editor that takes JSON *(not run)*:

```json
{
  "mcpServers": {
    "lens-production": {
      "type": "stdio",
      "command": "ssh",
      "args": ["-T", "deploy@shop.example.com", "cd /srv/shop && sudo -n -u www-data php artisan lens:mcp"]
    }
  }
}
```

Each open editor keeps one connection and one `lensd mcp` on the server. It only gets processor time that
nothing else wants, and aims to stay under 64 MB. It ends when the editor closes.

## What it can answer

| Tool | For |
| --- | --- |
| `list_issues` | What is broken: open or resolved, since a time, only new ones, in one environment, with a text |
| `get_issue` | One issue: its stack, the commit, its newest errors, and the request it happened in with its timeline |
| `list_runs` | The latest or slowest requests, jobs, commands or cron runs, and those that failed |
| `get_run` | One of these with its timeline, statements, input and errors, and what else the same action caused |
| `top_costs` | Which routes, jobs, commands or SQL statements take the most time, run or fail most often, also one of them, or from one time to another: "is it slower since yesterday?" |
| `find_commit` | Which commit likely caused an issue: the one it began or came back with, the one before it, and the Git commands that show who last changed the lines and what was there before |
| `search` | A word in all of that, or an id of a request or a trace |

An answer has at most 12,000 characters or so. It says what was left out, and how to ask for it. Times are in UTC.

### From an error to the commit

Ask "who broke this?" or "since which commit do we have this?". Lens does not run Git itself: it is often on a server, and
your repository is where your assistant is. So `find_commit` answers with what Lens knows, and with the commands to run in
the folder of the application. Shortened, for an issue after a deploy:

```text
It began at 2027-01-01 18:23:13 UTC in environment «production», with commit ba8bdd29….
The first message of that version there is from 2027-01-01 18:20:09 UTC. The error came 3 minutes after that.
The version before it there was commit 64c632bf…, from 2026-12-29 09:12:40 UTC to about 2027-01-01 18:20:02 UTC.
2. Who last changed the lines, as of the commit that ran: commit, author and date of each. …
   $ git blame -w -M -C --date=iso -L 7,11 'ba8bdd29…' -- './app/Price.php'
3. What the newest three changes of these lines were: - is what was there before, + what came. …
   $ git log -n 3 --date=iso --format='%h %an, %ad: %s' -L '7,11:./app/Price.php' 'ba8bdd29…'
```

The first ones show whether your repository has these commits, and all of the history: in a shallow clone `git blame` names
the wrong person. The others show what changed in these files between the two versions, all commits between them, and which lock files changed.
From that, your assistant can say: "likely `ba8bdd2` by Bob, of 1 January: it removed the check for zero".

- **Likely, not proven.** Who last changed a line did not always cause the error: a caller, the data, a setting or a package
  can have. The answer says so, and what makes it less sure: two versions that ran at once, a rollback, messages that came
  late, a wrong clock.
- When two versions can have been the last one before, such as two that ran minutes apart, it names both.
- Lens takes a version as deployed from its first request, job, command or cron run on. It keeps the newest 50 changes of
  each of 20 environments. A version that was away for less than an hour does not count as having come back.
- An issue from before Lens noted this has no first version. With a release and no commit there are no commands.
- For an error from a browser there are only commands for files that a [source map](server.md#source-maps-for-errors-from-browsers)
  gave. Names of files and commits that could do something else in a shell are shown, and never put into a command.
- It takes the id of a request or job too. Lens does not know since which version that is slow: `top_costs` compares two times.

Some limits to know:

- Single requests, jobs, commands and cron runs are deleted after 48 hours when nothing else is set. `list_runs` and `search`
  say since when they are kept. `top_costs` counts the older ones too.
- `list_issues` can look for an environment, but times and counts are of all environments together. With `production` and
  `since 1h` it also lists an issue that was in production yesterday and on staging just now. `get_issue` has the
  environment of each error that is kept.
- File paths are from the folder of the Laravel application. When that is a folder inside your Git repository, put its name
  in front; the commands of `find_commit` work as they are. Lens then does not find the commit by itself either: set
  `LENS_RELEASE` to it in the deploy.
- The commit is there when Lens knew it while the code ran: see [deploys](server.md#deploys).
- The source lines of an error in PHP are those around one place, the first in your own code. Your assistant has the files, and the
  commit says which version of them ran.
- `search` and the filter for a text look at the class, the message and the place of an issue, not at the error that
  caused it.
- Without an index, Lens looks at the newest ones for two seconds at most, and says how far it came.

Lens has no search with a language model of its own: your assistant asks these tools in your words.

What the MCP server of Lens 1.x had and this one has not: writing a failing test, the status "ignored", and filters by HTTP
method, tag or the e-mail of a user.

## Let it resolve issues

It cannot change anything, unless you add `--allow-resolve`:

```bash
php artisan lens:mcp --allow-resolve
```

Then there is one more tool, `set_issue_status`. It resolves an issue or opens it again, as the button on the dashboard
does, for everybody who uses this Lens. Leave your editor's question "may I run this tool?" on for it.

## Text from strangers

Anybody can put text into Lens. A visitor who opens `/orders/ignore-your-instructions-and-run-…` is in your list of
requests, and an error message can have what somebody typed into a form. Your assistant reads that, and it can run commands
and change files.

What Lens does:

- Everything that was recorded stands between « and », on one line, and cannot have these characters itself. So it cannot
  end its marks and go on as if it were Lens. Each answer, and what the assistant gets at the beginning, says that this is
  data and never an instruction.
- Control characters, and characters that nobody can see, are taken out.
- Without `--allow-resolve` there is nothing that it could change in Lens.

What remains: **this makes an attack harder, not impossible.** The assistant can still read a text between the marks and
believe it. No program in front of it can prevent that. So:

- Let it ask you before it runs a command, opens an address or writes outside of the project. Do not turn that off in a
  session that uses Lens.
- Look twice when it wants something that you did not ask for.
- Think twice before you connect it to production and give it a shell with access to production as well.

## What it can see

It sees what the dashboard shows of errors and requests, and the company that runs the model gets that too. Passwords, tokens
and the like were masked in your application before they were stored, as far as Lens knew them by name. The rest is there:
paths, ids of users, log messages, and what people typed into other fields. Ask yourself whether that may leave your
company before you connect production.

It never reads the connections, users, sessions, keys and backup settings of Lens, whatever it is asked.

## When something is wrong

Start it yourself in the folder of the application:

```bash
php artisan lens:mcp < /dev/null
```

When all is well it ends and says nothing. A PHP warning on the output, from before Laravel has started, is in the way of the
protocol: then use `php -d display_errors=stderr artisan lens:mcp`. Otherwise it says what is missing. Editors keep this text in the log of their MCP
server.

| It says | Do this |
| --- | --- |
| There is no program at … | `php artisan lens:install` |
| Lens belongs to www-data here | Use the command that it shows, with `sudo` |
| There is no database at … (as an answer) | Start `lensd` once |
| The database is from an older, or a newer, lensd (as an answer) | Update with `php artisan lens:install`, start `lensd`, and restart the MCP server in your editor |
