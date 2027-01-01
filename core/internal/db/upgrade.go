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

// applicationID marks a file as ours: "Lens" in ASCII.
const applicationID = 0x4C656E73

// header is what a file says about itself before we touch it.
type header struct{ application, version, tables int }

const readHeader = `SELECT application_id, user_version, (SELECT count(*) FROM sqlite_schema)
	FROM pragma_application_id, pragma_user_version`

func scanHeader(row *sql.Row) (header, error) {
	var h header
	if err := row.Scan(&h.application, &h.version, &h.tables); err != nil {
		return h, fmt.Errorf("read what the file is: %w", err)
	}
	return h, nil
}

func (h header) isEmpty() bool { return h == header{} }

// check refuses a file that is not ours or that this program is too old for.
func (h header) check(known int) error {
	switch {
	case h.isEmpty():
		return nil
	case h.application != applicationID || h.version < 1:
		return ErrNotOurs
	case h.version > known:
		return fmt.Errorf("%w (its version is %d, this program knows %d): install the newer one again, or restore a copy from before the update", ErrNewer, h.version, known)
	}
	return nil
}

// upgrade runs the steps the database has not had yet. It changes nothing in a file it refuses.
// SQLite itself may: after a crash in WAL mode, the first program to open the file finishes moving the
// saved writes into it. No data is lost.
func upgrade(db *sql.DB, steps []string) error {
	h, err := scanHeader(db.QueryRow(readHeader))
	if err != nil {
		return err
	}
	if err := h.check(len(steps)); err != nil {
		return err
	}
	if h.isEmpty() {
		// Lets the file shrink after old data is deleted. Only possible before the first write.
		if _, err := db.Exec("PRAGMA auto_vacuum = INCREMENTAL"); err != nil {
			return fmt.Errorf("set auto_vacuum: %w", err)
		}
	}
	for {
		done, err := nextStep(db, steps)
		if done || err != nil {
			return err
		}
	}
}

// nextStep runs one step and records it, both or neither. The header is read again inside the
// transaction, so when two processes start together each step still runs once.
func nextStep(db *sql.DB, steps []string) (done bool, err error) {
	tx, err := db.Begin()
	if err != nil {
		return false, fmt.Errorf("begin upgrade: %w", err)
	}
	defer tx.Rollback()

	h, err := scanHeader(tx.QueryRow(readHeader))
	if err != nil {
		return false, err
	}
	if err := h.check(len(steps)); err != nil {
		return false, err
	}
	if h.version == len(steps) {
		return true, nil
	}

	next := h.version + 1
	if _, err := tx.Exec(steps[h.version]); err != nil {
		return false, fmt.Errorf("upgrade to version %d: %w", next, err)
	}
	// PRAGMA takes no parameters.
	mark := fmt.Sprintf("PRAGMA application_id = %d; PRAGMA user_version = %d", applicationID, next)
	if _, err := tx.Exec(mark); err != nil {
		return false, fmt.Errorf("record version %d: %w", next, err)
	}
	return false, tx.Commit()
}
