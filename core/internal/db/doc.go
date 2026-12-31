// Package db opens Lens's own SQLite file and creates and upgrades its 4 tables: issues, metrics,
// events and state.
//
// It must not hold the SQL that reads or writes those tables: that is in the store.go of the feature
// that uses it. The one exception is the counters in count.go, which several features share. It must never add tables to a database that is not Lens's own.
package db
