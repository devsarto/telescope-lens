// Run: node --test tests/js
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

// The page's own component, built as the page builds it (lens-page.blade.php), in a browser
// that is only a history and a location. Nothing is loaded: every request stays pending.
const PARTIALS = ['core', 'search', 'issues', 'performance', 'pages', 'jobs', 'overview', 'detail', 'helpers', 'entry-view'];
const source = PARTIALS
  .map((name) => readFileSync(new URL(`../../resources/views/js/methods/${name}.blade.php`, import.meta.url), 'utf8'))
  .join('\n')
  .replace(/\{\{.*?\}\}/g, '3000');   // the one value Blade writes into these files

const GLOBALS = ['window', 'document', 'localStorage', 'fetch', 'setInterval', 'setTimeout', 'LENS_PREFIX', 'TELESCOPE_PATH', 'AI_AVAILABLE', 'ISSUES_ENABLED', 'LENS_USER'];
const build = new Function(...GLOBALS, `return ({\n${source}\n});`);

/** A browser's history: steps of { state, url }, Back and Forward firing popstate, and a reload. */
function browser(url = '') {
  const steps = [{ state: null, url }];
  let at = 0;
  let onPop = () => {};

  const window = {
    location: {
      pathname: '/telescope-lens',
      get search() { return steps[at].url.startsWith('?') ? steps[at].url : ''; },
    },
    history: {
      get state() { return steps[at].state; },
      pushState(state, _title, to) { steps.splice(at + 1, steps.length, { state: structuredClone(state), url: to }); at++; },
      replaceState(state, _title, to) { steps[at] = { state: structuredClone(state), url: to ?? steps[at].url }; },
    },
    addEventListener: (name, handler) => { if (name === 'popstate') onPop = handler; },
  };

  const open = () => {
    const page = build(
      window, { addEventListener() {}, querySelectorAll: () => [] }, { getItem: () => null, setItem() {} },
      () => new Promise(() => {}), () => 0, () => 0, '/telescope-lens', '/telescope', false, true, '',
    );
    page.$nextTick = () => {};
    page.$refs = {};
    page.init();
    return page;
  };

  return {
    open,
    reload: open,
    go(step) { at += step; onPop({ state: steps[at].state }); },
    get url() { return steps[at].url; },
    get length() { return steps.length; },
  };
}

const fromJobs = { label: 'Attempt 2 of SendInvoice', detail: 'Failed', back: 'jobs', filters: { batch_id: '9c1e2f6e-1111-4222-8333-444455556666' } };

test('the bar that says where Explore was opened from comes back with its step: Back, then Forward', () => {
  const tab  = browser('?view=jobs');
  const page = tab.open();
  assert.equal(page.view, 'jobs');

  page.openInExplore(fromJobs);
  assert.equal(page.view, 'explore');
  assert.equal(page.exploreContext.label, 'Attempt 2 of SendInvoice');
  assert.equal(tab.length, 2, 'opening Explore is a step of its own');

  tab.go(-1);
  assert.equal(page.view, 'jobs');
  assert.equal(page.exploreContext, null, 'the Jobs page has no bar');

  tab.go(+1);
  assert.equal(page.view, 'explore');
  assert.equal(page.filters.batch_id, fromJobs.filters.batch_id);
  assert.deepEqual(
    [page.exploreContext?.label, page.exploreContext?.detail, page.exploreContext?.back],
    ['Attempt 2 of SendInvoice', 'Failed', 'jobs'],
  );

  // And its way back still works: the Jobs page, with Explore's own search as it was before.
  page.leaveExploreContext();
  assert.equal(page.view, 'jobs');
  assert.equal(page.filters.batch_id, '');
});

test('the bar survives a reload of its step, and a link to the same search opens without one', () => {
  const tab = browser('?view=jobs');
  tab.open().openInExplore(fromJobs);

  const reloaded = tab.reload();
  assert.equal(reloaded.exploreContext?.label, 'Attempt 2 of SendInvoice');
  assert.equal(reloaded.exploreContext?.back, 'jobs');

  const shared = browser(tab.url).open();
  assert.equal(shared.view, 'explore');
  assert.equal(shared.filters.batch_id, fromJobs.filters.batch_id);
  assert.equal(shared.exploreContext, null);
});

test('a search changed by hand ends the bar for that step too', () => {
  const tab  = browser('?view=jobs');
  const page = tab.open();
  page.openInExplore(fromJobs);

  page.filters.batch_id = '';
  page.query = 'timeout';
  page.search();
  assert.equal(page.exploreContext, null);

  assert.equal(tab.reload().exploreContext, null, 'the step no longer carries it');
});

test('"Show all entries" leaves a step without the bar, and Back returns to the one with it', () => {
  const tab  = browser('?view=jobs');
  const page = tab.open();
  page.openInExplore(fromJobs);

  page.leaveExploreContext(true);
  assert.equal(page.view, 'explore');
  assert.equal(page.exploreContext, null);

  tab.go(-1);
  assert.equal(page.exploreContext?.label, 'Attempt 2 of SendInvoice');
});
