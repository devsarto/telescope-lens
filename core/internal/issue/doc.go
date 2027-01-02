// Package issue groups errors: one issue for each cause, with how often and when it happened, and its
// newest occurrences. Issues stay. Of the occurrences the newest 50 of each issue are kept, and those only for
// a time, except the newest one.
//
// Two errors belong to one issue when these are the same:
//   - the class of the error
//   - the file and function of the first frame that is the application's own, or else of the first frame.
//     Never the line: it moves when something above it is edited.
//   - the message without its values, such as numbers, ids, dates and text in quotes. A number
//     that says what kind of error it is stays, such as status 404: see message.go
//
// Some values cannot be recognised, such as a name without quotes. So one class in one function has at most
// 20 issues: every new message after that is counted in one more issue, marked as mixed.
// When that one is resolved and something new arrives it opens again, but not as a regression.
//
// An error that led to another one is no issue of its own. It is kept with the error it led to.
//
// A request can also make issues about time, under the rules of slowness: it took 3 seconds or more, a statement took 1
// second or more, or it read 10 times or more with the same statement. They are grouped by the request, by the statement, and by both.
// Nobody is told of them, and their source is Performance.
//
// What a change of this rule costs, once people use it: an error whose fingerprint changes starts as a new
// issue that counts from 1. The old issue stays as it was and is never counted again, and an error that was
// resolved comes back as a new one, not as a regression.
//
// A browser sends minified files, whose names and functions change with each build. So the package sourcemap puts the
// real file and function into the frames before Process gets the message, and decides in_app again from the real file.
// An error without a map that fits is grouped by the minified ones, and is a new issue after each build.
//
// Find looks for a text in the class, the newest message and the place of each issue, and for its environments. These have
// no index.
//
// Each issue has the environments it happened in, 50 at most. One more is never news. They begin again when an issue that
// was resolved comes back: it is news in production then, also when it came back on staging first. An error that began
// before the issue was resolved and arrives late adds none. A mixed issue does the same, and is said to have come back,
// though it has not regressed. When a person opens an issue again, its environments stay, and so
// does whether it came back. The last is not known for a mixed one: in the next environment it is told as a known issue.
//
// Issues from before this was noted, by version 2 of the database, have none until they were resolved and come back.
// Nobody knows where they happened, and a guess would tell of all of them as new in production on the day of the upgrade.
//
// It says when an issue is new, came back or happened in another environment for the first time since then, to a function that New is
// given. It must not send anything to anybody itself (alert), store whole messages (trace), or decide which frames are the application's own: the SDK or a source map says so.
package issue
