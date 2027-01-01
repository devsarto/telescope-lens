// Package clock finds the hour of something that comes once a day, by the clock on the wall of a time zone. The time zones
// are in the program (time/tzdata), for a server that has none of its own.
//
// Each day has one such moment. In a night that has the hour twice it is one of the two, and in one that has not that
// hour it is a little off. So nothing comes twice or is left out because of summer time.
//
// It is its own package because summaries and backups both come once a day. It must not know what came already.
package clock
