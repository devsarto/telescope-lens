# Errors from browsers

JavaScript errors of your visitors, linked to the Laravel request of that page. Off until you turn it on.
[Install Lens](server.md) first.

## 1. Turn it on

```ini
LENS_BROWSER=true
```

`APP_URL` must be the address that people open. Then:

```bash
php artisan config:cache && php artisan route:cache     # only if you use these caches
php artisan lens:install
```

## 2. Add it to your pages

**Blade without a build:** one line in the `<head>`, before other scripts.

```blade
@lensBrowserScript
```

**Vite** (Vue, React, Inertia): `npm install @sentry/browser@^11.30`, put `@lensBrowser` before `@vite` in the `<head>`, and make
this the **first** line of `resources/js/app.js`:

```js
import '../../vendor/devsarto/sarto-lens/sdk/laravel/browser/lens.js';
```

In Vue, also hand on the errors of components:

```js
app.config.errorHandler = (error) => reportError(error);
```

Use one of the two, and not on a page that already has Sentry: they take errors from each other.

## 3. On a server: nginx

Not needed with `APP_ENV=local`. In the `server` block of your application:

```nginx
location ^~ /lens-browser/api/ {
    proxy_pass http://127.0.0.1:4890/api/;
    proxy_set_header X-Forwarded-For $remote_addr;
    client_max_body_size 2m;
    access_log off;
}
```

## 4. Check it

```bash
php artisan lens:browser
```

It stops at the first thing that is missing and says what to do. At the end it prints a link to a page that sends a test error.

## Source maps

They turn `app-4f2a.js:1:48213` into your own file and line. In `vite.config.js`:

```js
build: { sourcemap: 'hidden' }
```

In the deploy, after `npm run build` and **before** the release goes live:

```bash
sudo -u www-data storage/lens/lensd maps -delete -db storage/lens/lens.sqlite public/build
```

`-delete` removes the maps from the public folder, so that visitors cannot read your source. Several front ends go in one
command. If your file names have no hash, add `-release 1.4.0` and set `LENS_RELEASE` to the same.

## Other domains

| | |
|---|---|
| Your pages call an API elsewhere | `LENS_BROWSER_APIS=https://api.example.com`. Its CORS settings must allow the headers `sentry-trace` and `baggage`, or the calls fail |
| The pages are not made by Laravel, such as an SPA | `LENS_BROWSER_ORIGINS=https://app.example.com` in the API. `php artisan lens:browser` prints the lines for the front end |
| Another port on your laptop | `LENS_BROWSER_ORIGINS=http://127.0.0.1:8001` |

## Good to know

- **Privacy.** No IP address, cookies, headers or query string is kept.
- **The key in the page is public**, as with every such tool. `lensd` takes only errors from your pages, and at most 60 a minute
  from one address.
- **Cost.** About 0.1 ms for each page, and one script of 44 KB that is loaded once. If Lens is down, pages do not notice.
- **Content-Security-Policy.** `script-src 'self'` and `connect-src 'self'` are enough. A nonce from Vite is used by itself.
- **Cached pages.** If nginx or a CDN ignores `Cache-Control`, an error in the first 10 seconds can be linked to a wrong request.

## Turn it off

Set `LENS_BROWSER=false` and run the commands of step 1. Before you remove the package, delete `@lensBrowser` or
`@lensBrowserScript` from your views and the import from `app.js`, or the build fails.

<sub>Tried with Blade, Vite and Vue in Chromium and Firefox. Not tested yet: React, Inertia, and an SPA on another domain.</sub>
