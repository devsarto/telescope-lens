package db

import (
	"errors"
	"os"
	"path/filepath"
	"testing"

	sqlite3 "modernc.org/sqlite/lib"
)

func TestCheckSame(t *testing.T) {
	for name, change := range map[string]func(path string) error{
		"deleted":  os.Remove,
		"replaced": func(path string) error { return errors.Join(os.Remove(path), os.WriteFile(path, nil, 0o600)) },
	} {
		for _, end := range []string{"", "-wal"} {
			t.Run(name+end, func(t *testing.T) { checkSame(t, end, change) })
		}
	}
}

func checkSame(t *testing.T, end string, change func(path string) error) {
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	mustOpen(t, path, steps)
	file, err := Watch(path, 0, 0)
	if err != nil {
		t.Fatal(err)
	}
	if err := file.CheckSame(); err != nil {
		t.Error(err)
	}
	// Keeps the number of the old file in use, so that the new one cannot get the same.
	if err := os.Link(path+end, path+".old"); err != nil {
		t.Fatal(err)
	}
	if err := change(path + end); err != nil {
		t.Fatal(err)
	}
	if err := file.CheckSame(); !errors.Is(err, ErrReplaced) {
		t.Errorf("got %v", err)
	}
}

func TestCheckRoom(t *testing.T) {
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	mustOpen(t, path, steps)
	for reserve, want := range map[int64]error{0: nil, 1: nil, 1 << 60: ErrNoRoom} {
		file, err := Watch(path, reserve, 0)
		if err != nil {
			t.Fatal(err)
		}
		if err := file.CheckRoom(); !errors.Is(err, want) {
			t.Errorf("%d bytes to stay free: got %v, want %v", reserve, err, want)
		}
	}
}

// A code that is wrongly on the false side makes the pipeline throw away good messages.
func TestIsUnusable(t *testing.T) {
	for code, want := range map[int]bool{
		sqlite3.SQLITE_BUSY: true, sqlite3.SQLITE_LOCKED: true, sqlite3.SQLITE_IOERR: true, sqlite3.SQLITE_IOERR_WRITE: true,
		sqlite3.SQLITE_FULL: true, sqlite3.SQLITE_NOMEM: true, sqlite3.SQLITE_READONLY: true, sqlite3.SQLITE_CORRUPT: true,
		sqlite3.SQLITE_CANTOPEN: true, sqlite3.SQLITE_INTERRUPT: true,
		sqlite3.SQLITE_ERROR: false, sqlite3.SQLITE_CONSTRAINT: false, sqlite3.SQLITE_CONSTRAINT_UNIQUE: false,
		sqlite3.SQLITE_MISMATCH: false, sqlite3.SQLITE_TOOBIG: false,
	} {
		if got := isUnusable(code); got != want {
			t.Errorf("code %d: got %v", code, got)
		}
	}
}

func TestLockedDatabaseIsUnusable(t *testing.T) {
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	first, second := mustOpen(t, path, steps), mustOpen(t, path, steps)
	if _, err := second.Exec("PRAGMA busy_timeout = 0"); err != nil {
		t.Fatal(err)
	}
	tx, err := first.Begin()
	if err != nil {
		t.Fatal(err)
	}
	defer tx.Rollback()
	if _, err := second.Exec("DELETE FROM events"); !IsUnusable(err) {
		t.Errorf("got %v", err)
	}
	if IsUnusable(errors.New("another error")) || IsUnusable(nil) {
		t.Error("only SQLite's own errors count")
	}
}

// Killed when the files were read-only: the two helper files have the same mode and are still there.
func TestReadOnlyFilesAreMadeWritable(t *testing.T) {
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	// Stays open and has written something, so that the helper files are there.
	if _, err := mustOpen(t, path, steps).Exec("INSERT INTO state VALUES ('a', 1)"); err != nil {
		t.Fatal(err)
	}
	copied := filepath.Join(t.TempDir(), "lens.sqlite")
	for _, end := range []string{"", "-wal", "-shm"} {
		if err := os.WriteFile(copied+end, contents(t, path+end), 0o400); err != nil {
			t.Fatal(err)
		}
	}
	for range 2 {
		db, err := Open(copied)
		if err != nil {
			t.Fatal(err)
		}
		if _, err := db.Exec("INSERT INTO state VALUES ('a', 1) ON CONFLICT DO UPDATE SET value = value + 1"); err != nil {
			t.Error(err)
		}
		db.Close()
	}
}

func TestCount(t *testing.T) {
	db := mustOpen(t, filepath.Join(t.TempDir(), "lens.sqlite"), steps)
	for _, n := range []int{2, 0, 3} {
		tx, err := db.Begin()
		if err != nil {
			t.Fatal(err)
		}
		if err := errors.Join(Count(tx, "a", n), tx.Commit()); err != nil {
			t.Fatal(err)
		}
	}
	got, err := ReadCounts(t.Context(), db, "a", "never")
	if err != nil || len(got) != 2 || got["a"] != 5 || got["never"] != 0 {
		t.Errorf("got %v %v", got, err)
	}
}
