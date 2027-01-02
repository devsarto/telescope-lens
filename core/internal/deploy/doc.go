// Package deploy notes which version of the application ran when, in each environment, and with which one an issue began or
// came back. An assistant gets from there to the commits between the last version without an error and the first with it.
//
// A version is a Git commit, or a release when nobody knows the commit. A stretch is a time in which one version sent
// messages. Nobody tells Lens of a deploy, so a stretch begins with the first message that names the version, and lasts at
// least to the last one. Several versions can run at once: servers that are deployed one after the other, or a queue
// worker that still has the old code. So a message of an older version only begins a new stretch of it, as after a
// rollback, when another version began and it was not heard of for an hour.
//
// Only requests, jobs, commands and cron runs count. An error that came on its own can be from a browser, where a stranger
// writes what version and environment it is from.
//
// What ran before a version is the one that was heard of last, and not the one that began last: after a rollback these
// differ. Where two of them are less than 15 minutes apart, or still ran after that, both are named.
//
// It is kept in the table state: one row for each environment, with the newest 50 stretches of 20 environments, and one
// for each of the newest 10,000 issues. A row is written when a version is new, or is heard of again after another one
// began, and otherwise at most once in 15 minutes, for how long it has run. A batch with nothing new needs no query.
//
// It must not run Git, say which commit is to blame, or know where a repository is.
package deploy
