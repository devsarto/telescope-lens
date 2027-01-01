package db

import (
	"database/sql"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"testing"
)

func mustOpen(t *testing.T, path string, steps []string) *sql.DB {
	t.Helper()
	db, err := open(path, steps)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { db.Close() })
	return db
}

func one[T any](t *testing.T, db *sql.DB, query string) T {
	t.Helper()
	var value T
	if err := db.QueryRow(query).Scan(&value); err != nil {
		t.Fatalf("%s: %v", query, err)
	}
	return value
}

func tables(t *testing.T, db *sql.DB) string {
	return one[string](t, db, "SELECT coalesce(group_concat(name, ' ' ORDER BY name), '') FROM sqlite_schema WHERE type = 'table'")
}

func TestOpenMakesTheTables(t *testing.T) {
	// The folder is new, and its name has characters that mean something in a connection string.
	path := filepath.Join(t.TempDir(), "a folder?x=1#y%20", "lens.sqlite")
	db, err := Open(path)
	if err != nil {
		t.Fatal(err)
	}
	defer db.Close()

	if got := tables(t, db); got != "events issues metrics state" {
		t.Errorf("tables: %s", got)
	}
	if got := one[int](t, db, "PRAGMA user_version"); got != len(steps) {
		t.Errorf("version %d, want %d", got, len(steps))
	}
	for pragma, want := range map[string]string{
		"journal_mode": "wal", "synchronous": "1", "busy_timeout": "5000", "cache_size": "-8000",
		"auto_vacuum": "2", "application_id": strconv.Itoa(applicationID),
	} {
		if got := one[string](t, db, "PRAGMA "+pragma); got != want {
			t.Errorf("%s is %s, want %s", pragma, got, want)
		}
	}

	if _, err := db.Exec("INSERT INTO state VALUES ('a', 1), ('b', '{}')"); err != nil {
		t.Fatal(err)
	}
	// SQLite's two helper files hold the same data as the file itself.
	for _, file := range []string{path, path + "-wal", path + "-shm"} {
		if got := mode(t, file); got != 0o600 {
			t.Errorf("%s: mode %o", filepath.Base(file), got)
		}
	}
	if got := mode(t, filepath.Dir(path)); got != 0o700 {
		t.Errorf("folder: mode %o", got)
	}
}

func mode(t *testing.T, path string) os.FileMode {
	t.Helper()
	info, err := os.Stat(path)
	if err != nil {
		t.Fatal(err)
	}
	return info.Mode().Perm()
}

func TestOpenAnEmptyFileOthersCanRead(t *testing.T) {
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	if err := os.WriteFile(path, nil, 0o644); err != nil {
		t.Fatal(err)
	}
	db := mustOpen(t, path, steps)
	if got := tables(t, db); got != "events issues metrics state" {
		t.Errorf("tables: %s", got)
	}
	if got := mode(t, path); got != 0o600 {
		t.Errorf("mode %o", got)
	}
}

func TestUpgradeKeepsData(t *testing.T) {
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	old := mustOpen(t, path, steps)
	if _, err := old.Exec("INSERT INTO state VALUES ('a', 7)"); err != nil {
		t.Fatal(err)
	}
	old.Close()

	longer := append(slices.Clone(steps), "ALTER TABLE state ADD COLUMN note TEXT", "UPDATE state SET note = 'new'")
	db := mustOpen(t, path, longer)
	if got := one[string](t, db, "SELECT value || note FROM state"); got != "7new" {
		t.Errorf("got %s", got)
	}
	if got := one[int](t, db, "PRAGMA user_version"); got != len(longer) {
		t.Errorf("version %d, want %d", got, len(longer))
	}
}

// Version 1 did not note the environments. Nothing may be made up for its issues.
func TestUpgradeFromVersion1(t *testing.T) {
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	old := mustOpen(t, path, steps[:1])
	insert := "INSERT INTO issues (fingerprint, spot, class, message, place, count, first_seen, last_seen) VALUES ('f', 's', 'c', 'm', 'p', 1, 2, 3)"
	if _, err := old.Exec(insert); err != nil {
		t.Fatal(err)
	}
	old.Close()
	db := mustOpen(t, path, steps)
	if got := one[bool](t, db, "SELECT environments IS NULL AND count = 1 AND last_seen = 3 FROM issues"); !got {
		t.Error("the issue has changed")
	}
	db.Close()
	if _, err := open(path, steps[:1]); !errors.Is(err, ErrNewer) || !strings.Contains(err.Error(), "install the newer one again") {
		t.Errorf("a program that knows version 1 only: %v", err)
	}
}

