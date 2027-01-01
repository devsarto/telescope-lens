package db

import (
	"bytes"
	"database/sql"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"testing"
)

func insertEvents(t *testing.T, db *sql.DB, count int) {
	t.Helper()
	_, err := db.Exec(`WITH RECURSIVE n (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM n WHERE n < ?)
		INSERT INTO events (kind, message_id, time, data) SELECT 'request', n, n, hex(randomblob(500)) FROM n`, count)
	if err != nil {
		t.Fatal(err)
	}
}

// What is stored while the pages are read is not in the copy, not even a part of it.
func TestReadWholeIsOneMoment(t *testing.T) {
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	store, err := Open(path)
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	insertEvents(t, store, 2000)

	var whole bytes.Buffer
	var size int64
	err = ReadWhole(t.Context(), path, func(s int64) (io.Writer, error) {
		size = s
		return writerFunc(func(page []byte) (int, error) {
			if whole.Len()%(64<<10) == 0 { // the last pages that are read are changed long before
				if _, err := store.Exec("UPDATE events SET data = 'new', time = 0 WHERE id % 7 = ?", whole.Len()>>16%7); err != nil {
					return 0, err
				}
				if _, err := store.Exec("PRAGMA wal_checkpoint(PASSIVE)"); err != nil {
					return 0, err
				}
			}
			return whole.Write(page)
		}), nil
	})
	if err != nil {
		t.Fatal(err)
	}
	if int64(whole.Len()) != size {
		t.Errorf("%d bytes, and %d were announced", whole.Len(), size)
	}
	copied := filepath.Join(t.TempDir(), "copy.sqlite")
	if err := os.WriteFile(copied, whole.Bytes(), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := CheckWhole(t.Context(), copied); err != nil {
		t.Fatal(err)
	}
	if beside, _ := filepath.Glob(copied + "-*"); len(beside) > 0 {
		t.Errorf("checking has made %v", beside)
	}
	again, err := Open(copied)
	if err != nil {
		t.Fatal(err)
	}
	defer again.Close()
	var all, changed int
	if err := again.QueryRow("SELECT count(*), coalesce(sum(data = 'new'), 0) FROM events").Scan(&all, &changed); err != nil || all != 2000 || changed != 0 {
		t.Errorf("%d rows, %d of them from later: %v", all, changed, err)
	}
}

type writerFunc func([]byte) (int, error)

func (w writerFunc) Write(p []byte) (int, error) { return w(p) }

func TestReadWholeStopsWhenWritingFails(t *testing.T) {
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	store, err := Open(path)
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	full := errors.New("full")
	err = ReadWhole(t.Context(), path, func(int64) (io.Writer, error) {
		return writerFunc(func([]byte) (int, error) { return 0, full }), nil
	})
	if !errors.Is(err, full) {
		t.Errorf("got %v", err)
	}
}

func TestCheckWholeRefuses(t *testing.T) {
	make := func(t *testing.T, change ...string) string {
		path := filepath.Join(t.TempDir(), "lens.sqlite")
		store, err := Open(path)
		if err != nil {
			t.Fatal(err)
		}
		insertEvents(t, store, 500)
		for _, statement := range change {
			if _, err := store.Exec(statement); err != nil {
				t.Fatal(err)
			}
		}
		if err := store.Close(); err != nil {
			t.Fatal(err)
		}
		return path
	}
	if err := CheckWhole(t.Context(), make(t)); err != nil {
		t.Errorf("a good one: %v", err)
	}
	if err := CheckWhole(t.Context(), make(t, fmt.Sprintf("PRAGMA user_version = %d", len(steps)+1))); !errors.Is(err, ErrNewer) {
		t.Errorf("newer: got %v", err)
	}
	if err := CheckWhole(t.Context(), make(t, "PRAGMA application_id = 7")); !errors.Is(err, ErrNotOurs) {
		t.Errorf("another program's: got %v", err)
	}
	empty := filepath.Join(t.TempDir(), "empty")
	if err := os.WriteFile(empty, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := CheckWhole(t.Context(), empty); !errors.Is(err, ErrNotOurs) {
		t.Errorf("empty: got %v", err)
	}

	damaged := make(t)
	file, err := os.OpenFile(damaged, os.O_RDWR, 0)
	if err != nil {
		t.Fatal(err)
	}
	info, _ := file.Stat()
	for at := int64(20 * 4096); at < info.Size(); at += 3 * 4096 {
		if _, err := file.WriteAt(bytes.Repeat([]byte{0xAA}, 200), at); err != nil {
			t.Fatal(err)
		}
	}
	file.Close()
	if err := CheckWhole(t.Context(), damaged); err == nil {
		t.Error("a damaged one was taken")
	}
}
