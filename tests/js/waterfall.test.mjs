// Run: node --test tests/js
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

// The page's own helper, as the page includes it (a Blade partial that holds plain JavaScript).
const source = readFileSync(new URL('../../resources/views/js/waterfall.blade.php', import.meta.url), 'utf8');
const lensTimelineBars = new Function(`${source}; return lensTimelineBars;`)();

const entry = (uuid, duration_own_ms, extra = {}) => ({ uuid, duration_own_ms, ...extra });

test('every bar starts at the left edge and is scaled alone against the measured request time', () => {
  const bars = lensTimelineBars([entry('req', 200), entry('a', 50), entry('b', 100), entry('c', 10)], 'req', 200);

  assert.deepEqual(bars.a, { state: 'timed', width: 25 });
  assert.deepEqual(bars.b, { state: 'timed', width: 50 });
  assert.deepEqual(bars.c, { state: 'timed', width: 5 });
  assert.equal(bars.req, undefined, 'the request itself is the scale, not a bar');
});

test('durations are never added up or placed one after another', () => {
  // Nested spans: the parent holds the children, so a sum would be larger than the parent. Each bar is its own.
  const bars = lensTimelineBars([
    entry('req', 100), entry('outer', 80, { type: 'span', depth: 0 }), entry('inner1', 30, { depth: 1 }), entry('inner2', 40, { depth: 1 }),
  ], 'req', 100);

  assert.equal(bars.outer.width, 80);
  assert.equal(bars.inner1.width, 30);
  assert.equal(bars.inner2.width, 40);
});

test('a duration that was not measured is not a duration of zero', () => {
  const bars = lensTimelineBars([entry('req', 100), entry('log', null), entry('gone', undefined), entry('zero', 0), entry('nan', 'x')], 'req', 100);

  assert.equal(bars.log.state, 'missing');
  assert.equal(bars.gone.state, 'missing');
  assert.equal(bars.nan.state, 'missing');
  assert.equal(bars.zero.state, 'zero');
  assert.ok(bars.zero.width > 0, 'a measured zero is a hairline');
  assert.equal(bars.log.width, 0, 'a missing one draws nothing');
});

test('without a measured request time the longest entry fills the lane', () => {
  const bars = lensTimelineBars([entry('a', 10), entry('b', 40)], null, null);
  assert.equal(bars.b.width, 100);
  assert.equal(bars.a.width, 25);
});

test('an entry longer than the request is capped, never drawn past the lane', () => {
  // A job that ran on after the request ended, or a clock that disagrees.
  const bars = lensTimelineBars([entry('req', 100), entry('job', 400)], 'req', 100);
  assert.equal(bars.job.width, 100);
});

test('the order of entries, a truncated list and a reversed one change no bar', () => {
  const entries = [entry('req', 100), entry('a', 20), entry('b', 60)];
  const forward = lensTimelineBars(entries, 'req', 100);

  assert.deepEqual(lensTimelineBars([...entries].reverse(), 'req', 100), forward);
  assert.deepEqual(lensTimelineBars(entries.slice(0, 2), 'req', 100).a, forward.a);
});

test('commands, sync jobs and queued jobs are scaled the same way: by their own measured time', () => {
  const command = lensTimelineBars([entry('cmd', 1000), entry('q', 250)], 'cmd', 1000);
  assert.equal(command.q.width, 25);

  // A sync job inside a request is an entry with its own duration, not added to what ran inside it
  const sync = lensTimelineBars([entry('req', 500), entry('job', 300, { type: 'job' }), entry('q', 100)], 'req', 500);
  assert.equal(sync.job.width, 60);
  assert.equal(sync.q.width, 20);

  // A queued job's run has no measured time of its own on the timeline of the batch that holds it: the longest entry sets the scale
  const queued = lensTimelineBars([entry('q1', 100), entry('q2', 50)], 'dispatching-request', null);
  assert.equal(queued.q1.width, 100);
  assert.equal(queued.q2.width, 50);
});

test('an empty timeline has no bars', () => {
  assert.deepEqual(lensTimelineBars([], null, null), {});
  assert.deepEqual(lensTimelineBars(undefined, null, null), {});
});
