// Package connect is shared by the services in the folders below it: how something is sent over HTTP to an address that
// is a secret, and how text from an application is made harmless for a chat.
//
// A new service is a folder here with a function Kind, and a line in lensd's main.go. Kind says which settings a person
// fills in and which of these are secrets, checks them, and makes an alert.Channel of them. The command, and later the
// screens, show what Kind says; encrypting, waiting and trying again are alert's.
//
// Mail, for example, needs a folder mail with:
//   - Fields: the server with its port, the user, the password (Secret), who it is from, who it goes to
//   - Check: the addresses are addresses, and a user has a password
//   - Connect: a Channel that writes a subject and a text, and sends them with net/smtp. An answer of 5xx wraps
//     alert.ErrRefused, one of 4xx does not.
//
// It must not know one service, or decide when something is sent again.
package connect
