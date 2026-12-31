package db

import (
	"database/sql"
	"errors"
	"fmt"
)

var (
	ErrNewer   = errors.New("the database was made by a newer version of this program")
	ErrNotOurs = errors.New("the file is another program's database")
)

// upgrade runs the steps the database has not had yet.
func upgrade(db *sql.DB, steps []string) error {
	for {
		done, err := nextStep(db, steps)
		if done || err != nil {
			return err
		}
	}
}

// nextStep runs one step and records it, both or neither. The version is read inside the
// transaction, so when two processes start together each step still runs once.
func nextStep(db *sql.DB, steps []string) (done bool, err error) {
	tx, err := db.Begin()
	if err != nil {
		return false, fmt.Errorf("begin upgrade: %w", err)
	}
	defer tx.Rollback()

	var version, tables int
	if err := tx.QueryRow("PRAGMA user_version").Scan(&version); err != nil {
		return false, fmt.Errorf("read version: %w", err)
	}
	if err := tx.QueryRow("SELECT count(*) FROM sqlite_schema").Scan(&tables); err != nil {
		return false, fmt.Errorf("read tables: %w", err)
	}
	switch {
	case version == 0 && tables > 0:
		return false, ErrNotOurs
	case version > len(steps):
		return false, fmt.Errorf("%w (its version is %d, this program knows %d)", ErrNewer, version, len(steps))
	case version == len(steps):
		return true, nil
	}

	if _, err := tx.Exec(steps[version]); err != nil {
		return false, fmt.Errorf("upgrade to version %d: %w", version+1, err)
	}
	// PRAGMA takes no parameters.
	if _, err := tx.Exec(fmt.Sprintf("PRAGMA user_version = %d", version+1)); err != nil {
		return false, fmt.Errorf("record version %d: %w", version+1, err)
	}
	return false, tx.Commit()
}
