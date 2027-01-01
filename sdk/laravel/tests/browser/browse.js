// Opens the pages of routes.php in real browsers, and looks at what lensd stored of them. See run.sh.
//
// A wait here ends when something happened, and its limit is only for when it never does: nothing depends on how fast this
// computer is.
import { execFileSync } from 'node:child_process';
import { setTimeout as pause } from 'node:timers/promises';
import playwright from 'playwright-core';

const [part, home, api, database, , link] = process.argv.slice(2);
const browsers = (process.env.LENS_TEST_BROWSERS ?? 'chrome firefox').split(' ');

function stored() {
    return execFileSync('php', ['stored.php', database], { cwd: import.meta.dirname, encoding: 'utf8' }).split('\n').filter(Boolean).map((line) => JSON.parse(line));
}

function ok(condition, what, details) {
    if (!condition) {
        console.log(`WRONG ${what}`, details === undefined ? '' : JSON.stringify(details, null, 1));
        process.exit(1);
    }
}

async function until(what, find) {
    let found;
    for (const end = Date.now() + 60_000; Date.now() < end; await pause(200)) {
        found = await find();
        if (found) {
            return found;
        }
    }
    ok(false, `never came: ${what}`);
}

const isError = (message) => (event) => event.kind === 'occurrence' && event.errors[0].message.includes(message);
const error = (message) => until(message, () => stored().find(isError(message)));
const request = (path, trace) => until(`${path} ${trace ?? ''}`, () => stored().find((event) => event.kind === 'request' && event.path === path && (trace ?? event.trace) === event.trace));

/** An error that no other page has made, thrown where nobody catches it. */
const throwsIn = (page, text) => page.evaluate((text) => { setTimeout(() => { throw new RangeError(text); }); }, text);
const calls = (page, url) => page.evaluate(async (url) => (await (await fetch(url)).json()).name, url);

async function open(browser, path) {
    const page = await browser.newPage();
    const answer = await page.goto(path.startsWith('http') ? path : home + path, { waitUntil: 'load' });
    ok(answer.ok(), `${path} answered ${answer.status()}`);

    return page;
}

async function sendsTestError(browser, address, key) {
    const page = await open(browser, address);
    if (key) {
        await page.route('**/envelope/**', (route) => route.continue({ url: route.request().url().replace(/sentry_key=\w+/, `sentry_key=${key}`) }));
    }
    await page.click('#send');

    return until('a result on the test page', () => page.evaluate(() => {
        const text = document.getElementById('result').textContent;

        return text.startsWith('Sending') || text.startsWith('This page') ? '' : text;
    }));
}

