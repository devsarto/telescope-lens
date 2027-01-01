// Package metric keeps numbers for each hour: how often each request, job, command, cron run and statement
// ran, how often it failed, and how long it took. The numbers stay when the messages are deleted.
// After 30 days the hours of a day (UTC) are added together, because hours would grow by a gigabyte in a year.
// A range that begins or ends inside such a day has the whole day.
//
//   - A run that was skipped is not counted: it did not run, and its 0 ms would make the others look faster.
//   - An error outside of these has no duration and no name to count by. Its issue counts it.
//   - A statement has no failed runs: the message does not say so.
//   - The hour is the one in which the message's work began.
//
// A client that puts an id in each name would fill the table. So an hour holds a limited number of
// different names for each kind, first come first served, and the rest are counted together as Rest.
//
// A name is found by a part of it in the newest numbers, without an index: see Find.
//
// It must not store messages or look at errors, and it does not group statements that look alike: the SDK
// sends them with placeholders.
package metric
