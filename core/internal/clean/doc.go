// Package clean has old data deleted and gives its space back to the disk: once a minute, and once a second
// while the disk is almost full, because storing waits for it then.
//
// When the database gets near its size limit, it has the oldest data deleted before it is old, one feature after
// the other, until there is some room again. Storing goes on meanwhile as long as there is room. What a feature does
// not delete stays: when that alone is too large, storing goes on all the same.
//
// While another program reads the database, SQLite cannot make its files smaller. Nothing more is deleted then, and
// at the limit storing waits until that program has finished.
//
// It must not know what is stored: each feature deletes its own rows.
package clean
