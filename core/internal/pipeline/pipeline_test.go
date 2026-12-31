package pipeline

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"log/slog"
	"maps"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"lensd/internal/db"
	"lensd/internal/event"
)

// writer stores the name of each message, and fails at the ones it is told to.
type writer struct {
	table string
	fails map[string]func() error
}

func (w writer) Process(ctx context.Context, tx *sql.Tx, batch []event.Event) error {
	for _, e := range batch {
		if _, err := tx.ExecContext(ctx, "INSERT INTO "+w.table+" VALUES (?)", e.Name); err != nil {
			return err
		}
		if fail := w.fails[e.Name]; fail != nil {
			if err := fail(); err != nil {
				return err
			}
		}
	}
	return nil
}

func setUp(t *testing.T, fails map[string]func() error) (*Pipeline, *sql.DB, string) {
	t.Helper()
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	store, err := db.Open(path)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { store.Close() })
	exec(t, store, "CREATE TABLE first (name); CREATE TABLE second (name UNIQUE); CREATE TABLE source (name)")
	log := slog.New(slog.DiscardHandler)
	file, err := db.Watch(path, 0, 1<<30)
	if err != nil {
		t.Fatal(err)
	}
	return New(store, file, log, writer{table: "first"}, writer{"second", fails}), store, path
}

func exec(t *testing.T, store *sql.DB, query string) {
	t.Helper()
	if _, err := store.Exec(query); err != nil {
		t.Fatal(err)
	}
}

func messages(names ...string) []event.Event {
	var batch []event.Event
	for _, name := range names {
		batch = append(batch, event.Event{Name: name})
	}
	return batch
}

func fromSource(tx *sql.Tx) error {
	_, err := tx.Exec("INSERT INTO source VALUES ('saved')")
	return err
}

// check compares what the two processors and the source wrote, and the counts.
func check(t *testing.T, p *Pipeline, want string, stored, failed int64) {
	t.Helper()
	var got string
	err := p.db.QueryRow(`SELECT (SELECT coalesce(group_concat(name, ' '), '') FROM first) || '|' ||
		(SELECT coalesce(group_concat(name, ' '), '') FROM second) || '|' || (SELECT count(*) FROM source)`).Scan(&got)
	if err != nil || got != want {
		t.Errorf("got %s %v, want %s", got, err, want)
	}
	counts, err := p.Counts(t.Context())
	if want := map[string]int64{"stored": stored, "failed": failed}; err != nil || !maps.Equal(counts, want) {
		t.Errorf("counts %v %v, want %v", counts, err, want)
	}
}

func TestStore(t *testing.T) {
	p, _, _ := setUp(t, nil)
	for _, batch := range [][]event.Event{messages("a", "b"), nil, messages("c")} {
		if err := p.Store(t.Context(), batch, fromSource); err != nil {
			t.Fatal(err)
		}
	}
	if err := p.Store(t.Context(), messages("d"), nil); err != nil {
		t.Fatal(err)
	}
	check(t, p, "a b c d|a b c d|3", 4, 0)
}

func TestOneOddMessageDoesNotStopTheOthers(t *testing.T) {
	for name, fail := range map[string]func() error{
		"error": func() error { return errors.New("odd") },
		"panic": func() error { panic("odd") },
	} {
		t.Run(name, func(t *testing.T) {
			p, _, _ := setUp(t, map[string]func() error{"odd": fail})
			if err := p.Store(t.Context(), messages("a", "odd", "b", "a"), fromSource); err != nil {
				t.Fatal(err)
			}
			// The second "a" breaks a rule of the table, which is a failure of that message too.
			check(t, p, "a b|a b|1", 2, 2)
		})
	}
}

func TestSourceFailsThenNothingIsSaved(t *testing.T) {
	p, _, _ := setUp(t, nil)
	odd := errors.New("odd")
	if err := p.Store(t.Context(), messages("a"), func(*sql.Tx) error { return odd }); !errors.Is(err, odd) {
		t.Errorf("got %v", err)
	}
	check(t, p, "||0", 0, 0)
}

// A stop in the middle of a message is not that message's fault.
func TestStopLeavesNothingOut(t *testing.T) {
	ctx, stop := context.WithCancel(t.Context())
	p, _, _ := setUp(t, map[string]func() error{"b": func() error { stop(); return ctx.Err() }})
	if err := p.Store(ctx, messages("a", "b"), fromSource); !errors.Is(err, context.Canceled) {
		t.Errorf("got %v", err)
	}
	check(t, p, "||0", 0, 0)
}

func TestFullDatabaseLeavesNothingOut(t *testing.T) {
	p, store, _ := setUp(t, nil)
	var names []string
	for i := range 20 {
		names = append(names, fmt.Sprintf("%d%s", i, strings.Repeat("x", 9000)))
	}
	exec(t, store, "PRAGMA max_page_count = 30")
	if err := p.Store(t.Context(), messages(names...), fromSource); !db.IsUnusable(err) {
		t.Errorf("got %v", err)
	}
	check(t, p, "||0", 0, 0)

	exec(t, store, "PRAGMA max_page_count = 100000")
	if err := p.Store(t.Context(), messages(names...), fromSource); err != nil {
		t.Fatal(err)
	}
	all := strings.Join(names, " ")
	check(t, p, all+"|"+all+"|1", 20, 0)
}

// Deleted while a batch is being stored: the batch is saved, but in a file nobody can open again. The
// source must hear that, and nothing may be stored after it.
func TestReplacedDatabaseIsAFailure(t *testing.T) {
	var path string
	p, _, made := setUp(t, map[string]func() error{"a": func() error { return os.Remove(path) }})
	path = made
	for _, name := range []string{"a", "b"} {
		if err := p.Store(t.Context(), messages(name), fromSource); !errors.Is(err, db.ErrReplaced) {
			t.Errorf("%s: got %v", name, err)
		}
	}
	check(t, p, "a|a|1", 1, 0)
}

func TestNothingIsStoredOnAnAlmostFullDisk(t *testing.T) {
	p, _, path := setUp(t, nil)
	var err error
	if p.file, err = db.Watch(path, 1<<60, 1<<30); err != nil {
		t.Fatal(err)
	}
	if err := p.Store(t.Context(), messages("a"), fromSource); !errors.Is(err, db.ErrNoRoom) {
		t.Errorf("got %v", err)
	}
	check(t, p, "||0", 0, 0)
}
