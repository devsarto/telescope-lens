// Package lensd is the core of Lens: everything that happens after a message arrives.
// This folder holds no code, only the test that keeps the folders below it apart.
//
// Imports point one way: cmd, then the features, then event and db. A feature must not import
// another feature. The core must not know a language or a framework: what it needs to know is in the
// message.
package lensd
