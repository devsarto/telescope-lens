// Package pipeline puts each batch of messages through every processor in one transaction, together with
// whatever the source wants saved with it.
//
// When a batch fails, each message is tried on its own inside one new transaction. A message that
// fails then is left out of every processor, counted as failed and logged; the others are stored. When
// the database itself is the problem, such as a full disk, nothing is saved or left out: the source
// keeps the batch and gives it again. The same goes for a disk that is almost full: storing stops before
// there is no room left to delete old data, and for a database that is at its size limit. The pipeline remembers
// why storing waits, for the status page.
//
// It must not know what a processor does or where messages come from.
package pipeline
