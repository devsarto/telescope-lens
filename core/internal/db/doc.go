// Package db opens Lens's own SQLite file and creates and upgrades its 4 tables: issues, metrics,
// events and state.
//
// A program that only asks, beside lensd or without it, uses OpenKnown: that never makes or upgrades a database.
//
// It must not hold the SQL that reads or writes those tables: that is in the store.go of the feature
// that uses it. The exceptions are what several features share: the counters in count.go and the
// reading of rows in query.go and look.go. It reads the whole file for a backup, as it is at one moment, and checks one
// that came back, in whole.go. It must never add tables to a database that is not Lens's own.
package db
