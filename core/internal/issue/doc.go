// Package issue groups errors: one issue for each cause, with how often and when it happened, and its
// newest occurrences. Issues stay; of the occurrences the newest 50 of each issue are kept.
//
// What makes two errors the same cause, in fingerprint.go:
//   - the class of the error, and the file and function of the first frame that is the application's own.
//     Never the line: it moves when something above it is edited. Not the message either: it holds names
//     and values. So two errors of one class in one function are one issue.
//   - a function without a name of its own, such as a closure, says too little: a file with routes has
//     many. Then the message counts too, with its numbers, ids and hashes taken out.
//   - without a frame of the application, the first frame and the message, in the same way. Without any
//     frame, the message.
//
// A change to this rule makes every known error a new issue, once. So change it rarely.
//
// A browser sends minified files, whose names and functions change with each build. Source maps must
// therefore be applied before Process gets the message, so that the frames hold the real file and function,
// and in_app has to be decided again from the real file.
//
// It must not send anything to anybody (alert), store whole messages (trace), or decide which frames are
// the application's own: the SDK says so.
package issue
