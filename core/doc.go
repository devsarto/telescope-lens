// Package lensd is the core of Lens: everything that happens after a message arrives.
// This folder holds no code, only tests: that the folders below stay apart, and that they fit together.
//
// Imports point one way: cmd, then the features, then event, db and client. A feature must not import
// another feature. There are three exceptions: intake/* may import intake, and connect/* may import connect and alert,
// for what they share, and web may import the features it shows. mcp shows them too, and gets them from cmd. Only db may
// import a package that is not in the standard library. The core must not know a language or a framework: what it needs
// to know is in the message.
package lensd
