// Package secret encrypts what nobody may read in a copy of the database, such as the address of a chat or the key of a
// storage, with a key in a file beside the database.
//
// It is its own package because several features have secrets. It must not know what they are, or store them.
package secret
