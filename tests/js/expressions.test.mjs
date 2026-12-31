// Run: node --test tests/js
import test from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

// Every Alpine expression in the page's markup has to parse: one that does not is a button
// that does nothing, and only the browser's console says so.
const views = fileURLToPath(new URL('../../resources/views', import.meta.url));

const files = (dir) => readdirSync(dir).flatMap((name) => {
  const path = join(dir, name);
  return statSync(path).isDirectory() ? files(path) : path.endsWith('.blade.php') ? [path] : [];
});

// @click="…", :class="…", x-text="…": the attribute and its value, which may span lines.
const ATTRIBUTE = /(?:^|\s)((?:@|:|x-)[\w.:-]+)="([^"]*)"/g;
// Not JavaScript expressions: a loop's "item in items", names, and a transition's classes.
const NOT_AN_EXPRESSION = /^x-(?:for|ref|cloak|transition|teleport|id|ignore)\b/;

const parses = (code) => {
  for (const body of [`return (\n${code}\n)`, code]) {
    try {
      new Function(`return async function () { ${body}\n }`);
      return true;
    } catch (e) {
      // try it as statements (an event handler may hold several)
    }
  }
  return false;
};

test('every Alpine expression in the views parses', () => {
  const broken = [];
  let checked = 0;

  for (const file of files(views)) {
    const source = readFileSync(file, 'utf8');
    for (const [, attribute, value] of source.matchAll(ATTRIBUTE)) {
      // A value Blade fills in is not what the browser sees.
      if (NOT_AN_EXPRESSION.test(attribute) || value.trim() === '' || /\{\{|\{!!|@(?:json|js)\(/.test(value)) continue;
      checked++;
      if (!parses(value)) broken.push(`${relative(views, file)}: ${attribute}="${value.replace(/\s+/g, ' ').slice(0, 120)}"`);
    }
  }

  assert.ok(checked > 500, `expected to find the page's expressions, found ${checked}`);
  assert.deepEqual(broken, []);
});

test('a stray backslash before the closing quote is caught', () => {
  assert.equal(parses("setSort('queries', 'n_plus_one')\\"), false);
  assert.equal(parses("setSort('queries', 'n_plus_one')"), true);
  assert.equal(parses('open = !open; load()'), true);
});
