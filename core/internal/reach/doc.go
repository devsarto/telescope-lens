// Package reach keeps what somebody enters on the dashboard out of this machine and the private networks behind it, and
// everything out of link-local addresses. It looks at the address that is really connected to, so a name cannot hide it.
//
// It is its own package because alerts and backups both go where a person says. It must not know who is connected to, or
// decide who may use near addresses: that is for what is entered with a command, on the server.
package reach
