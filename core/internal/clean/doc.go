// Package clean has old data deleted and gives its space back to the disk: once a minute, and once a second
// while the disk is almost full, because storing waits for it then.
//
// When the database gets near its size limit, it has the oldest data deleted before it is old, one feature after
// the other, until there is some room again. Storing goes on meanwhile, and waits only when new data comes faster
// than old data goes. What a feature does not delete stays, even when that alone is over the limit.
//
// It must not know what is stored: each feature deletes its own rows.
package clean
