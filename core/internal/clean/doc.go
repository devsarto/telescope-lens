// Package clean has old data deleted and gives its space back to the disk: once a minute, and once a second
// while the disk is almost full, because storing waits for it then.
//
// It must not know what is stored: each feature deletes its own rows.
package clean
