// Run: node --test tests/js
import test from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';

const SDK = '../../resources/browser/lens.js';
const require = createRequire(import.meta.url);
const { scrubText, scrubUrl, parseStack, extensionOnly } = require(SDK);

/** The same cases the PHP side is held to (tests/Feature/Browser): what must not survive a scrub. */
const cases = JSON.parse(readFileSync(new URL('./scrub-cases.json', import.meta.url), 'utf8'));

/** Loads a fresh copy of the script against a fake page; returns the handlers it registered and what it sent. */
function loadSdk(config, location = { pathname: '/orders', search: '?page=1' }) {
  const handlers = {};
  const sent = [];
  globalThis.__LENS__ = config;
  delete globalThis.__LENS_INSTALLED__;
  globalThis.location = location;
  globalThis.addEventListener = () => {};
  globalThis.document = { addEventListener: (name, fn) => { handlers[name] = fn; } };
  globalThis.fetch = (url, init) => { sent.push(JSON.parse(init.body).events[0]); return Promise.resolve(); };
  delete require.cache[require.resolve(SDK)];
  require(SDK);

  return { handlers, sent };
}

function unload() {
  delete globalThis.document;
  delete globalThis.location;
  delete globalThis.__LENS_INSTALLED__;
}

test('URLs keep their path only', () => {
  assert.equal(scrubUrl('https://shop.test/checkout?token=abc123&email=a@b.co#section'), '/checkout');
  assert.equal(scrubUrl('https://user:pw@shop.test/a/b'), '/a/b');
  assert.equal(scrubUrl('//cdn.test/a/b?sid=1'), '/a/b');
  assert.equal(scrubUrl('/orders/48213/items'), '/orders/:id/items');
  assert.equal(scrubUrl('/invite/3f2a9c1e-7b1d-4c0e-9a55-0f6a3c9d1e22'), '/invite/:id');
  assert.equal(scrubUrl('/reset/Zk3j9xQp2LmN8vB5cR7tY1a'), '/reset/:id');
  assert.equal(scrubUrl('/u/jane@example.com'), '/u/:id');
  assert.equal(scrubUrl('/x/%3Ftoken%3Dabc'), '/x/:id');
  assert.equal(scrubUrl('/x/%253Ftoken%253Dabc'), '/x/:id');
  assert.equal(scrubUrl('blob:https://shop.test/3f2a'), '');
  assert.equal(scrubUrl('data:text/plain,secret'), '');
  assert.equal(scrubUrl('/assets/app.3f9c1a7b.js'), '/assets/app.3f9c1a7b.js');
});

for (const c of cases) {
  test(`scrub: ${c.name}`, () => {
    const out = scrubText(c.input);
    for (const forbidden of c.forbidden) assert.ok(!out.includes(forbidden), `"${forbidden}" survived in "${out}"`);
  });
}

test('messages are capped', () => assert.equal(scrubText('x'.repeat(5000)).length, 1000));

test('Chrome and Firefox stacks parse, with queries stripped from file names', () => {
  const chrome = parseStack('TypeError: x\n    at pay (https://shop.test/assets/app.js?v=9&t=secret:10:5)\n    at https://shop.test/assets/app.js:20:1');
  assert.deepEqual(chrome.map((f) => [f.fn, f.file, f.line]), [['pay', '/assets/app.js', 10], ['', '/assets/app.js', 20]]);
  const firefox = parseStack('pay@https://shop.test/assets/app.js?sid=abc:10:5\n@https://shop.test/a.js:3:1');
  assert.equal(firefox[0].file, '/assets/app.js');
  assert.equal(firefox[0].fn, 'pay');
});

test('function names are scrubbed like messages', () => {
  const frames = parseStack('at load token=abcdefghijk (https://shop.test/a.js:1:1)');
  assert.ok(!frames[0].fn.includes('abcdefghijk'));
});

test('a stack of browser extension frames alone is not the application\'s; mixed stacks keep the application\'s frames', () => {
  const extension = 'Error: x\n    at run (chrome-extension://abcdef/content.js:1:1)\n    at moz-extension://1234/inject.js:2:2';
  assert.equal(extensionOnly(extension), true);
  assert.deepEqual(parseStack(extension), []);

  const mixed = 'Error: x\n    at run (chrome-extension://abcdef/content.js:1:1)\n    at pay (https://shop.test/assets/app.js:10:5)';
  assert.equal(extensionOnly(mixed), false);
  assert.deepEqual(parseStack(mixed).map((f) => f.file), ['/assets/app.js']);

  assert.equal(extensionOnly(''), false, 'no frames is not an extension');
});

test('an error that comes only from an extension is not sent', () => {
  const { sent } = loadSdk({ key: 'k', endpoint: 'https://x.test/e', requestId: 'r' });
  globalThis.Lens.captureException({ name: 'Error', message: 'boom', stack: 'Error: boom\n    at a (chrome-extension://abc/x.js:1:1)' });
  assert.equal(sent.length, 0);

  globalThis.Lens.captureException({ name: 'Error', message: 'boom', stack: 'Error: boom\n    at a (chrome-extension://abc/x.js:1:1)\n    at b (https://shop.test/app.js:2:2)' });
  assert.equal(sent.length, 1);
  assert.deepEqual(sent[0].frames.map((f) => f.file), ['/app.js']);
  unload();
});

test('only a navigation to another page clears the request id and the page\'s dedupe; the ten events stay', () => {
  const { handlers, sent } = loadSdk({ key: 'k', endpoint: 'https://x.test/e', requestId: 'req-1' });
  const error = () => globalThis.Lens.captureException(new Error('same error'));

  error();
  error(); // identical on this page: sent once
  assert.equal(sent.length, 1);
  assert.equal(sent[0].request_id, 'req-1');

  // Inertia's event for the page that was loaded, and a visit that stays on the URL (partial reload)
  handlers['inertia:navigate']({ detail: { page: { url: '/orders?page=1' } } });
  error();
  assert.equal(sent.length, 1, 'not a navigation: still deduplicated');

  handlers['inertia:navigate']({ detail: { page: { url: '/orders?page=2' } } });
  error();
  assert.equal(sent.length, 2, 'a navigation: the same error may be reported again');
  assert.equal(sent[1].request_id, null, 'and it is no longer tied to the first page\'s request');

  // The allowance of ten per document is not renewed by navigating
  for (let i = 0; i < 20; i++) {
    handlers['inertia:navigate']({ detail: { page: { url: `/orders?page=${10 + i}` } } });
    globalThis.Lens.captureException(new Error('another ' + i));
  }
  assert.equal(sent.length, 10);
  unload();
});

test('the Vue plugin reports, then keeps the previous handler', () => {
  const { sent } = loadSdk({ key: 'k', endpoint: 'https://x.test/e' });

  let previous = 0;
  const app = { config: { errorHandler: () => { previous++; } } };
  globalThis.Lens.vue.install(app);
  app.config.errorHandler(new TypeError('boom token=abcdefghijk'), {}, 'render');

  assert.equal(previous, 1);
  assert.equal(sent.length, 1);
  assert.equal(sent[0].source, 'vue');
  assert.match(sent[0].message, /token=\[redacted\]/);
  unload();
});

test('a transport that fails is silent', () => {
  loadSdk({ key: 'k', endpoint: 'https://x.test/e' });
  globalThis.fetch = () => Promise.reject(new Error('offline'));
  assert.doesNotThrow(() => globalThis.Lens.captureException(new Error('x')));
  globalThis.fetch = () => { throw new Error('blocked'); };
  assert.doesNotThrow(() => globalThis.Lens.captureException(new Error('y')));
  unload();
});
