// Package sentry translates what Sentry's open-source SDKs send into our own event. It was written from
// Sentry's public developer documentation, https://develop.sentry.dev/sdk/, and holds everything that
// is particular to that format: its address, its key, its envelope, and its odd values.
//
// An envelope is a line with a header, then items. Each item is a line with its type and length, and
// then its content. Only an item of the type event is used, and an envelope has at most one. All others
// (transactions, sessions, replays, attachments, reports) are passed over and counted.
//
// What is kept of an error:
//   - the exceptions, the one that was thrown first and then its causes, with their frames, the
//     deepest first. Sentry sends both the other way round.
//   - a frame without in_app counts as the application's own: Sentry's browser SDK marks all of them so,
//     because in a browser nothing tells a library from the rest before source maps are used.
//   - a message an application sends by itself, as an error of the class Message
//   - release, environment, the trace id, and the id of the user, never the user's e-mail, name or IP address
//   - the page, without its query string, and its route when the SDK knows it
//   - when it happened, corrected when the browser's clock is wrong. It is never in the future or more than a
//     week old: then the time it arrived is used.
//   - the breadcrumbs, as the timeline
//
// Everything else is left out: headers, cookies, the browser, tags, extra data, contexts.
//
// All text that is kept goes through mask.go first. A value of the wrong type is left out, and one that is
// too long is cut: only broken JSON costs the error.
//
// What a page needs. The address of Lens goes in the DSN, with one of the keys of -browser-keys and any number:
//
//	Sentry.init({
//		dsn: 'https://<key>@lens.example.com/1',
//		integrations: [Sentry.browserTracingIntegration()],
//		tracesSampleRate: 1,          // for the trace id; the traces themselves are not used
//		propagateTraceparent: true,   // the header the application's server reads it from
//		tracePropagationTargets: ['https://api.example.com'], // which must allow that header, with CORS
//	});
//
// It must not answer requests, or decide who may send: the package httpin does.
package sentry
