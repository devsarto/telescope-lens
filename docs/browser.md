# Errors from browsers

Lens can show the errors that happen in the browsers of your visitors, each beside the Laravel request it belongs to. It is
off until you turn it on, because it opens one path of your domain to everybody.

What runs in the page is [Sentry's open-source SDK](https://github.com/getsentry/sentry-javascript) (MIT). It sends to your
own domain. Nothing is loaded from or sent to another company.

Set up Lens itself first, as in [the guide](server.md).

1. [Turn it on](#1-turn-it-on)
2. [Put it on your pages](#2-put-it-on-your-pages)
3. [Let nginx pass it on](#3-let-nginx-pass-it-on), only on a server
4. [See that it works](#4-see-that-it-works)

Then: [an API or pages on another domain](#an-api-or-pages-on-another-domain),
[pages from a cache](#pages-from-a-cache), [Content-Security-Policy](#content-security-policy),
[what is kept](#what-is-kept), [what it costs](#what-it-costs), [turn it off](#turn-it-off)

## 1. Turn it on

In `.env`:

```ini
LENS_BROWSER=true
```

`APP_URL` must be the address that people open, such as `https://shop.example.com`: only pages from there may send. Then, as
after each change of a setting; [Deploys](server.md#deploys) says as which user:

```bash
php artisan config:cache
php artisan route:cache
php artisan lens:install
```

Leave out a cache that you do not use, as on a laptop. If you started `lensd` in a terminal, stop it with Ctrl+C and start
it again: `php artisan lens:start`.

The rest is set up by the package. The public key that pages need is made from `APP_KEY`, and `lensd` gets it, the address
and the origin whenever the package starts it, with systemd, Supervisor, the scheduler or by hand.

## 2. Put it on your pages

**Pages without a build**, plain Blade: one line in the `<head>` of your layout, before your other scripts.

```blade
@lensBrowserScript
```

**A front end that is built** with Vite, such as Vue, React or Inertia: install the SDK,

```bash
npm install @sentry/browser@^11.30
```

write this in the `<head>` of your layout, before `@vite`,

```blade
@lensBrowser
```

and this as the **first** line of `resources/js/app.js`, so that it also sees errors of what is imported after it:

```js
import '../../vendor/devsarto/telescope-lens/sdk/laravel/browser/lens.js';
```

Build again with `npm run build`. Nothing of your server is in the built files: the values come with each page, so the
same build works everywhere. The build needs the folder `vendor`, so run `composer install` before it.

Vue keeps the errors of its components to itself. Hand them on:

```js
app.config.errorHandler = (error) => reportError(error);
```

`reportError` is a function of every browser. It is also how you send an error that you caught. React hands on what no error
boundary caught by itself *(Vue was tried, React and Inertia were not)*.

Use one of the two, not both on one page. A page with neither is not changed at all.

**A page that has a Sentry of its own** keeps it: two of them in one page take errors from each other. When that Sentry
starts first, Lens does not start, Sentry gets everything, and Lens gets nothing from that page. When it starts after Lens,
Lens silently gets nothing, or not everything. To use Lens on such a page, take the other one out.

## 3. Let nginx pass it on

On a laptop, with `APP_ENV=local`, there is nothing to do: the pages send to `lensd` at `http://127.0.0.1:4890`. This
needs a browser on the same computer as `lensd`.

On a server, put this in the `server` block of your application:

```nginx
location ^~ /lens-browser/api/ {
    proxy_pass http://127.0.0.1:4890/api/;
    proxy_set_header X-Forwarded-For $remote_addr;
    client_max_body_size 2m;
    access_log off;
}
```

```bash
sudo nginx -t && sudo systemctl reload nginx
```

*(The lines were tried with nginx, the two commands were not run.)* It is the same when nginx stands in front of Octane.

`X-Forwarded-For` matters: each visitor may send a number of errors in a minute, and without it all are one. Behind
Cloudflare or a load balancer let nginx find the real address first, as
[for the dashboard](server.md#the-dashboard-from-elsewhere).

With Caddy *(not run)*:

```
handle /lens-browser/api/* {
    uri strip_prefix /lens-browser
    request_body {
        max_size 2MB
    }
    reverse_proxy 127.0.0.1:4890 {
        request_buffers 2MB
    }
}
```

## 4. See that it works

```bash
php artisan lens:browser
```

Run it as the user of `lensd` too. It follows the way of an error: whether this is on, whether `lensd` runs with the
settings of now, whether it listens, and whether nginx passes on. At the first thing that is missing it stops and says
what to do. At the end it prints a link, good for an hour, to a page with a button that sends a test error, and that
says what became of it. With `php artisan serve` put `http://127.0.0.1:8000` in front of the link.

To try one of your own pages, open it, and write this in the console of the browser:

```js
reportError(new Error('a test'))
```

The error is on the dashboard under "Issues". Its page has the requests with the same trace.

**When your pages are at another address than `APP_URL`**, the test page says which origin is missing. On a laptop
`http://127.0.0.1:8000` and `http://localhost:8000` are always allowed, for `php artisan serve`. For another port:

```ini
LENS_BROWSER_ORIGINS=http://127.0.0.1:8001
```

Port 4890 is taken, or a second application on this server has Lens too? Give it another one with
`LENS_BROWSER_ADDRESS=127.0.0.1:4891`.

## An API or pages on another domain

**Your pages call an API on another domain.** Name it, and its requests are linked too:

```ini
LENS_BROWSER_APIS=https://api.example.com
```

The calls then have two more headers, `sentry-trace` and `baggage`. The CORS settings of that API must allow them, **or the
calls fail**. Laravel allows all headers, unless `config/cors.php` says otherwise. Because of them a browser also asks that API first whether it may, with a small request of its own, which it does not do for every call otherwise.

**The pages are not made by Laravel**, such as an SPA at `https://app.example.com` with Laravel as its API. Turn this on in
the API, and allow the pages:

```ini
LENS_BROWSER_ORIGINS=https://app.example.com
```

`php artisan lens:browser` then also prints the lines for that front end, with the address and the key in them.
*(The front end itself was not tried.)*

## What is linked

An error has the trace of the request that made the page, and of each `fetch` and `XMLHttpRequest` (axios) the page makes
until it is loaded again. In an application with Inertia or a router of its own that can be many: the dashboard shows the ten
nearest in time.

## Pages from a cache

The only thing in a page that belongs to one visitor is the trace, which links an error to the request. When a cache gives
the page to others:

- **Your application answers, and takes the page from a cache**, such as `Cache::remember` or a middleware that keeps
  answers: Lens puts the trace of now into the page, each time.
- **A page with `Cache-Control: public`** or `s-maxage`, or with a header for a CDN: it gets no trace.
- **The page comes from a cache and your application is not asked**: a static file that a package wrote for the web server,
  or an nginx or CDN that ignores those headers. It keeps the trace of the first visitor. The browser does not use it when
  the page is older than 10 seconds. So within the first 10 seconds an error can be linked to a wrong request.

For the same reason a visitor whose clock is wrong by more than 10 seconds has errors without the link to the page.

## Content-Security-Policy

It needs `script-src 'self'` and `connect-src 'self'`, and nothing inline. On a laptop `connect-src` also needs
`http://127.0.0.1:4890`. With a nonce, as `Vite::useCspNonce()` makes it, `@lensBrowserScript` uses it by itself; one of
your own goes in as `@lensBrowserScript($nonce)`.

## Your own lines instead of one long one

A build makes one line of your scripts. [Give Lens its source maps](server.md#source-maps-for-errors-from-browsers) in the
deploy, and an error shows your own file, line and function.

## What is kept

Of an error: its type, message and place, the address of the page without what comes after `?`, what happened just before
(clicks, calls, the console), the environment and the release. Never the IP address, headers or cookies, and not who was signed in: the linked request says
that.

**The key is not a secret.** Everybody can read it in the page and send errors with it, as with every such tool. What
protects you is that `lensd` only takes what browsers send from your pages, 60 errors a minute from one address and 600 in
all, and stores them in a database with a limit. A program can claim to be your page, so an error from a browser is never
proof of anything.

## What it costs

- **A request** of PHP that makes such a page: about 0.09 ms more. While this is on, other requests cost about 0.03 ms
  more, and while it is off nothing that could be measured. Measured on a laptop with PHP 8.5, opcache, and the
  configuration and the routes cached, against a Lens without this.
- **A page**: about 350 bytes more, before packing.
- **The script**: 125 KB, 44 KB packed. A browser loads it once and keeps it for a year. Your application serves it, not `lensd`,
  and with `defer`: a page does not wait for it. So an error in a script inside the page, while it is still loading, comes
  too early to be seen. With Vite it is part of your own files.
- **Lens stopped or slow**: pages do not notice. An error is tried once, for at most 10 seconds, two at a time, and is lost
  when `lensd` does not answer.

Why does the package bring the script? Its licence, MIT, allows it. npm alone would leave out every application without a
build, and a script from the network of another company would see your visitors. The version is part of the package and is
tested with it: 11.30.0 now.

## Turn it off

`LENS_BROWSER=false`, and the commands of step 1. The lines in your views then write nothing. Before you take the package
out, delete `@lensBrowser` or `@lensBrowserScript` from your views and the line in `app.js`: without the package Blade
shows them as text, and the build fails.
