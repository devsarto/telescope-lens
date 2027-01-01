// Package sentry translates what Sentry's open-source SDKs send into our own event. It was written from
// Sentry's public developer documentation, https://develop.sentry.dev/sdk/, and holds everything that
// is particular to that format: its address, its key, its envelope, and its odd values.
//
// An envelope is a line with a header, then items. Each item is a line with its type and length, and
// then its content. Only an item of the type event is used, and an envelope has at most one. All others
// (transactions, sessions, replays, attachments, reports) are passed over and counted.
// What comes after the 20th item is not read, not even an event: it is lost, the answer is 200 all the same, and
// all of it counts as one more item passed over. The browser SDK sends an event as the first item.
// Before SDKs for mobile apps are supported, check what they send against the 20 items and against the 16 KB a header
// can have.
//
// What is kept of an error:
//   - the exceptions, the one that was thrown first and then its causes, with their frames, the
//     deepest first. Sentry sends both the other way round.
//   - all errors of an event are one problem, so each after the first is marked as a cause. For the errors in an
//     AggregateError that is not exact: each led to the first one, and not to the one before it. But as issues
//     of their own they would count one failure several times.
//   - when the first error has no frames, as that of Promise.any in Chromium, it gets those of the next one
//   - a frame without in_app counts as the application's own: Sentry's browser SDK marks all of them so,
//     because in a browser nothing tells a library from the rest before source maps are used.
//   - the debug id of a script, which finds its source map. It is not stored.
//   - a message an application sends by itself, as an error of the class Message
//   - release, environment, the trace id, and the id of the user, never the user's e-mail, name or IP address
//   - the page, without its query string, and its route when the SDK knows it
//   - when it happened, corrected when the browser's clock is wrong. It is never in the future or more than a
//     week old: then the time it arrived is used.
//   - the breadcrumbs, as the timeline
//
// Everything else is left out: headers, cookies, the browser, tags, extra data, contexts.
//
// All text that is kept goes through the package mask first. A value of the wrong type is left out, and one that is
// too long is cut: only broken JSON costs the error.
//
// The Laravel package sets all of this up: see docs/browser.md and sdk/laravel/browser/lens.js. That one keeps the trace of
// the page until it is loaded again, also when its address changes. It sends no user: a page can come from a cache, and
// the linked request has the user.
//
// What any other page needs. The address of Lens goes in the DSN, with one of the keys of -http-keys and any number:
//
//	Sentry.init({
//		dsn: 'https://<key>@lens.example.com/1',
//		integrations: [Sentry.browserTracingIntegration()],
//		tracePropagationTargets: ['https://api.example.com'], // gets sentry-trace and baggage, which its CORS must allow
//	});
//
// An error has the same trace as the requests to those targets that were made on the same page. Loading a page begins a
// trace, and so does each later change of its address (pushState): errors after it do not share the trace of a
// request before it. Only a change within 1.5 seconds of loading, before any click or key, still belongs to the
// page that was loaded.
//
// It must not answer requests, or decide who may send: the package httpin does.
package sentry
