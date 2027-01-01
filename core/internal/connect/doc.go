// Package connect is shared by the services in the folders below it: how something is sent over HTTP to an address that
// is a secret, and how text from an application is made harmless for a chat.
//
// A new service is a folder here with a function Kind, and a line in lensd's main.go. Kind says which settings a person
// fills in, which of these are secrets and which decide where it is sent, and where to find them. It checks them, and
// makes an alert.Channel of them. The command and the dashboard show what Kind says, so they need no change; encrypting,
// waiting and trying again are alert's.
//
// Everything that connects uses Dialer, with the near that Connect is given. It keeps what somebody enters on the
// dashboard out of this machine and the private networks behind it, and everything out of link-local addresses. It looks
// at the address that is really connected to, so a name cannot hide it. What goes through a proxy of this server, which
// is only so for what the command added, is not checked behind that proxy.
//
// Mail, for example, needs a folder mail with:
//   - Fields: the server with its port, the user, the password (Secret), who it is from, who it goes to. What
//     chooses the server and its encryption is a Target.
//   - Check: the addresses are addresses, and a user has a password
//   - Connect: a Channel that writes a subject and a text, and sends them with net/smtp through Dialer. An answer of 5xx wraps
//     alert.ErrRefused, one of 4xx does not.
//
// It must not know one service, or decide when something is sent again.
package connect
