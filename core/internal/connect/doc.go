// Package connect is shared by the services in the folders below it: how something is sent over HTTP to an address that
// is a secret, and how text from an application is made harmless for a chat.
//
// A new service is a folder here with a function Kind, and a line in lensd's main.go. Kind says which settings a person
// fills in and which of these are secrets, checks them, and makes an alert.Channel of them. The command, and later the
// screens, show what Kind says; encrypting, waiting and trying again are alert's.
//
// The folder webhook is the shortest example. Mail is one that uses nothing from here but Title: it has several fields,
// of which one is a secret, and speaks SMTP. Its answers of 5xx wrap alert.ErrRefused, those of 4xx do not.
//
// It must not know one service, or decide when something is sent again.
package connect
