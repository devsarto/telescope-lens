// Package trace keeps each request, job, command and cron run as a whole, for its own page and for the list of the latest. It
// deletes the oldest ones when the package clean asks for it.
//
// Only the kind and the time have an index that a list can use. A name, a failure, a slow one and a text are looked for in the
// messages themselves, so such a search stops after a number of them or some time, and says how far it came. An index
// for these would cost every message that is stored. Slowest is of these too: of the newest ones, and not of all.
//
// It must not group or count anything, and it does not keep messages of the kind error: those have no
// timeline, and belong to issues.
package trace