func TestFailedStepLeavesNothingBehind(t *testing.T) {
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	if _, err := open(path, []string{"CREATE TABLE a (x)", "CREATE TABLE b (x); CREATE TABLE a (x)"}); err == nil {
		t.Fatal("no error")
	}
	db := mustOpen(t, path, []string{"CREATE TABLE a (x)"})
	if got := tables(t, db); got != "a" {
		t.Errorf("tables: %s", got)
	}
}

func TestNewerDatabaseIsRefused(t *testing.T) {
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	mustOpen(t, path, append(slices.Clone(steps), "CREATE TABLE later (x)")).Close()

	if _, err := Open(path); !errors.Is(err, ErrNewer) {
		t.Errorf("got %v", err)
	}
}

// A wrong path in the settings must not change an application's database in any way.
func TestDatabaseOfAnotherProgramIsNotTouched(t *testing.T) {
	for name, setup := range map[string]string{
		"no version":              "CREATE TABLE users (id)",
		"version 1":               "CREATE TABLE users (id); PRAGMA user_version = 1",
		"version below 0":         "CREATE TABLE users (id); PRAGMA user_version = -1",
		"version but no tables":   "PRAGMA user_version = 1",
		"another application_id":  "PRAGMA application_id = 7; PRAGMA user_version = 1; CREATE TABLE users (id)",
		"application_id only":     "PRAGMA application_id = 7",
		"its own vacuum setting":  "PRAGMA auto_vacuum = FULL; CREATE TABLE users (id)",
		"our id, impossible rest": fmt.Sprintf("PRAGMA application_id = %d; PRAGMA user_version = -1", applicationID),
	} {
		t.Run(name, func(t *testing.T) {
			path := filepath.Join(t.TempDir(), "app.sqlite")
			app, err := sql.Open("sqlite", path)
			if err != nil {
				t.Fatal(err)
			}
			if _, err := app.Exec(setup); err != nil {
				t.Fatal(err)
			}
			app.Close()
			if err := os.Chmod(path, 0o640); err != nil {
				t.Fatal(err)
			}
			before := contents(t, path)

			if _, err := Open(path); !errors.Is(err, ErrNotOurs) {
				t.Errorf("got %v", err)
			}
			if !slices.Equal(before, contents(t, path)) {
				t.Error("the file was changed")
			}
			if got := mode(t, path); got != 0o640 {
				t.Errorf("mode changed to %o", got)
			}
		})
	}
}

func contents(t *testing.T, path string) []byte {
	t.Helper()
	data, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	return data
}

// Each process opens the same file, which does not exist yet, and then adds 1 a number of times.
func TestProcessesTogether(t *testing.T) {
	const additions = 100
	if path := os.Getenv("LENS_TEST_DB"); path != "" {
		db := mustOpen(t, path, steps)
		for range additions {
			if err := addOne(db); err != nil {
				t.Fatal(err)
			}
		}
		return
	}

	const processes = 4
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	var running []*exec.Cmd
	var output [processes]strings.Builder
	for i := range processes {
		cmd := exec.Command(os.Args[0], "-test.run=^TestProcessesTogether$")
		cmd.Env = append(os.Environ(), "LENS_TEST_DB="+path)
		cmd.Stdout, cmd.Stderr = &output[i], &output[i]
		if err := cmd.Start(); err != nil {
			t.Fatal(err)
		}
		running = append(running, cmd)
	}
	for i, cmd := range running {
		if err := cmd.Wait(); err != nil {
			t.Errorf("process %d: %v\n%s", i, err, output[i].String())
		}
	}

	db := mustOpen(t, path, steps)
	if got := one[int](t, db, "SELECT value FROM state"); got != processes*additions {
		t.Errorf("counted %d, want %d", got, processes*additions)
	}
	if got := one[string](t, db, "PRAGMA integrity_check"); got != "ok" {
		t.Error(got)
	}
}

