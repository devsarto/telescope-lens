// Package inbox reads the messages that an SDK on the same server appends to a local file.
//
// The files in the folder:
//   - inbox.ndjson: one message on each line. See protocol/README.md.
//   - dropped: one letter for each message the SDK had to drop, "e" for one with an error in it and
//     "m" for any other.
//   - the same names followed by .taken- and a number: a file this program took away and has not
//     finished. There is at most one of each.
//
// What a writer does, each time:
//  1. open the file for appending, making it when it is not there
//  2. take a shared lock without waiting; when that fails, start again at 1
//  3. when the file has no name any more (its link count is 0), start again at 1
//  4. write everything in one write, and close the file. A message has a newline before it as well, so
//     that a write which was cut short does not damage the next one.
//
// What this package does:
//  1. rename the file, so that writers start a new one
//  2. wait for an exclusive lock: from then on no writer can be in the file, nor get into it
//  3. read to the end; each batch and the position after it are saved in one transaction. A last line
//     without a newline was cut off: it is refused.
//  4. delete the file, and only then let go of the lock
//
// Only ordinary files are read. A link or a pipe with one of the names is removed, and a folder is stepped over.
// A file without permission to read it keeps its name until that is put right.
//
// Killed at any point, it goes on from the saved position. A power cut is different: the last
// seconds can be lost, because neither the writer nor the database waits for the disk on every
// message.
//
// It must not know what is done with a message, or keep one program out of another's folder: main
// does that before it starts.
package inbox
