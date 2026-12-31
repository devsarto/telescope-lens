package db

import (
	"errors"

	"modernc.org/sqlite"
	sqlite3 "modernc.org/sqlite/lib"
)

// IsUnusable says that an error is about the database, such as a full disk, and not about the
// statement or its values. Trying the same thing again later can work.
func IsUnusable(err error) bool {
	var failure *sqlite.Error
	if !errors.As(err, &failure) {
		return false
	}
	return isUnusable(failure.Code())
}

func isUnusable(code int) bool {
	switch code & 0xff { // the rest is detail
	case sqlite3.SQLITE_ERROR, sqlite3.SQLITE_CONSTRAINT, sqlite3.SQLITE_MISMATCH, sqlite3.SQLITE_TOOBIG, sqlite3.SQLITE_RANGE:
		return false
	}
	return true
}
