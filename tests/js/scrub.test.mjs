// Run: node --test tests/js
import test from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const { scrubText, scrubUrl, parseStack } = createRequire(import.meta.url)('../../resources/browser/lens.js');

test('URLs keep their path only', () => {
  assert.equal(scrubUrl('https://shop.test/checkout?token=abc123&email=a@b.co#section'), '/checkout');
  assert.equal(scrubUrl('https://user:pw@shop.test/a/b'), '/a/b');
  assert.equal(scrubUrl('/orders/48213/items'), '/orders/:id/items');
  assert.equal(scrubUrl('/invite/3f2a9c1e-7b1d-4c0e-9a55-0f6a3c9d1e22'), '/invite/:id');
  assert.equal(scrubUrl('/reset/Zk3j9xQp2LmN8vB5cR7tY1a'), '/reset/:id');
  assert.equal(scrubUrl('/u/jane@example.com'), '/u/:id');
  assert.equal(scrubUrl('blob:https://shop.test/3f2a'), '');
  assert.equal(scrubUrl('/assets/app.3f9c1a7b.js'), '/assets/app.3f9c1a7b.js');
});

test('messages lose tokens, secrets, emails, card numbers and URL queries', () => {
  const cases = [
    ['Bearer abcdef1234567890abcdef', /Bearer \[redacted\]/],
    ['token=abcdefghijk failed', /token=\[redacted\]/],
    ['{"password":"hunter2hunter2"}', /\[redacted\]/],
    ['api_key: sk_live_abcdefghijklmnop1234', /\[redacted\]|\[key\]/],
    ['jwt eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.abcdefghij', /\[jwt\]/],
    ['mail jane.doe@example.com now', /\[email\]/],
    ['card 4242 4242 4242 4242', /\[number\]/],
    ['GET https://api.test/v1/me?access=zzz&x=1#frag failed', /api\.test\/v1\/me failed/],
  ];
  for (const [input, expected] of cases) {
    const out = scrubText(input);
    assert.match(out, expected, input);
    assert.doesNotMatch(out, /hunter2|abcdefghijk |4242 4242|jane\.doe|zzz|eyJzdWIi|abcdef1234567890/, input);
  }
});

test('messages are capped', () => assert.equal(scrubText('x'.repeat(5000)).length, 1000));

test('Chrome and Firefox stacks parse, with queries stripped from file names', () => {
  const chrome = parseStack('TypeError: x\n    at pay (https://shop.test/assets/app.js?v=9&t=secret:10:5)\n    at https://shop.test/assets/app.js:20:1');
  assert.deepEqual(chrome.map((f) => [f.fn, f.file, f.line]), [['pay', '/assets/app.js', 10], ['', '/assets/app.js', 20]]);
  const firefox = parseStack('pay@https://shop.test/assets/app.js?sid=abc:10:5\n@https://shop.test/a.js:3:1');
  assert.equal(firefox[0].file, '/assets/app.js');
  assert.equal(firefox[0].fn, 'pay');
});

test('the Vue plugin reports, then keeps the previous handler', async () => {
  globalThis.__LENS__ = { key: 'k', endpoint: 'https://x.test/e' };
  const calls = [];
  globalThis.fetch = (url, init) => { calls.push(JSON.parse(init.body).events[0]); return Promise.resolve(); };
  globalThis.addEventListener = () => {};
  const { createRequire: cr } = await import('node:module');
  const load = cr(import.meta.url);
  delete load.cache[load.resolve('../../resources/browser/lens.js')];
  load('../../resources/browser/lens.js');

  let previous = 0;
  const app = { config: { errorHandler: () => { previous++; } } };
  globalThis.Lens.vue.install(app);
  app.config.errorHandler(new TypeError('boom token=abcdefghijk'), {}, 'render');

  assert.equal(previous, 1);
  assert.equal(calls.length, 1);
  assert.equal(calls[0].source, 'vue');
  assert.match(calls[0].message, /token=\[redacted\]/);
});
