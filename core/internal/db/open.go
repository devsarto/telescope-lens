package db

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"io/fs"
	"net/url"
	"os"
	"path/filepath"
	"syscall"
	"time"

	"modernc.org/sqlite"
	sqlite3 "modernc.org/sqlite/lib"
)

// These belong to a connection. Every transaction takes the write lock when it begins: one that
// starts by reading and then writes would fail at once if another process wrote in between, however
// long busy_timeout is.
const settings = "?_txlock=immediate&_busy_timeout=5000&_synchronous=NORMAL&_pragma=cache_size(-8000)"

// Open opens the database, creating it or upgrading its tables when needed. Only the user who runs
// the program can read the file. It has one connection: do not query it inside a transaction or an
// open rows loop, which would wait forever.
func Open(path string) (*sql.DB, error) {
	db, err := open(path, steps)
	if err != nil {
		return nil, fmt.Errorf("open database %s: %w", path, err)
	}
	return db, nil
}

// readers is how many queries OpenReader can run at the same time.
const readers = 2

// readSettings has less cache than settings: a page reads little. SQLite keeps a short wait even with WAL, for the
// moment in which the file is opened or closed.
const readSettings = "?mode=ro&_busy_timeout=2000&_pragma=cache_size(-2000)"

// OpenReader opens a database that Open has made, for reading only. Its queries do not wait for what is being written
// and do not hold it up, but give each a time limit: for as long as one runs, the -wal file can only grow.
func OpenReader(path string) (*sql.DB, error) {
	db, err := sql.Open("sqlite", address(path)+readSettings)
	if err != nil {
		return nil, fmt.Errorf("open database %s for reading: %w", path, err)
	}
	db.SetMaxOpenConns(readers)
	db.SetMaxIdleConns(readers)
	return db, nil
}

// ErrOlder is for a program that only reads, and so cannot upgrade the database.
var ErrOlder = errors.New("the database was made by an older version of this program, or is still empty")

// OpenKnown is OpenReader for a program that did not open the database before, and that can run while the one that writes
// does not, or is another version. It never makes, changes or upgrades a database.
func OpenKnown(ctx context.Context, path string) (*sql.DB, error) {
	// Asked first, for a better reason than SQLite gives. The file must not be opened for that: closing it again would end
	// the locks that SQLite has on it for other queries of this process.
	if _, err := os.Stat(path); err != nil {
		return nil, err
	}
	if err := syscall.Access(path, canRead); err != nil {
		return nil, &fs.PathError{Op: "read", Path: path, Err: err}
	}
	db, err := OpenReader(path)
	if err != nil {
		return nil, err
	}
	h, err := scanHeader(db.QueryRowContext(ctx, readHeader))
	if err == nil {
		err = h.check(len(steps))
	}
	if err == nil && h.version < len(steps) {
		err = ErrOlder
	}
	if err != nil {
		return nil, errors.Join(err, db.Close())
	}
	return db, nil
}

const canRead = 4 // R_OK, which the package syscall does not have

func address(path string) string { return "file:" + (&url.URL{Path: path}).EscapedPath() }

func open(path string, steps []string) (*sql.DB, error) {
	if err := createPrivate(path); err != nil {
		return nil, err
	}
	db, err := sql.Open("sqlite", address(path)+settings)
	if err != nil {
		return nil, err
	}
	// One connection keeps memory low and is simple: nothing else of ours writes at the same time. So a query on the
	// database inside an open transaction or a rows.Next loop waits forever: use the transaction, or read all rows
	// first. Pages read through OpenReader.
	db.SetMaxOpenConns(1)

	if err := prepare(db, path, steps); err != nil {
		return nil, errors.Join(err, db.Close())
	}
	return db, nil
}

// createPrivate makes the file before SQLite does, which would let everybody read it.
func createPrivate(path string) error {
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return err
	}
	file, err := os.OpenFile(path, os.O_CREATE|os.O_EXCL, 0o600)
	if errors.Is(err, fs.ErrExist) {
		return nil
	}
	if err != nil {
		return err
	}
	return file.Close()
}

// prepare changes the file, its mode too, only after it has seen that it is ours.
func prepare(db *sql.DB, path string, steps []string) error {
	h, err := scanHeader(db.QueryRow(readHeader))
	if err != nil {
		return err
	}
	if err := h.check(len(steps)); err != nil {
		return err
	}
	if err := makePrivate(path); err != nil {
		return err
	}
	// SQLite opens a file without write permission for reading only, and stays with that. Closing the
	// connection makes the next statement open the files again.
	db.SetMaxIdleConns(0)
	db.SetMaxIdleConns(1)

	if err := upgrade(db, steps); err != nil {
		return err
	}
	if err := turnOnWAL(db); err != nil {
		return fmt.Errorf("turn on WAL: %w", err)
	}
	return nil
}

// makePrivate includes SQLite's two helper files, which copy the mode of the first when they are made
// and stay behind when the program is killed.
func makePrivate(path string) error {
	for _, file := range []string{path, path + "-wal", path + "-shm"} {
		if err := os.Chmod(file, 0o600); err != nil && !(file != path && errors.Is(err, fs.ErrNotExist)) {
			return err
		}
	}
	return nil
}

// turnOnWAL tries for 5 seconds, because here SQLite does not wait itself: busy_timeout has no effect
// when two processes that start together both change the journal mode. A file that already has WAL
// is left as it is.
func turnOnWAL(db *sql.DB) error {
	var err error
	for range 250 {
		if _, err = db.Exec("PRAGMA journal_mode = WAL"); !isBusy(err) {
			return err
		}
		time.Sleep(20 * time.Millisecond)
	}
	return err
}

func isBusy(err error) bool {
	var failure *sqlite.Error
	return errors.As(err, &failure) && failure.Code()&0xff == sqlite3.SQLITE_BUSY
}
