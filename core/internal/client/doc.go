// Package client says who an HTTP request comes from, and counts how often. It is shared by what can be reached
// from outside: httpin and web.
//
// The address is the one the connection comes from. When that is on this server or a private network it is the
// user's own proxy, and then the last address in X-Forwarded-For counts: the proxy wrote that one, and only what
// stands before it can be made up by the client. With a proxy that does not add to X-Forwarded-For, or a second
// one in front of it, all clients can count as one address or a client can make one up.
//
// It must not decide what a limit is, or answer a request.
package client
