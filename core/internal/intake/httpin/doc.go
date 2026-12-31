// Package httpin takes messages over HTTP from programs the core shares no disk with, such as a page in a
// browser. It is off until it has an address. It can be reached from the internet, so it is apart from the
// status page and trusts nothing.
//
// It speaks plain HTTP: a proxy in front of it adds HTTPS. The proxy must
//   - pass the path on unchanged, or without a folder of its own in front
//   - read the whole request before it passes it on. nginx does so by itself; Caddy needs request_buffers with a
//     size, such as 2MB, and Traefik its buffering middleware. Without it slow clients hold places here: 8 for
//     each address, 32 in all.
//   - add the client's address to X-Forwarded-For. nginx needs a line for that:
//     proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
//
// A request is answered in this order:
//  1. its origin must be on the list, or 403. The answers after this one can be read by the page.
//  2. its key must be on the list, or 403. A key is not a secret: every visitor can read it in the page. It
//     says who sends, and the limits are what protects.
//  3. its address may not have sent too many requests in this minute, nor its address or key too many
//     errors, or 429. One address gets a tenth of a key's errors, so that a few cannot use up all.
//     People in one office can have the same address, and then share that.
//  4. there must be room among the requests that are being read, or 503 after a short wait
//  5. it is read, up to the limits: 413 or 400 when that fails
//  6. an error is counted for its address and its key. Requests without one do not count, so that they
//     cannot push errors out.
//  7. it is stored. That is tried again for a few seconds, and then the answer is 503. Only when it is
//     stored the answer is 200: an error that was answered so is not lost. One that could not be stored for
//     longer is lost, because no SDK sends it again; http_busy counts it.
//
// A 429 has Retry-After, in seconds: the SDK sends nothing until then. A 503 has not, because then only the
// one message is lost.
//
// The client's address is only used for the limits, and is never stored. It is the address the connection
// comes from. When that is on this server or a private network it is the user's own proxy, and then the last
// address in X-Forwarded-For counts: the proxy wrote that one, and only what stands before it can be made
// up by the client. With a proxy that does not add to X-Forwarded-For, or a second one in front of it, all
// clients can count as one address or a client can make one up; the limit for a key always works.
//
// A message that comes again is not stored again: its id is remembered for a day, saved in the same
// transaction as the message. An SDK sends again when the answer got lost.
//
// When the port is taken it tries again every few seconds, and /status shows http_listening as 0.
//
// It must not know a format: main gives it one. It must not know what is done with a message either.
package httpin
