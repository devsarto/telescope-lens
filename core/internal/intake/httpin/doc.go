// Package httpin takes messages over HTTP from programs the core shares no disk with, such as a browser. It
// is off until it has an address. It can be reached from the internet, so it is apart from the status page
// and trusts nothing.
//
// It speaks plain HTTP: a proxy in front of it adds HTTPS. The proxy passes the path on unchanged, or
// without a folder of its own in front.
//
// A request is answered in this order:
//  1. its origin must be on the list, or 403. The answers after this one can be read by the page.
//  2. its key must be on the list, or 403. A key is not a secret: every visitor can read it in the page. It
//     says who sends, and the limits are what protects.
//  3. its address may not have sent too many requests in this minute, or 429
//  4. there must be room among the requests that are being read, or 503 after a short wait
//  5. it is read, up to the limits: 413 or 400 when that fails
//  6. its key may not have sent too many errors in this minute, or 429. Requests without an error do not
//     count here, so that they cannot push errors out.
//  7. it is stored, or 503. Only then is it answered with 200: an error that was answered is not lost.
//
// 429 and 503 come with Retry-After, in seconds.
//
// The client's address is only used for the limits, and is never stored. It is the address the connection
// comes from. When that is on this server or a private network it is the user's own proxy, and then the last
// address in X-Forwarded-For counts: the proxy wrote that one, and only what stands before it can be made
// up by the client. With a proxy that does not add to X-Forwarded-For, or a second one in front of it, the
// limit for one address does not work as meant; the limit for a key always does.
//
// A message that comes again is not stored again: its id is remembered for a day, saved in the same
// transaction as the message. An SDK sends again when the answer got lost.
//
// It must not know a format: main gives it one. It must not know what is done with a message either.
package httpin
