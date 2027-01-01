// Package alert tells people when a new issue appears, or a resolved one comes back.
//
// A notice is first written to the outbox, in the same transaction as the error, and sent later. So a slow or dead
// service holds up nothing, and a restart or a crash loses nothing. A crash just after sending can send a notice
// twice: nobody can send and delete in one step, and twice is better than never.
//
// What waits is sent together, as one notice that lists the first 20 issues and says how many more there are, and at
// most one is sent in 10 seconds. When sending fails it is tried again after 10 seconds, then less and less often, down
// to once an hour. An issue is given up when sending fails and it has waited for 24 hours, or after 5 tries when the
// service refuses it. At most 1,000 issues wait; what comes after that is given up at once. While no address is set
// nothing is written at all.
//
// The address and the outbox are rows in the table state. The address is a secret: it is not encrypted, since the key
// would lie beside it, but only the user who runs lensd can read the file. It is never logged or shown.
//
// It must not know a service: connect/* does, and each is a Channel. It must not import issue: main connects the two.
package alert