const parts = {
    async laptop(browser, name) {
        const said = await sendsTestError(browser, link);
        ok(said.startsWith('It arrived.'), 'the test page on a laptop', said);
        await error('A test error from a browser');

        const wrong = await sendsTestError(browser, link && home.replace('127.0.0.1', 'localhost') + link);
        ok(wrong.includes(`does not take errors from ${home.replace('127.0.0.1', 'localhost')}`), 'the test page on another origin', wrong);

        await throwsIn(await open(browser, '/b/blade'), `laptop ${name}`);
        const event = await error(`laptop ${name}`);
        await request('/b/blade', event.trace);
    },

    async 'without the lines'(browser) {
        const said = await sendsTestError(browser, link);
        ok(said.includes('the lines for nginx are missing'), 'the test page without nginx passing on', said);
    },

    async server(browser, name) {
        const said = await sendsTestError(browser, link);
        ok(said.startsWith('It arrived.'), 'the test page behind nginx', said);

        const refused = await sendsTestError(browser, link, 'another');
        ok(refused.startsWith('lensd has another key'), 'the test page with another key', refused);

        // Without a build: the page, a call to the same domain and one to another, each with the same trace.
        const page = await open(browser, '/b/blade');
        ok(await calls(page, `/b/call/blade-${name}`) === `blade-${name}`, 'a call');
        ok(await calls(page, `${api}/api/b/blade-${name}`) === `blade-${name}`, 'a call to another domain');
        await throwsIn(page, `blade ${name}`);
        const event = await error(`blade ${name}`);
        await Promise.all([`/b/call/blade-${name}`, `/api/b/blade-${name}`].map((path) => request(path, event.trace)));
        await request('/b/blade', event.trace);
        ok(event.user === undefined && event.app.environment === 'production', 'environment, and no user', event);
        ok((await request('/b/blade', event.trace)).user === '42', 'the linked request has the user');
        ok(!JSON.stringify(event).includes('jane@'), 'no e-mail', event);

        // With Vite and Vue, and with axios, which uses XMLHttpRequest.
        const vite = await open(browser, `/b/vite?${name}`);
        await vite.evaluate((url) => window.axios.get(url), `/b/call/axios-${name}`);
        await vite.evaluate((url) => window.axios.get(url), `${api}/api/b/axios-${name}`);
        await vite.click('#pay');
        const thrown = await error(`paying failed ?${name}`);
        ok(thrown.errors[0].class === 'TypeError' && thrown.errors[0].frames.length > 0, 'an error in Vue', thrown);
        await Promise.all([`/b/call/axios-${name}`, `/api/b/axios-${name}`].map((path) => request(path, thrown.trace)));

        // A strict policy stops nothing.
        const strict = await open(browser, '/b/csp');
        ok(await strict.evaluate(() => document.getElementById('lens-browser') === null), 'the script runs with a strict policy');

        // A Sentry that was there before Lens gets all that it got before.
        for (const version of ['9', '11']) {
            const own = await browser.newPage();
            const sent = { own: '', lens: '' };
            own.on('request', (request) => request.url().includes('/envelope/') && (sent[request.url().includes('/own/') ? 'own' : 'lens'] += request.postData()));
            await own.goto(`${home}/b/own/${version}`, { waitUntil: 'load' });
            await throwsIn(own, 'nobody caught this');
            await own.evaluate(() => window.ownSentry.captureException(new Error('somebody caught this')));
            await until(`both errors at Sentry ${version}`, () => sent.own.includes('nobody caught this') && sent.own.includes('somebody caught this'));
            ok(sent.lens === '', `Lens does nothing beside Sentry ${version}`, sent.lens);
        }

        // Two visitors of a page that PHP has in a cache, and of one that nginx has.
        for (const path of ['/b/cached', '/b/public', '/b/old']) {
            const traces = [];
            for (const visitor of ['one', 'two']) {
                const text = `${path} ${name} ${visitor}`;
                await throwsIn(await open(browser, path), text);
                traces.push((await error(text)).trace);
            }
            ok(traces[0] !== traces[1], `${path}: two visitors have two traces`, traces);
            if (path === '/b/cached') {
                await Promise.all(traces.map((trace) => request(path, trace)));
            } else {
                await request(path);
                ok(!stored().some((event) => event.kind === 'request' && traces.includes(event.trace)), `${path}: no trace is better than one of somebody else`, traces);
            }
        }
    },

    /** lensd takes connections and answers nothing. */
    async hanging(browser, name) {
        const page = await open(browser, '/b/blade');
        const order = [];
        page.on('requestfailed', (request) => request.url().includes('/envelope/') && order.push('Lens'));
        page.on('requestfinished', (request) => request.url().includes('/envelope/') && order.push('Lens'));
        const began = new Set();
        page.on('request', (request) => request.url().includes('/envelope/') && began.add(request));
        for (let i = 0; i < 12; i++) {
            await throwsIn(page, `hanging ${name} ${i}`);
        }
        await until('the first error on its way', () => began.size >= 2);
        for (let i = 0; i < 8; i++) {
            await calls(page, `/b/call/hanging-${i}`);
        }
        order.push('page');
        ok(order[0] === 'page', 'the calls of the page do not wait for Lens', order);
        ok(began.size === 2, 'Lens has two connections', began.size);
        await open(browser, '/b/vite');
    },

    async stopped(browser, name) {
        const said = await sendsTestError(browser, link);
        ok(said.includes('lensd does not answer'), 'the test page with lensd stopped', said);
        const page = await open(browser, '/b/vite');
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));
        for (let i = 0; i < 12; i++) {
            await throwsIn(page, `stopped ${i}`);
        }
        ok(await calls(page, `/b/call/stopped-${name}`) === `stopped-${name}`, 'the page goes on');
        await until('12 errors', () => errors.length >= 12);
        ok(errors.every((message) => message.includes('stopped ')), 'Lens adds no errors of its own', errors);
    },
};

for (const name of browsers) {
    const browser = name === 'firefox' ? await playwright.firefox.launch() : await playwright.chromium.launch({ channel: name });
    try {
        await parts[part](browser, name);
    } finally {
        await browser.close();
    }
    console.log(`ok    ${part}, ${name}`);
}
