# On a server

Examples use `/srv/shop` as the folder and `www-data` as the user of PHP-FPM. On Forge the user is mostly `forge`.

## Install

Run every `lens:` command **as the user that PHP-FPM runs as**. Queue workers and the scheduler should use it too.

```bash
ps -eo user,args | grep '[p]hp-fpm: pool'      # shows the user

cd /srv/shop
sudo -u www-data php artisan lens:install --no-interaction
sudo -u www-data php artisan lens:user you@example.com
```

No access to GitHub from the server? Copy the `lensd` file from
[the release](https://github.com/devsarto/sarto-lens/releases) there, and add `--from=/path/to/lensd`.

## Keep it running

This prints a file with your paths, user and PHP. Choose one:

```bash
php artisan lens:install --start-with=systemd
php artisan lens:install --start-with=supervisor
php artisan lens:install --start-with=scheduler     # without root
```

For systemd, save it as `/etc/systemd/system/lens-shop.service`, then:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now lens-shop
```

On Forge, add a daemon with the command `php artisan lens:start`.

## Open the dashboard

`lensd` listens on `127.0.0.1` only, so nobody on the web can reach it. An SSH tunnel opens it on your laptop, and nothing has
to be set up:

```bash
ssh -L 4880:127.0.0.1:4880 you@server       # then open http://127.0.0.1:4880
```

For a team, give it a name of its own in nginx, with HTTPS. Everybody still needs a login from `lens:user`:

```nginx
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

> [!IMPORTANT]
> Keep all three headers. They protect the login: without them a stranger can lock you out by guessing passwords, or the
> login cookie can travel without HTTPS. Behind Cloudflare or a load balancer, set `set_real_ip_from` and `real_ip_header` first.

With a port other than 443, use `$http_host` instead of `$host`. To let only your office or VPN in, add `allow 203.0.113.0/24;`
and `deny all;` to the `location`.

## Deploys

Add this at the end of your deploy script, in the folder that is live:

```bash
cd /srv/shop
php artisan config:cache
sudo -u www-data php artisan lens:install --no-interaction
```

It restarts `lensd` only when the program or a setting changed. Nothing is lost meanwhile.

- **The deploy user needs the right to run it.** Add this with `sudo visudo -f /etc/sudoers.d/lens`:

  ```
  deploy ALL=(www-data) NOPASSWD: /usr/bin/php artisan lens\:install --no-interaction
  ```

- **No `.git` on the server?** Write the commit before the release goes live: `git rev-parse HEAD > REVISION`.
- **`opcache.validate_timestamps=0`?** Reload PHP-FPM in the deploy, as you do now.
- **Releases in folders** (Envoyer, Deployer): share `storage`, run `lens:install` in `current` after the link has changed, and
  add `--path=/srv/shop/current` if it does not find the link.

## Two applications on one server

Each has its own `lensd`. Give the second one other ports:

```ini
LENS_WEB_ADDRESS=127.0.0.1:4881
LENS_PORT=4871
LENS_BROWSER_ADDRESS=127.0.0.1:4891
```

## Beside Telescope

Both can run at once. Keep Telescope's own pages out of Lens:

```ini
LENS_IGNORE_PATHS=up,telescope*
LENS_IGNORE_COMMANDS=telescope:*
```

## Update

```bash
composer update devsarto/sarto-lens
sudo -u www-data php artisan lens:install --no-interaction
```

A new `lensd` can upgrade the database, and the old one cannot open it after that. Make a [backup](backup.md) first if you may
want to go back.

## Something is wrong

Run `php artisan lens:install` again, as the user of PHP-FPM. It checks the user, the folders, the ports and whether `lensd`
runs, and says what to do.

| | |
|---|---|
| Nothing is recorded | `php artisan config:cache`, then `php artisan queue:restart` for workers |
| No dashboard | Read the log: `journalctl -u lens-shop`, or `storage/lens/lensd.log` with the scheduler |
| The port is taken | `LENS_WEB_ADDRESS=127.0.0.1:4881`, then `lens:install` |
| Does it keep up? | `curl http://127.0.0.1:4870/status`: `waiting` is empty when all is well |

## Remove it

`LENS_ENABLED=false` stops recording. To take Lens out, stop `lensd` **before** you remove the package:

```bash
sudo systemctl disable --now lens-shop
sudo rm /etc/systemd/system/lens-shop.service
sudo systemctl daemon-reload
composer remove devsarto/sarto-lens
```

`storage/lens` still has your issues: delete it when you no longer need them. Then remove the `LENS_` lines from `.env` and
Lens from your deploy script and nginx. If you use browser errors, [remove those lines first](browser.md#turn-it-off).

<sub>Not tested yet: the systemctl and supervisorctl commands by hand, Forge, Envoyer, and a proxy in front of nginx.</sub>
