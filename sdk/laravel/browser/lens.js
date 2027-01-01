// Sends the errors of this page to Lens, with Sentry's open-source SDK. It reads what @lensBrowser wrote into the page,
// and does nothing on a page without it. Import it first in the JavaScript of your pages; build.sh makes page.js of it,
// for pages without a build.
import { fetchTracingIntegration, getCurrentScope, init, makeFetchTransport, xhrTracingIntegration } from '@sentry/browser';

// With HTTP/1.1 a browser opens six connections to one domain, and the page needs them too. So a Lens that is slow gets
// two of them, and not for long. What waits here is the SDK's own queue, which has a limit.
const AT_ONCE = 2;
const PATIENCE = 10_000;

// A page that is older than this when it arrives came from a cache, or the clock here is wrong. Its trace can be somebody
// else's, and no link is better than a wrong one.
const FRESH = 10_000;

const send = window.fetch.bind(window);
const waiting = [];
let open = 0;

async function sendInTurn(url, options) {
    if (open >= AT_ONCE) {
        await new Promise((next) => waiting.push(next));
    }
    open++;
    try {
        return await send(url, { ...options, signal: AbortSignal.timeout(PATIENCE) });
    } finally {
        open--;
        waiting.shift()?.();
    }
}

/** Without a list only requests to the page's own domain get a trace: another one may refuse headers it does not know. */
function traceTargets(apis) {
    return apis && [location.origin, ...apis].map((origin) => new RegExp(`^${origin.replace(/[.\\[\]]/g, '\\$&')}(?:[/?#]|$)`));
}

function isFresh(time) {
    const arrived = performance.timeOrigin + (performance.getEntriesByType('navigation')[0]?.responseStart ?? 0);

    return Math.abs(arrived - time) < FRESH;
}

function start(element) {
    element.remove(); // started once, also when two scripts do this
    const { apis, time, ...options } = JSON.parse(element.textContent);
    init({
        ...options,
        tracePropagationTargets: traceTargets(apis),
        transport: (settings) => makeFetchTransport(settings, sendInTurn),
        // Lens keeps no sessions: each page would send one for nothing.
        integrations: (usual) => [...usual.filter(({ name }) => name !== 'BrowserSession'), fetchTracingIntegration(), xhrTracingIntegration()],
        sendClientReports: false,
    });
    if (!isFresh(time)) {
        return;
    }
    const trace = document.querySelector('meta[name=sentry-trace]')?.content.match(/^([0-9a-f]{32})-([0-9a-f]{16})/);
    if (trace) {
        getCurrentScope().setPropagationContext({ traceId: trace[1], parentSpanId: trace[2], sampleRand: Math.random() });
    }
}

/** Two of them in one page take errors from each other, and the page's own one was there first. Each version has its part. */
function hasOwnSentry() {
    return Object.values(window.__SENTRY__ ?? {}).some((part) => (part?.defaultCurrentScope ?? part)?.getClient?.());
}

const element = document.getElementById('lens-browser');
if (element && !hasOwnSentry()) {
    start(element);
}
