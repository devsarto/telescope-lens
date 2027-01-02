// Package alert tells people when a new issue appears, a resolved one comes back, or a known one reaches an environment
// that they chose. It keeps the connections that a
// person has set up, such as a channel of Slack, and an outbox for each.
//
// A notice is first written to the outbox, in the same transaction as the error, and sent later. So a slow or dead
// service holds up nothing, and a restart or a crash loses nothing. But a notice can come twice, or more often: lensd
// cannot know that a service took it when the answer does not arrive. That is so when lensd stops or crashes between
// sending and deleting, when the connection breaks, and when the service needs longer than 30 seconds to answer: then
// it comes again with each try. Twice is better than never.
//
// Each connection is served on its own: one that is slow or dead does not hold up the others, and what follows counts
// for each. What waits is sent together, as one notice that lists the first 20 issues and says how many more there are,
// and at most one is sent in 10 seconds. When sending fails it is tried again after 10 seconds, then less and less
// often, down to once an hour, or when the service says so. An issue is given up when sending fails and it has waited
// for 24 hours, or after 5 tries when the service refuses it. At most 1,000 issues wait; what comes after that is given
// up at once. While there is no connection nothing is written at all. Removing a connection removes what waits for it.
//
// Each connection has rules: whether it hears of new issues, of those that came back or of both, from which environments,
// and its quiet hours. One without rules hears of everything at any time, and so does one whose rules cannot be read.
// rules.go has them. They are no language: no conditions, no "or", no priorities.
//   - Which issues it hears of is decided when they are stored. An issue without an environment is told whatever was
//     chosen: nobody would know that it was left out.
//   - One that is known is told as Reached when it happens for the first time in a chosen environment, and never happened
//     in another chosen one or in an unknown one: then it was told as new. So each connection hears of it once. It counts
//     as new for a connection that hears of new issues only. What is chosen later does not bring up issues of before.
//   - When it was resolved and comes back, this begins again: it is told as one that came back, in the first chosen
//     environment it reaches. So a connection that hears of new issues only is not told, also when it never happened there.
//   - An issue from before its environments were noted (see issue) is told as Reached only after it was resolved and came
//     back.
//   - Quiet hours hold back sending only. What waits is in the outbox as always, so a restart changes nothing, and it
//     comes as one notice afterwards. The 24 hours do not run in quiet hours, and begin again when the rules are changed.
//     The limit of 1,000 stays, and what is over it is counted as given up.
//   - Quiet hours go by the clock on the wall of their time zone, minute by minute. So a night in which the clock
//     changes needs no rule: it is an hour longer or shorter. The time zones are in the program (time/tzdata).
//   - A test is sent whatever the rules say.
//
// A connection can get a summary once a day: how many issues are new and came back since the last one, how many are open,
// and which came in most often. summary.go has it. It is about all environments, whatever the other rules say.
//   - It goes by when an error was stored. When it happened can be days before, and then no summary would have it. So how
//     often each issue had happened is kept at each summary ("alert.counts."), and main compares that with today (Numbers).
//     Only what came back is counted in the transaction that stores it. The ids of events would not do: SQLite gives the
//     highest again after it was deleted.
//   - The numbers are read for one connection at a time, so that one of the two connections for reading stays free for pages.
//   - It comes when no alert waits and it is not quiet. One that could not be sent is tried until the next day, and then its
//     numbers are in the next one.
//
// A Message is about Lens itself, such as that no backup was made, or about the scheduled tasks. Whoever has it to tell decides when (Tell), in a
// transaction of its own, and each connection for alerts gets it, whatever it chose about issues. Only quiet hours hold it
// back. It waits in the same outbox, with room even when that is full, and is sent alone and before the issues. One about
// the same replaces it. When it is over before the first one was sent, both go: nobody hears that something works again who
// did not hear that it was broken. A reminder that still waits is replaced. In the seconds in which the first one is being sent, the second one can be missing because of that.
//
// Rules have a row of their own. So a change of them leaves the connection, its secrets, where it may go and how
// sending went as they are. They are read together with the connections, in one query, and only when there is news.
//
// A service can take a notice for some receivers only (PartlyError). Then it counts as sent, because sending it again
// would bring it twice to the others, and who missed it is kept and logged.
//
// How sending went last is kept for each connection, for people: since when it fails and why, or when it worked. The same
// failure again is not written again. How many issues were given up is counted beside it. A change of the connection
// forgets all of this, because it says nothing about the new settings.
//
// Only secrets are encrypted, so a name or another setting with the text of one in it is refused. A field that can have
// the same text, because some mail services use one token as user and password, is stored as a secret then (CanBeSecret).
//
// A connection is near when it may reach this machine and private networks. Only the command on the server makes one
// (Settings.OnServer), because who can log in to the dashboard must not get into the network behind it. Each Kind marks
// with Target the fields that decide where something is sent. When one of these changes, the secrets that are stored are
// not kept, and the connection is not near any more, unless the command made the change.
//
// Connections and outboxes are rows in the table state. The secrets of a connection, such as an address that anybody
// can write to who knows it, are encrypted with a key in a file beside the database: its name with .key at the end. The
// file is made with the first secret, and only the user who runs lensd can read it.
//   - This protects a copy of the database: a backup, or a file sent to somebody, gives no secret away. So never keep
//     the key with such a copy. What lensd backup makes has both, and is encrypted as a whole.
//   - It does not protect from somebody who can read the files of lensd's user: the key is there too. And only secrets
//     are encrypted: names, other settings, and the issues that wait can be read in a copy.
//
// Without the right key a connection stays, with a text that says its secrets have to be entered again, and what is
// sent to it waits as if the service was dead. One that is damaged, or of a kind this lensd does not know, is left out
// and named in the log and the list: it must not stop an error from being stored. The others go on. A secret is never logged, shown, or given back by the
// functions here.
//
// Some services do not hear about issues: in these a person has a task made for one, from its page (tasks.go). There is
// one task for each issue and connection. A row in state is written before the service is asked, so that two people who
// press at once make one. Nothing can make that certain when an answer gets lost, because the services cannot be told
// that two requests are the same. Then the row says that nobody knows, and the next try needs a person who was told so,
// and looks for the first task before it makes another. No transaction is open while a service is asked. Such a
// connection has no rules. When it is removed, the row stays: a task that is there, or can be, is still said.
//
// It must not know a service: connect/* does, and each has a Kind. It must not import issue: main connects the two.
package alert
