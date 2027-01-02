# Running Sarto Lens 2.0

This guide is for a PHP developer who looks after a small Linux server: first Sarto Lens, Lens for short, on a laptop, then on the server, a
week beside Laravel Telescope, and how to take it out again.

Lens has two parts. The package in your application writes a line to a local file for each request, job and error. A
program, `lensd`, reads that file, keeps everything in one SQLite file of its own, shows the dashboard and sends alerts.
Your application's database gets no tables.

**There is no release of 2.0 yet.** So the program has to be built once from the source, and things can still change.

The commands here were run for this guide with PHP 8.5, Laravel 13 and nginx 1.29. What was not run says *(not run)*.
Those with `sudo` were run in a container where one user deploys, another has `sudo`, and `lensd` runs as `www-data`. The
examples use `/srv/shop` for the application, `www-data` for the user of PHP, and `lens.example.com`. Put yours there.

- [On a laptop](#on-a-laptop)
- [On a server](#on-a-server): [the user](#which-user), [keep it running](#keep-lensd-running),
  [the dashboard](#the-dashboard-from-elsewhere), [deploys](#deploys), [alerts](#alerts),
  [tasks](#tasks-in-jira-and-clickup), [explanations by AI](#explanations-by-ai), [backup](#backup)
- [A week beside Telescope](#a-week-beside-telescope)
- [Take it out](#take-it-out)
- [When something is wrong](#when-something-is-wrong)

Guides of their own: [errors from browsers](browser.md), and [asking Lens from your editor](mcp.md).

## On a laptop

You need Linux on x86-64 or ARM64, PHP 8.2 or later, Laravel 11, 12 or 13, and, until there is a release, Git and Go.
Any Go from 1.21 should do, because it fetches the version that the build needs. Only 1.27 was tried.

### 1. Build the program

Beside your application:

```bash
git clone https://github.com/devsarto/telescope-lens.git
telescope-lens/release/build.sh lens-build
```

`lens-build` now has `lensd` for both processors, and `lensd.sums`. `lens:install` checks the program with those sums.

### 2. Add the package

Put a copy of the package in your application, with the sums of what you built, and commit it. Then every deploy has the
same package, and `composer install` on the server needs nothing else. In the folder of the application:

```bash
mkdir -p packages/lens
git -C ../telescope-lens archive HEAD | tar -x -C packages/lens
cp ../lens-build/lensd.sums packages/lens/sdk/laravel/lensd.sums
composer config repositories.lens '{"type":"path","url":"packages/lens","options":{"symlink":false,"versions":{"devsarto/telescope-lens":"2.0.x-dev"}}}'
composer require devsarto/telescope-lens:2.0.x-dev
```

The third line matters: without it `lens:install` refuses the program that you built.

For a newer version later, run `git -C ../telescope-lens pull`, build again and delete `packages/lens`. Then run the
first three lines above again, `composer reinstall devsarto/telescope-lens`, and `lens:install` as below. `composer
update` and `composer install` do not see that the copy has changed: a deploy that keeps its `vendor` folder needs the
`reinstall` too.

### 3. Install, add yourself, start

```bash
php artisan lens:install --from=../lens-build/lensd-2.0.0-dev-linux-amd64
php artisan lens:user you@example.com
php artisan lens:start
```

On ARM64 the file ends in `arm64`. `lens:install` also looks at your server and says what is missing. It asks what should
keep `lensd` running: on a laptop `none` is fine. `lens:user` asks for a password of 10 characters or more; the e-mail is
only a name to log in with, Lens sends nothing to it. `lens:start` runs until Ctrl+C.

Open a few pages of your application, then <http://127.0.0.1:4880>.

Everything is in `storage/lens`, which Git ignores: the program, `inbox` and `lens.sqlite`.

### When port 4880 is taken

`lens:install` and `lens:start` say so, and `lensd` records all the same, without a dashboard. Choose another port in
`.env`, and run `php artisan lens:install` again:

```ini
LENS_WEB_ADDRESS=127.0.0.1:4881
```

A second application with Lens on the same computer has a `lensd` of its own. Give it `LENS_PORT=4871` as well: that is
the port of `http://127.0.0.1:4870/status`, which has the numbers of `lensd` as JSON.

## On a server

Bring the application there as always, `packages/lens` included, and copy the one `lensd` file for its processor, such as
to `/tmp`.

### Which user

Run `lensd`, and every `lens:` command, as the user that PHP-FPM runs as. PHP makes the files in `storage/lens/inbox`,
and `lensd` has to read and delete them. With one user there is nothing to set up. On Debian and Ubuntu that is mostly
`www-data`, on a server of Forge mostly `forge`. This shows it:

```bash
ps -eo user,args | grep '[p]hp-fpm: pool'
```

```bash
cd /srv/shop &&
sudo -u www-data php artisan lens:install --no-interaction --from=/tmp/lensd-2.0.0-dev-linux-amd64 &&
sudo -u www-data php artisan lens:user you@example.com
```

`lens:install` finds the running PHP-FPM and says whether it can write to the inbox. If you deploy as another user and
want `lensd` to run as that one, `lens:install` prints the commands that give both users a group.

Queue workers and the scheduler should run as the same user too: one that cannot write to the inbox records nothing.

### Keep lensd running

`lensd` starts nothing by itself: something has to start it after a reboot and after a crash. **Use one of these two.**
`php artisan lens:install --start-with=systemd` (or `supervisor`) prints the same file with your paths, user and PHP.

`lensd` runs at the lowest priority and on one processor core. It tries to stay under 64 MB of memory, and its database
under 1 GB.

#### systemd

`/etc/systemd/system/lens-shop.service`:

```ini
[Unit]
Description=Lens for /srv/shop
StartLimitIntervalSec=0

[Service]
User=www-data
WorkingDirectory=/srv/shop
ExecStart="/usr/bin/php" artisan lens:start
Restart=always
RestartSec=2

[Install]
WantedBy=multi-user.target
```

*(not run: these need root and systemd)*

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now lens-shop
systemctl status lens-shop
journalctl -u lens-shop -n 50
```

#### Supervisor

`/etc/supervisor/conf.d/lens-shop.conf`:

```ini
[program:lens-shop]
command="/usr/bin/php" artisan lens:start
directory=/srv/shop
user=www-data
autostart=true
autorestart=true
startretries=1000
stopasgroup=true
killasgroup=true
redirect_stderr=true
stdout_logfile=/var/log/lens-shop.log
stdout_logfile_maxbytes=1MB
```

*(not run)*

```bash
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl status lens-shop
```

On a server of Forge, a daemon is the same thing: the command `php artisan lens:start`, the folder of the site, and the
user `forge`. *(not run)*

Without root, Laravel's scheduler can do it: `php artisan lens:install --start-with=scheduler` prints the line.

### The dashboard from elsewhere

`lensd` listens on `127.0.0.1` only and speaks no HTTPS. Leave it so, and let nginx pass the dashboard on, on a name of
its own. It cannot be in a folder of another site, such as `example.com/lens`.

```nginx
server {
    listen 80;
    server_name lens.example.com;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl;
    server_name lens.example.com;

    ssl_certificate     /etc/letsencrypt/live/lens.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/lens.example.com/privkey.pem;

    location / {
        proxy_pass http://127.0.0.1:4880;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}
```

```bash
sudo nginx -t && sudo systemctl reload nginx
```

*(`nginx -t` was run, the reload and getting a certificate were not.)*

The login needs all three headers:

| Header | Without it |
|---|---|
| `Host` | `lensd` compares it with the address of the page a form came from. A browser that sends only `Origin` cannot log in: "This form came from another address" |
| `X-Forwarded-For` | After 10 wrong passwords in a minute an address has to wait. Without the header all visitors are one address, so anybody can keep you out. And nginx passes on what a visitor wrote in it, so somebody who guesses passwords can be a new address each time |
| `X-Forwarded-Proto` | The cookie of the login is not marked `Secure`, so a browser would also send it without HTTPS |

Set `X-Forwarded-For` to `$remote_addr`, as above: then it has only what nginx saw itself. Is something else in front of
nginx, such as Cloudflare or a load balancer? Then `$remote_addr` is that one, and all visitors are one address again.
Let nginx find the real one first, with `set_real_ip_from` and `real_ip_header`. *(not run)*

With a port that is not 443 in the address, write `proxy_set_header Host $http_host;`, which has the port.

No name or certificate yet? An SSH tunnel does for one person: `ssh -L 4880:127.0.0.1:4880 you@server`, and then
<http://127.0.0.1:4880> on your laptop. *(not run)*

### Deploys

Add this to the end of the deploy script, with the folder that is live now:

```bash
cd /srv/shop &&
php artisan config:cache &&
sudo -u www-data php artisan lens:install --no-interaction
```

`lens:install` has to run as the user of `lensd`, whoever deploys. When you deploy as that user, as on most servers of
Forge, leave `sudo -u www-data` out. Otherwise the user who deploys needs the right to run this one command without a
password. For a user `deploy` that is this line, with the `\` and the full path of your PHP, added with
`sudo visudo -f /etc/sudoers.d/lens`:

```
deploy ALL=(www-data) NOPASSWD: /usr/bin/php artisan lens\:install --no-interaction
```

Run by the wrong user, `lens:install` changes nothing, ends with an error, and says as whom to run it. When `lensd` does
not run at that moment, it also prints commands that give the folder to the user who deploys. Do not use those: `lensd`
could not start again as `www-data`.

`lens:install` restarts `lensd` only when the program or a setting changed: it stops it, and systemd or Supervisor starts
the new one. What is recorded meanwhile waits in the inbox. A new version of your application alone needs no restart.

**When the package was updated** and brings another `lensd`, `lens:install` needs the file, as the first time. Until
there is a release it cannot download it: copy the file to the server, and after the deploy run the command once by hand
with `--from=`.

Any command of the new `lensd` upgrades the database, such as `connection list`, also while the old one still runs. The old
one cannot start again after that, and says so. So replace the program and restart `lensd` at once, as `lens:install` does,
and run no command of a new `lensd` before. To go back, restore a copy from before the update.

**Settings.** With `config:cache` Laravel does not read `.env` any more. After a change of a `LENS_` setting run the
commands above, in this order.

**PHP-FPM.** With `opcache.validate_timestamps=0` PHP runs the old code, and the old cached configuration, until PHP-FPM
is reloaded: `sudo systemctl reload php8.4-fpm` *(not run)*. Do that in the deploy as before.

**The commit.** Each error says which Git commit it came from. Lens reads it from `.git` in the folder of the
application, which the user of PHP must be able to read. After `git pull` in the same folder, and with
`opcache.validate_timestamps=0`, messages have no commit until PHP-FPM is reloaded, because the old code still runs. If
a release has no `.git`, let the deploy write the file, before the release goes live:

```bash
git rev-parse HEAD > REVISION
```

`lens:install` says which commit it found.

#### Source maps, for errors from browsers

A build makes one long line of your scripts, and an error in a browser names a place in that line. With the source maps of
the build Lens shows your own file, line and function instead, and the same error stays one issue after the next build.
Let Vite make them, with `build: { sourcemap: 'hidden' }` in `vite.config.js`. `hidden` leaves the address of the map out
of the script. Then add this to the deploy, after `npm run build` and before the release goes live:

```bash
sudo -u www-data /srv/shop/storage/lens/lensd maps -delete -db /srv/shop/storage/lens/lens.sqlite public/build
```

It says how many maps it took. It has to run as the user of `lensd`, and needs the database: start `lensd` once before.
The user who deploys needs the right for this command too, as for the one above.

- **`-delete` deletes the source maps of scripts and styles from the folder afterwards.** Without that every visitor can
  read your source. The user of `lensd` needs the right to write there. If it has not, leave `-delete` out and delete them
  in the next line, as the user who built: `find public/build -name '*.js.map' -delete`.
- **Names without a hash**, such as `app.js`, are the same in each build. Then give `-release 1.4.0`, and let the page send
  the same: the package sends `LENS_RELEASE`, or else the whole id of the commit. The script has to be on the host of the page, and at the same path as below your `public` folder.
  Otherwise Lens shows the place in the script, because it cannot know which build it is from. Laravel's Vite plugin
  writes a `manifest.json` that says which names have a hash. Without it Lens knows only some of them.
- **A release that is live again** after a newer one: without `-release` Lens uses the newest map of a script, so when only
  comments had changed, the lines are those of the newer release.
- **Several front ends**: give all folders in one command. When they are deployed separately, the older one loses its maps
  after 30 days, though it is still in use.
- Issues from browsers that you have already become new ones once their maps are there, because their places change.
- The maps are in `storage/lens/lens.sqlite.maps`, with at most 500 MB (`-max-mb`). They go 30 days after a newer build
  came (`-keep`), and those of the newest build stay. The backup does not have them: run the command again after a restore.

Run it before visitors get the new scripts: an error that comes before its map is not changed later. The build has to be on
the server of `lensd`; maps cannot be sent from another one yet.

#### Several releases in folders

Envoyer, Deployer and others make a new folder for each release, and a link `current` to the newest. Then:

- **`storage` must be shared**: one folder outside of the releases, with a link to it in each release. Those tools do
  that already. `lensd`, its database and the inbox are in it, so they stay when an old release is deleted. `lensd` runs
  from the real path of that folder, not from a release.
- **The file for systemd or Supervisor names the link**, `/srv/shop/current`, never one release. `lens:install` finds the
  link. If it does not, give it: `--path=/srv/shop/current`.
- **Run `lens:install` after the link was changed**, in `/srv/shop/current`. In Envoyer that is a hook after "Activate
  New Release". *(Envoyer itself was not tried, folders and links like these were.)*
- **A release mostly has no `.git`**: write `REVISION`, as above.

### Slow requests and repeated queries

They are issues too, of the type "Performance" and with the level "warning":

- a request that took 3 seconds or more
- a query that took 1 second or more in a request
- the same `select` 10 times or more in one request, which one query could have read (N+1)

Nobody gets an alert about them. Ignore an issue on its page when it is fine as it is.

### Alerts

`lensd` can tell people about a new issue, about one that was resolved and came back, and about one that reached an
environment that they chose, such as `production`. There are three kinds:
`slack`, `mail` and `webhook`. Add one on the page "Connections" of the dashboard, which says what it needs and can send a
test.

**What each one hears of, and when.** A connection hears of everything at any time, until you choose something else on its
page:

- New issues, those that came back, or both. One that was resolved and happens again counts as one that came back, wherever
  that is, also where it never happened before. So choose both to miss nothing.
- The environments, such as `production`. Empty means all. An issue that does not say its environment is always told.
  One that began on `staging` is told when it happens on `production` for the first time, and the alert says since when it
  is known. The same is so for one that was resolved and came back on `staging` first: it is told as one that came back
  when it reaches `production`. Lens notes the environments of an issue since version 2 of its database. It does not know
  them for older issues, so it says of these that they reached `production` only after they were resolved and came back.
  It remembers 50 environments for each issue: when an issue happened in so many, such as one for each branch, one more is
  not told, not even `production`.
- Quiet hours, such as from 22:00 to 08:00, in a time zone that you choose. What happens then waits, and comes as one
  message afterwards. At most 1,000 alerts wait for each connection; what comes after that is not sent, and the page says
  how many those were. A test is sent in quiet hours too.
- A daily summary, at an hour that you choose: how many issues are new, came back and are open, and which came in
  most often since the last one. It is about all environments. It goes by when an error arrived, also when it happened
  before that. In quiet hours the summary waits until they end.

Each connection is also told when a scheduled task fails, when one did not start within five minutes of its time, and when
all run again: once each, not after every run. Lens knows a task from its runs. So one that you take out of the schedule
or give another time is told once as not started, and so is one that waits while the application is down for maintenance.

When a mail server takes an alert for some of the addresses only, the page, the log and `connection try` say for which not.
The others have it, so it is not sent again.

What is added there cannot go to this server itself or to a private network, and uses no proxy. For those, such as a mail
server on the same machine, there is a command of `lensd`:

```bash
sudo -u www-data /srv/shop/storage/lens/lensd connection add -db /srv/shop/storage/lens/lens.sqlite slack team
sudo -u www-data /srv/shop/storage/lens/lensd connection list -db /srv/shop/storage/lens/lens.sqlite
sudo -u www-data /srv/shop/storage/lens/lensd connection try -db /srv/shop/storage/lens/lens.sqlite sugskpau
sudo -u www-data /srv/shop/storage/lens/lensd connection remove -db /srv/shop/storage/lens/lens.sqlite sugskpau
```

The paths are written out because only `www-data` may look into that folder. With releases in folders, write
`/srv/shop/current/storage/lens` here and below.

`team` is a name you choose. `add` asks for the rest, such as the address of Slack's incoming webhook, and prints the id
that `try` and `remove` take, here `sugskpau`. `try` sends a made-up issue. `list` also says
what each one hears of. `connection -h` has what each kind
asks for. *(A webhook was tried for this guide; Slack and a mail server were not.)*

For links in alerts, and in tasks, Lens must know where people open the dashboard. It cannot find that out behind nginx,
so set it in `.env` when you have a name for the dashboard, and then do as after each change of a setting:

```ini
LENS_WEB_URL=https://lens.example.com
```

Without it alerts and tasks come without links. Nothing else needs it.

### Tasks in Jira and ClickUp

Add `jira` or `clickup` on the page "Connections". Then the page of each issue has a button that creates a task there,
with the error, the place, the environment, the release, how often and when it happened, and a link to the issue. After
that the page has a link to the task instead, for everybody. Lens creates no task by itself, and tells these services
nothing else: a status or a comment is not copied in either direction.

*(Both were tried against stand-ins made from the public documentation, not against Jira or ClickUp.)*

| | What it asks for |
|---|---|
| Jira Cloud | The address, such as `https://example.atlassian.net`. The e-mail of an account and [an API token](https://id.atlassian.com/manage-profile/security/api-tokens) of it, made with "Create API token" and not "with scopes". The project key, such as `SHOP`, and the type of task, such as `Task` |
| ClickUp | An API token, in ClickUp under your picture, Settings, and there under Apps, or under ClickUp API, API tokens. The number of the list: the last one in the link that "Copy link" gives for the list |

- **Use an account that can do little.** Lens can do in Jira or ClickUp what the account of the token can. In Jira it
  needs to see the project and create tasks in it.
- **A token of Jira ends**, after a year at most. From 1 March 2027 Atlassian
  [also ends one that was not used for 90 days](https://support.atlassian.com/atlassian-account/docs/what-happens-to-inactive-api-tokens/);
  "Check it" is a use too. Then the button says that Jira does not accept it: enter a new one.
- **"Check it"** tries the login, and looks for the project and the type, or the list. It creates no task.
- **Fields that your project requires:** Lens fills in the title and the description. When Jira wants more, the page
  shows what Jira says, and the field must be optional for that type of task. ClickUp does not insist on its required
  fields here.
- **When the answer got lost**, the page says that nobody knows whether there is a task. Each task has a word of its own
  in its text, such as `lens4kq7…`. The button then looks for that word first. It can miss a task that was made a few
  minutes ago, in ClickUp one that somebody moved to another list, and every task in a place that the connection does
  not lead to any more. So wait a few minutes, and look there yourself before you press it again. When the connection is
  removed, the page still says that nobody knows, and the word to look for.

### Explanations by AI

A model can say what probably went wrong in an issue, where, and what to look at next. This is off until you enter a provider on
the page "AI" of the dashboard: Anthropic, OpenAI, or another that speaks as OpenAI does, with its address. Enter the model as
the provider writes it, and give it a key of its own with a limit for what it may cost, when the provider has that.

Nothing is sent by itself. "Analyse" on an issue, and "AI Explain" on a request or job, send at once:

- the class and message of the error and of its causes, the calls of your application, with their source lines when Lens has
  them, the route or job, and its statements with a ? for each value;
- no header, input, user or path as such. The id of the user, when it has 3 characters or more, and the path are also taken out
  of the messages, and so are IP addresses, e-mail addresses, and what looks like a password, a key or the number of a card.

**Nothing can find everything.** An error message can still have the name of a person, a
telephone number, the number of a bank account (IBAN), a part of a path, or any other value, when it does not come from a
database. So can your source lines. In a statement, a value without quotes looks like the name of a column and stays.

The answer stays with the issue for everybody. A new one can be asked for when the issue happened again, or you changed the
model. **It can be wrong**, and text in an error can lead a model astray. One person can ask 20 times in an hour, and all
together 60 times. The page says how many tokens an answer used, when the provider says so.

For a model on the server itself, such as with Ollama, nothing leaves it. The page refuses such an address, so enter it there:

```bash
sudo -u www-data /srv/shop/storage/lens/lensd ai set -db /srv/shop/storage/lens/lens.sqlite
```

Say `openai`, `http://127.0.0.1:11434/v1`, no key, and the name of the model. `lensd ai try` sends one short sentence to see
whether it works, and `lensd ai remove` turns it off.

### Backup

Two files matter, both in `storage/lens`:

- `lens.sqlite` has everything: issues, numbers, users and connections.
- `lens.sqlite.key` is there when you have connections, a backup or a provider of AI. Their addresses, passwords and tokens are encrypted
  with it.

Each night Lens can put a compressed and encrypted copy of both in a storage that speaks S3, while it goes on storing. Many
hosts rent one, and programs such as Garage are one on a server of your own. Make a bucket there, and a key that may list,
read, write and delete files in this bucket only. *(Tried with Garage; no rented storage was.)*

**Set it up** on the page "Backup" of the dashboard. It asks for the address, the region, the bucket, a folder in it, the key
id and its secret, and tries them. Each Lens needs a folder of its own, or they delete each other's copies. **When you clone a
server, such as for staging, give the clone another folder before its first night.** A Lens that finds new copies of another
one deletes nothing and says so on this page, but it can find them only after a night or two.

A storage on the same server or in a private network has to be set up with this command, which asks the same. The page
refuses such an address, because everybody who can log in could look around in your network with it:

```bash
sudo -u www-data /srv/shop/storage/lens/lensd backup set -db /srv/shop/storage/lens/lens.sqlite
```

Answer one question at a time there: a secret that is pasted before it is asked for can be seen on the screen.

**Then it shows the recovery key, only this once. Keep it somewhere else than on this server**: in your password manager or
on paper. When the server is lost, that key and the storage are all you need. Without it nobody can open a copy, you
neither. So keep what opens the storage in the same place: its address, region, bucket, folder, key id and secret.

If you did not see the key, or lost it: while the folder has no copy, set the same storage up again, and you get a new one.
With copies there, run `lensd backup remove` and set it up again with another folder.

**From then on a copy is made each night** at 04:00 in the time zone of the server, and the newest 14 are kept, which gives you
two weeks to notice that something went wrong. You can change all three on the page. It also shows the last good copy, what went
wrong since then, when the next one comes and which there are, and has a button that makes one now.

- **When `lensd` did not run at that hour**, it makes one copy soon after its next start.
- **When a copy fails**, it is tried again after 10 minutes, 30 minutes, 1 hour and 2 hours, and then the next night. The page and
  the log say why. Your connections are told too: see below.
- **Old copies are deleted** only after a new one was sent and checked, and when the storage gave its complete list. Files
  with other names stay, and so does a copy that a wrong clock has dated in the future: delete that yourself. Each copy
  counts, also one that you asked for. Choose a smaller number, and the page says first how many go.

**You are told when it stops working**, through every connection for [alerts](#alerts): Slack, mail and webhooks. One message comes
when all tries of a night have failed, or when there was no good copy for 3 days for any other reason, such as a restored
server that waits for an answer. It comes again each week until a copy works, and then one says so. With
`LENS_WEB_URL` it also names the address of your dashboard, for a channel that more than one server writes to. What a connection
chose about issues and environments does not matter for this, only its quiet hours do. When you chose no hour, nothing
comes. Two things it cannot tell: that `lensd` itself does not run, so watch that with what watches your server; and old
copies that the storage does not let it delete, which only the page shows.

The same by hand:

```bash
sudo -u www-data /srv/shop/storage/lens/lensd backup now -db /srv/shop/storage/lens/lens.sqlite
sudo -u www-data /srv/shop/storage/lens/lensd backup list -db /srv/shop/storage/lens/lens.sqlite
```

Choose a quiet hour. `lensd` goes on storing meanwhile, but the disk has more to do, and some requests of your application
can wait for it when they record. With a database of 1 GB on a laptop with an encrypted disk, about 1 of 2,000 waited
longer than 50 milliseconds while the copy was made, the longest 0.6 seconds. On a slow disk it can be more.

After sending a copy `lensd` checks what the storage has, and deletes a copy that is not the same. Mostly that is one small
request. A storage that encrypts with a key of its own does not tell: then the copy is read back once, which costs as much
traffic as sending it.

The copy needs room on the disk until it is sent, mostly a third of the database or less, and it stops before less than
300 MB are free. When `lensd` is killed or the connection breaks, parts of the copy can stay in the storage and
cost money; the next one deletes them. For a server that is lost just then, set a rule in the bucket that deletes unfinished
uploads after some days.

**Restore on a new server:**

1. Bring the application there and run `lens:install`, as [above](#which-user). It starts nothing on a new server.
2. `lensd` must not run yet. If it did, stop it, and move its database away, because nothing is replaced *(the line with
   systemctl was not run)*:

   ```bash
   sudo systemctl stop lens-shop &&
   sudo -u www-data mkdir /srv/shop/storage/lens/before &&
   sudo -u www-data sh -c 'cd /srv/shop/storage/lens && mv lens.sqlite* before/'
   ```
3. Restore, as the user that `lensd` runs as. It asks for what you entered in `backup set`, and for the recovery key. It
   takes the newest copy, or the one whose name you write at the end of the line; `-list` only shows them.

   ```bash
   sudo -u www-data /srv/shop/storage/lens/lensd restore -db /srv/shop/storage/lens/lens.sqlite
   ```
4. Start `lensd`, as in [Keep lensd running](#keep-lensd-running).
5. Log in again: everybody has to. The passwords are those from when the copy was made. If you restore because somebody
   knew one, change it at once with `php artisan lens:user`.
6. If the old server still runs, stop `lensd` there, or both send alerts.
7. **Open the page "Backup".** The restored server makes no copies and deletes none until you have said where they go, because
   the old one could still use that folder. If it is gone, press the button that goes on in the same folder: as many copies
   are kept as there are then, and you can choose fewer. If not, enter another folder. `lensd backup set` does both too.

Connections work again without entering anything. An alert that was waiting when the copy was made is sent
again, so it can come twice. What happened after the copy is lost.

Requests, jobs and errors are kept for 48 hours, or as `LENS_KEEP_HOURS` says. Issues and the numbers of each hour stay.

## A week beside Telescope

Both can run at the same time: Lens does not use Telescope and changes nothing in it. Leave Telescope as it is, and add
this to `.env`, so that Lens does not record Telescope's own pages and commands:

```ini
LENS_IGNORE_PATHS=up,telescope*
LENS_IGNORE_COMMANDS=telescope:*
```

Two things to know when you compare them:

- While Telescope is on, its own statements are among the queries of each request in Lens, and need time there.
- Telescope keeps what you let it keep, Lens 48 hours, and the numbers after that.

With each error go 20 lines of your source, around the place in your code where it happened. Passwords, keys and e-mail
addresses in them are masked as in any text, which goes by names and shapes: a password that stands in the code as in
`withBasicAuth('bob', '...')` is not recognised. `LENS_CODE=false` in `.env` leaves the lines out.

A line that your code writes to the log as `error`, `critical`, `alert` or `emergency` is an issue too, with the place in
your code, when it has no exception with it. Lines that differ only in numbers and other values are one issue. Of one
request or job the first five different lines count, each once. What you write beside the text is not sent. Choose the
levels with `LENS_LOG_LEVELS=critical,alert,emergency`; empty means none.

With each request and job go the last 50 keys it used in the cache, masked in the same way: a name or a word in a key that
is a secret, but does not look like one, is not recognised. `LENS_CACHE_KEYS=false` leaves the keys out, also those of
Redis. The values in the
cache are never sent.

**To see more, choose it.** What Lens sends says nothing about a person, as far as it can know: of a header only the harmless ones,
of a statement, the cache, a mail, an event or a job never the values. When you need them to find a mistake, name them in `.env`:

```ini
LENS_SEND=query_values,jobs
```

| Name | What is sent besides |
|---|---|
| `headers` | all headers of a request and its answer |
| `ip` | the address of the visitor |
| `session` | what is in the session |
| `responses` | what was answered, when it is JSON or text |
| `query_values` | the values in statements, except in one that has a column such as `password` or `token` |
| `cache_values` | the values in the cache, and what was sent to Redis |
| `mails` | subject, addresses and text |
| `events`, `jobs` | what an event carries, and what a job was made with |
| `models` | what was written in the columns of a model, without its hidden ones |
| `calls` | headers and bodies of calls to other services |

`LENS_SEND=all` is all of them, which is meant for your laptop. They are on the page of a request or job for as long as
that is kept, 48 hours by default, and nowhere else: not in an issue, an alert, a task, or what your assistant gets over MCP.
Passwords, tokens, cookies and keys are masked in all of it, by their names and shapes: a secret that looks like any other word,
in a field with another name, is not recognised.

An issue says how many people it hits, also when they are not signed in. For each of those a request has a hash of the IP
address made with your `APP_KEY`, never the address. `LENS_COUNT_GUESTS=false` leaves it out. Of the browser only the family
is sent, such as Firefox on Linux.

**What Lens has:** errors, grouped into issues with all their calls, the commit and what was sent; requests, jobs,
commands and scheduled tasks with their queries, log messages, calls to other services, sent mails and notifications, the
last 50 events with their listeners, the last 50 changed models with the names of the columns, what the last 50 gates answered,
the last 50 commands for Redis with their keys, how often the cache was used and the last 50 keys; what belongs together by its trace; the numbers of each route and job; search; alerts.

**What Telescope has and Lens does not:** views and dumps. The values in queries and in the cache, the text of mails, what an event
carries, headers, sessions and answers are there when you choose them in `LENS_SEND`.

After the week, first turn Telescope off and work without it for some days. It needs `config:cache` again when you use
that:

```ini
TELESCOPE_ENABLED=false
```

Then remove it. If you have `app/Providers/TelescopeServiceProvider.php`, delete that first, and its line in
`bootstrap/providers.php`:

```bash
composer remove laravel/telescope
```

The tables `telescope_entries`, `telescope_entries_tags` and `telescope_monitoring` stay in your database until you drop
them. Delete the migration that Telescope put in `database/migrations`, its name ends in
`_create_telescope_entries_table.php`, or each new database gets them again. `config/telescope.php` and the two
`LENS_IGNORE_` lines can go too.

## Take it out

To stop recording for a while, `LENS_ENABLED=false` is enough, with `config:cache` and a reload of PHP-FPM.

To take it out, stop `lensd` before the package goes, or systemd starts a command for ever that is not there
*(the three lines with systemctl and the file of systemd were not run)*:

```bash
sudo systemctl disable --now lens-shop &&
sudo rm /etc/systemd/system/lens-shop.service &&
sudo systemctl daemon-reload &&
cd /srv/shop &&
composer remove devsarto/telescope-lens &&
composer config --unset repositories.lens &&
composer update --lock &&
rm -r packages/lens &&
sudo rm -r /srv/shop/storage/lens
```

`composer update --lock` changes no package: it only writes to `composer.lock` that `composer.json` is another one now.
Commit both. Then delete the `LENS_` lines in `.env`, `config/lens.php` if you made one, the line of the scheduler if you used it,
the lines in the deploy script and the site in nginx. Your application's database has nothing of Lens.

## When something is wrong

Run `php artisan lens:install` again, as the user of `lensd` and while PHP-FPM runs. It changes only what is not right,
and checks the user, the folders, the port and whether `lensd` runs.

- **No requests on the dashboard:** is the configuration cached from before Lens? Run `php artisan config:cache`.
- **No dashboard:** the log of `lensd` says why. It is in `journalctl -u lens-shop` *(not run)*, in the file that
  Supervisor's `stdout_logfile` names, or with the scheduler in `storage/lens/lensd.log`.
- **Does it keep up?** `curl http://127.0.0.1:4870/status` on the server: `waiting` is empty when all is well.