// addOne reads and then writes, which is what fails when a transaction does not lock from its start.
func addOne(db *sql.DB) error {
	tx, err := db.Begin()
	if err != nil {
		return err
	}
	defer tx.Rollback()
	var n int
	if err := tx.QueryRow("SELECT coalesce(max(value), 0) FROM state").Scan(&n); err != nil {
		return err
	}
	if _, err := tx.Exec("INSERT INTO state VALUES ('n', ?) ON CONFLICT DO UPDATE SET value = excluded.value", n+1); err != nil {
		return err
	}
	return tx.Commit()
}

// A page that is being read for long must not hold up storing, and storing must not hold up a page.
func TestReaderBesideAWriter(t *testing.T) {
	path := filepath.Join(t.TempDir(), "a folder?x=1#y%20", "lens.sqlite")
	writer, err := Open(path)
	if err != nil {
		t.Fatal(err)
	}
	defer writer.Close()
	if err := addOne(writer); err != nil {
		t.Fatal(err)
	}
	reader, err := OpenReader(path)
	if err != nil {
		t.Fatal(err)
	}
	defer reader.Close()

	reading, err := reader.Begin()
	if err != nil {
		t.Fatal(err)
	}
	defer reading.Rollback()
	count := func(from interface{ QueryRow(string, ...any) *sql.Row }) (n int) {
		t.Helper()
		if err := from.QueryRow("SELECT coalesce(sum(value), 0) FROM state").Scan(&n); err != nil {
			t.Fatal(err)
		}
		return n
	}
	before := count(reading)
	if err := addOne(writer); err != nil {
		t.Fatal(err)
	}
	writing, err := writer.Begin()
	if err != nil {
		t.Fatal(err)
	}
	defer writing.Rollback()
	if got := count(reading); got != before {
		t.Errorf("what is read changed from %d to %d", before, got)
	}
	if got := count(reader); got != before+1 {
		t.Errorf("a new read has %d, want %d", got, before+1)
	}
	if _, err := reader.Exec("DELETE FROM state"); err == nil {
		t.Error("the reader can write")
	}
}

func TestOpenKnown(t *testing.T) {
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	if _, err := OpenKnown(t.Context(), path); !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("none: %v", err)
	}
	if _, err := os.Stat(path); !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("it made a file: %v", err)
	}
	for name, test := range map[string]struct {
		steps []string
		want  error
	}{"an older one": {steps[:1], ErrOlder}, "a newer one": {append(slices.Clone(steps), "CREATE TABLE later (x)"), ErrNewer}} {
		other := filepath.Join(t.TempDir(), "lens.sqlite")
		mustOpen(t, other, test.steps).Close()
		before := contents(t, other)
		if _, err := OpenKnown(t.Context(), other); !errors.Is(err, test.want) {
			t.Errorf("%s: %v", name, err)
		}
		if !slices.Equal(before, contents(t, other)) {
			t.Errorf("%s has changed", name)
		}
	}
	empty := filepath.Join(t.TempDir(), "lens.sqlite")
	if err := os.WriteFile(empty, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := OpenKnown(t.Context(), empty); !errors.Is(err, ErrOlder) {
		t.Errorf("an empty file: %v", err)
	}

	writer := mustOpen(t, path, steps)
	if err := addOne(writer); err != nil {
		t.Fatal(err)
	}
	reader, err := OpenKnown(t.Context(), path)
	if err != nil {
		t.Fatal(err)
	}
	defer reader.Close()
	if got := one[int](t, reader, "SELECT count(*) FROM state"); got != 1 {
		t.Errorf("%d rows", got)
	}
	if _, err := reader.Exec("DELETE FROM state"); err == nil {
		t.Error("it can write")
	}
	if os.Getuid() != 0 {
		if err := os.Chmod(path, 0); err != nil {
			t.Fatal(err)
		}
		if _, err := OpenKnown(t.Context(), path); !errors.Is(err, fs.ErrPermission) {
			t.Errorf("unreadable: %v", err)
		}
	}
}
