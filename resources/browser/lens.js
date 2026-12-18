/*
 * Telescope Lens — browser errors. No dependencies, no build step.
 * Printed into the page by @lensErrors; reads its settings from window.__LENS__.
 *
 * What leaves the browser: the error's type and message, its stack as paths and line
 * numbers, the page's path, the request id, the release. Never: query strings, fragments,
 * hosts, cookies, headers, storage, or anything typed into a form. The server scrubs
 * again, because it cannot assume this file is what sent the request.
 */
(function (root) {
  'use strict';

  var MAX_PER_PAGE = 10;       // events one page load may send
  var MAX_MESSAGE = 1000;
  var MAX_FRAMES = 30;

  // ── Scrubbing ────────────────────────────────────────────────────────────

  var MASKS = [
    [/\beyJ[\w-]{8,}\.[\w-]{8,}\.[\w-]{4,}/g, '[jwt]'],
    [/\b(Bearer|Basic)\s+[\w.~+\/=-]{8,}/gi, '$1 [redacted]'],
    [/\b(?:sk|pk|rk)[-_][\w-]{16,}/g, '[key]'],
    [/\bgh[pousr]_[A-Za-z0-9]{20,}/g, '[key]'],
    [/\bAKIA[0-9A-Z]{16}\b/g, '[key]'],
    [/\b(pass(?:word|wd)?|pwd|secret|token|api[_-]?key|access[_-]?key|auth(?:orization)?|session(?:id)?|csrf|xsrf|otp|cvv)\b(["']?\s*[:=]\s*["']?)(?!\[)[^\s"',;&}\]]{3,}/gi, '$1$2[redacted]'],
    [/[\w.%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/g, '[email]'],
    [/\b(?:\d[ -]?){13,19}\b/g, '[number]'],
    [/\b[A-Fa-f0-9]{32,}\b/g, '[hex]'],
    // A whole URL inside a message loses its query and fragment.
    [/\bhttps?:\/\/[^\s"'<>)]+/gi, function (u) { return u.replace(/[?#].*$/, ''); }],
    // and so does a protocol-relative one (//host/path?query)
    [/(^|[\s"'(=,])\/\/[^\s"'<>)]+/g, function (m, before) { return before + m.slice(before.length).replace(/[?#].*$/, ''); }]
  ];

  function scrubText(text) {
    text = String(text == null ? '' : text);
    for (var i = 0; i < MASKS.length; i++) text = text.replace(MASKS[i][0], MASKS[i][1]);
    return text.slice(0, MAX_MESSAGE);
  }

  // Browser extensions run in pages that are not the application's: their errors are not its errors.
  var EXTENSION = /^(?:chrome|moz|safari(?:-web)?|ms-browser|edge)-extension:/i;

  function scrubSegment(s) {
    var d = s;
    try { d = decodeURIComponent(decodeURIComponent(s)); } catch (e) { try { d = decodeURIComponent(s); } catch (e2) { /* keep */ } }
    if (/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(d)) return ':id';
    if (/^\d{3,}$/.test(d)) return ':id';
    // A query string, fragment, credentials or key=value pair smuggled into one (encoded) segment.
    if (/[?#@=;]/.test(d)) return ':id';
    if (/^eyJ[\w-]+\.[\w-]+\.[\w-]*$/.test(d) || /^[0-9a-f]{32,}$/i.test(d)) return ':id';
    if (/^(?=.*\d)[A-Za-z0-9_-]{20,}$/.test(d)) return ':id';
    return s;
  }

  // A URL → its path alone: no host, query, fragment or credentials; id-like segments masked.
  function scrubUrl(url) {
    if (!url) return '';
    var u = String(url).replace(/\s+/g, '');
    if (/^(?:data|blob|javascript|about|file|filesystem):/i.test(u)) return '';
    var path = u.replace(/[#?][\s\S]*$/, '').replace(/^(?:[a-z][a-z0-9+.-]*:)?\/\/[^\/]*/i, '');
    return path.split('/').map(scrubSegment).join('/').slice(0, 500);
  }

  // Chrome "  at fn (url:1:2)" and Firefox/Safari "fn@url:1:2" → [{fn, file, line, ext}]
  function rawFrames(stack) {
    var frames = [];
    String(stack || '').split('\n').forEach(function (raw) {
      var line = raw.trim(), m;
      if ((m = /^at\s+(?:(.*?)\s+\()?(.+?):(\d+):(\d+)\)?$/.exec(line)) || (m = /^(.*?)@(.+?):(\d+):(\d+)$/.exec(line))) {
        frames.push({ fn: scrubText(m[1] || '').slice(0, 255), file: m[2], line: +m[3] });
      }
    });
    return frames;
  }

  // Extension frames are left out; a stack made only of them is not this application's.
  function parseStack(stack) {
    return rawFrames(stack)
      .filter(function (f) { return !EXTENSION.test(f.file); })
      .map(function (f) { return { fn: f.fn, file: scrubUrl(f.file), line: f.line }; })
      .filter(function (f) { return f.file; })
      .slice(0, MAX_FRAMES);
  }

  function extensionOnly(stack) {
    var frames = rawFrames(stack);
    return frames.length > 0 && frames.every(function (f) { return EXTENSION.test(f.file); });
  }

  // ── Sending ──────────────────────────────────────────────────────────────

  var sent = 0;
  var seen = {};

  function uuid() {
    if (root.crypto && root.crypto.randomUUID) return root.crypto.randomUUID();
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
      var r = Math.random() * 16 | 0;
      return (c === 'x' ? r : (r & 3 | 8)).toString(16);
    });
  }

  function post(config, event) {
    // Plain text: a "simple" request, so the browser sends no preflight first.
    var url = config.endpoint + (config.endpoint.indexOf('?') === -1 ? '?' : '&') + 'key=' + encodeURIComponent(config.key);
    var body = JSON.stringify({ environment: config.environment, release: config.release, events: [event] });

    try {
      if (root.fetch) {
        // Never rejected into the page: an SDK that fails must not become an error to report.
        root.fetch(url, { method: 'POST', body: body, headers: { 'Content-Type': 'text/plain' }, keepalive: true, credentials: 'omit', mode: 'cors' })
          .then(function () {}, function () {});
      } else if (root.navigator && root.navigator.sendBeacon) {
        root.navigator.sendBeacon(url, new Blob([body], { type: 'text/plain' }));
      }
    } catch (e) { /* silent */ }
  }

  function capture(config, type, message, stack, source) {
    try {
      if (extensionOnly(stack)) return;
      var frames = parseStack(stack);
      var event = {
        id: uuid(),
        type: String(type || 'Error').replace(/[^\w.$-]/g, '').slice(0, 100) || 'Error',
        message: scrubText(message),
        source: source,
        page: scrubUrl(root.location && root.location.href),
        frames: frames,
        request_id: config.requestId,
        occurred_at: new Date().toISOString()
      };

      // The same error from the same place is sent once per page, and a page sends only so many.
      var sig = event.type + '|' + event.message + '|' + (frames[0] ? frames[0].file + ':' + frames[0].line : '');
      if (seen[sig] || sent >= MAX_PER_PAGE) return;
      seen[sig] = true;
      sent++;

      post(config, event);
    } catch (e) { /* silent */ }
  }

  function captureError(config, error, source) {
    if (error && typeof error === 'object' && (error.stack || error.message)) {
      capture(config, error.name || (error.constructor && error.constructor.name), error.message, error.stack, source);
    } else {
      capture(config, 'NonErrorThrown', typeof error === 'string' ? error : 'Non-error value thrown', '', source);
    }
  }

  // ── Hooks ────────────────────────────────────────────────────────────────

  function install(config) {
    if (!config || !config.key || !config.endpoint || root.__LENS_INSTALLED__) return;
    root.__LENS_INSTALLED__ = true;

    // The "error" event is window.onerror without taking the handler away from the application.
    root.addEventListener('error', function (e) {
      // A failed <img>/<script> has a target that is not the window and no message: not a JS error.
      if (!e || (e.target && e.target !== root && !e.error)) return;
      if (e.error) return captureError(config, e.error, 'onerror');
      if (e.filename && EXTENSION.test(e.filename)) return;
      var where = e.filename ? '\n    at ' + scrubUrl(e.filename) + ':' + (e.lineno || 0) + ':' + (e.colno || 0) : '';
      capture(config, 'Error', e.message, where, 'onerror');
    });

    root.addEventListener('unhandledrejection', function (e) {
      captureError(config, e && e.reason, 'unhandledrejection');
    });

    // Inertia: events differ by version. v1/v2 say "invalid" (a response that is not Inertia's)
    // and "exception" (an unexpected failure); v3 says "httpException" and "networkError".
    // Validation errors ("error") are the user's input, not the application's failure.
    var doc = root.document;
    if (doc && doc.addEventListener) {
      // `inertia:navigate` also fires for the page that was loaded, and for visits that stay on the
      // same URL (partial reloads): only a visit to another URL is a navigation. After one, the id
      // of the request that rendered the first page is not this page's, so it is not sent, and an
      // error seen on the page before may be reported again. The ten events a document may send
      // are not renewed: a long-lived page stays bounded.
      var lastPage = root.location ? root.location.pathname + root.location.search : '';
      doc.addEventListener('inertia:navigate', function (e) {
        var page = e && e.detail && e.detail.page;
        var url = page && typeof page.url === 'string' ? page.url : (root.location ? root.location.pathname + root.location.search : '');
        if (url === lastPage) return;
        lastPage = url;
        config.requestId = null;
        seen = {};
      });

      ['exception', 'networkError'].forEach(function (name) {
        doc.addEventListener('inertia:' + name, function (e) {
          captureError(config, e && e.detail && (e.detail.exception || e.detail.error), 'inertia');
        });
      });
      ['invalid', 'httpException'].forEach(function (name) {
        doc.addEventListener('inertia:' + name, function (e) {
          var r = e && e.detail && e.detail.response;
          capture(config, 'InertiaResponseError', 'Non-Inertia response' + (r && r.status ? ' (HTTP ' + r.status + ')' : '') + (r && r.url ? ' from ' + scrubUrl(r.url) : ''), '', 'inertia');
        });
      });
    }

    root.Lens = {
      captureException: function (error) { captureError(config, error, 'manual'); },
      captureMessage: function (message) { capture(config, 'Message', message, '', 'manual'); },
      // Vue catches errors thrown in components and only logs them: window.onerror never sees them.
      // app.use(window.Lens.vue) reports them, then lets any handler you set earlier run.
      vue: {
        install: function (app) {
          var previous = app.config.errorHandler;
          app.config.errorHandler = function (error) {
            captureError(config, error, 'vue');
            if (previous) return previous.apply(this, arguments);
            if (root.console) root.console.error(error);
          };
        }
      }
    };
  }

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = { scrubText: scrubText, scrubUrl: scrubUrl, parseStack: parseStack, extensionOnly: extensionOnly };
  }
  if (root.__LENS__) install(root.__LENS__);
})(typeof window !== 'undefined' ? window : globalThis);
