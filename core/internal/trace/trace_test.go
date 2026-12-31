package trace

import (
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"
	"log/slog"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
)

func setUp(t *testing.T) (*Trace, *sql.DB, string) {
	t.Helper()
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	store, err := db.Open(path)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { store.Close() })
	return New(store, slog.New(slog.DiscardHandler), time.Hour), store, path
}

func process(t *testing.T, tr *Trace, batch ...event.Event) {
	t.Helper()
	tx, err := tr.db.Begin()
	if err != nil {
		t.Fatal(err)
	}
	defer tx.Rollback()
	if err := tr.Process(t.Context(), tx, batch); err != nil {
		t.Fatal(err)
	}
	if err := tx.Commit(); err != nil {
		t.Fatal(err)
	}
}

func count(t *testing.T, store *sql.DB) int {
	t.Helper()
	var n int
	if err := store.QueryRow("SELECT count(*) FROM events").Scan(&n); err != nil {
		t.Fatal(err)
	}
	return n
}

func TestStoresEveryKindButErrors(t *testing.T) {
	tr, store, _ := setUp(t)
	examples, err := filepath.Glob("../../../protocol/valid/*.json")
	if err != nil || len(examples) == 0 {
		t.Fatalf("no examples: %v", err)
	}
	for _, path := range examples {
		t.Run(filepath.Base(path), func(t *testing.T) {
			line, err := os.ReadFile(path)
			if err != nil {
				t.Fatal(err)
			}
			want, err := event.Parse(line)
			if err != nil {
				t.Fatal(err)
			}
			if _, err := store.Exec("DELETE FROM events"); err != nil {
				t.Fatal(err)
			}
			// An error of an issue that came from this message has the same message id.
			if _, err := store.Exec("INSERT INTO events (kind, message_id, issue_id, time, data) VALUES ('occurrence', ?, 1, 1, '{}')", want.ID); err != nil {
				t.Fatal(err)
			}
			process(t, tr, want)

			data, err := tr.Get(t.Context(), want.ID)
			if want.Kind == event.Failure {
				if !errors.Is(err, ErrNotFound) {
					t.Errorf("got %s %v", data, err)
				}
				return
			}
			if err != nil {
				t.Fatal(err)
			}
			var got event.Event
			if err := json.Unmarshal(data, &got); err != nil {
				t.Fatal(err)
			}
			// Compared as JSON, because there an empty list and no list are the same.
			if got, want := mustJSON(t, got), mustJSON(t, want); got != want {
				t.Errorf("got\n%s\nwant\n%s", got, want)
			}
		})
	}
}

func mustJSON(t *testing.T, e event.Event) string {
	t.Helper()
	data, err := json.Marshal(e)
	if err != nil {
		t.Fatal(err)
	}
	return string(data)
}

func TestDeleteBefore(t *testing.T) {
	tr, store, path := setUp(t)
	limit := time.UnixMilli(1_800_000_000_000)
	const old, kept = 2000, 50
	var batch []event.Event
	for i := range old + kept {
		at := limit.UnixMilli() - 1
		if i >= old {
			at = limit.UnixMilli()
		}
		kind := []event.Kind{event.Request, event.Job, event.Command, event.Cron}[i%4]
		batch = append(batch, event.Event{ID: fmt.Sprintf("%032x", i), Kind: kind, Time: at, Path: strings.Repeat("x", 9000)})
	}
	process(t, tr, batch...)
	if _, err := store.Exec("INSERT INTO events (kind, message_id, issue_id, time, data) VALUES ('occurrence', 'a', 1, 1, '{}')"); err != nil {
		t.Fatal(err)
	}
	before := fileSize(t, path)

	done := make(chan error, 1)
	go func() { done <- tr.DeleteBefore(t.Context(), limit) }()
	between := false // another query got its turn between two steps
	for running := true; running; {
		select {
		case err := <-done:
			if err != nil {
				t.Fatal(err)
			}
			running = false
		default:
			n := count(t, store)
			between = between || n > kept+1 && n < old+kept+1
		}
	}
	if !between {
		t.Error("nothing else could use the database while it was deleting")
	}
	if got := count(t, store); got != kept+1 {
		t.Errorf("%d rows left, want %d", got, kept+1)
	}
	if after := fileSize(t, path); after > before/10 {
		t.Errorf("the file had %d bytes and still has %d", before, after)
	}
	if _, err := tr.Get(t.Context(), batch[old].ID); err != nil {
		t.Error(err)
	}
}

// fileSize includes SQLite's second file, where writes go first.
func fileSize(t *testing.T, path string) int64 {
	t.Helper()
	var size int64
	for _, file := range []string{path, path + "-wal"} {
		info, err := os.Stat(file)
		if err != nil {
			t.Fatal(err)
		}
		size += info.Size()
	}
	return size
}

// Without auto_vacuum there is free space that cannot be given back.
func TestDeleteBeforeEndsWithoutAutoVacuum(t *testing.T) {
	tr, store, _ := setUp(t)
	// The setting changes only when the whole file is written again, and not in WAL mode.
	for _, query := range []string{"PRAGMA journal_mode = DELETE", "PRAGMA auto_vacuum = NONE", "VACUUM"} {
		if _, err := store.Exec(query); err != nil {
			t.Fatal(err)
		}
	}
	process(t, tr, event.Event{ID: "a", Kind: event.Job, Time: 1, Path: strings.Repeat("x", 90_000)})
	ctx, stop := context.WithTimeout(t.Context(), 5*time.Second)
	defer stop()
	if err := tr.DeleteBefore(ctx, time.Now()); err != nil {
		t.Fatal(err)
	}
	if free, err := freePages(t.Context(), store); err != nil || free == 0 {
		t.Errorf("%d free pages %v, so this proves nothing", free, err)
	}
}

func TestByTrace(t *testing.T) {
	tr, store, _ := setUp(t)
	process(t, tr,
		event.Event{ID: "job", Kind: event.Job, Time: 3, Trace: "t1"},
		event.Event{ID: "other", Kind: event.Request, Time: 1, Trace: "t2"},
		event.Event{ID: "none", Kind: event.Request, Time: 1},
		event.Event{ID: "request", Kind: event.Request, Time: 2, Trace: "t1"},
	)
	if _, err := store.Exec("INSERT INTO events (kind, message_id, trace, issue_id, time, data) VALUES ('occurrence', 'request', 't1', 1, 2, '{}')"); err != nil {
		t.Fatal(err)
	}
	for _, test := range []struct {
		trace string
		limit int
		want  string
	}{{"t1", 10, "request job"}, {"t1", 1, "request"}, {"t3", 10, ""}, {"", 10, ""}} {
		messages, err := tr.ByTrace(t.Context(), test.trace, test.limit)
		if err != nil {
			t.Fatal(err)
		}
		var ids []string
		for _, data := range messages {
			var e event.Event
			if err := json.Unmarshal(data, &e); err != nil {
				t.Fatal(err)
			}
			ids = append(ids, e.ID)
		}
		if got := strings.Join(ids, " "); got != test.want {
			t.Errorf("trace %q, limit %d: got %q, want %q", test.trace, test.limit, got, test.want)
		}
	}
}

// SCAN would mean reading all rows.
func TestQueriesUseAnIndex(t *testing.T) {
	_, store, _ := setUp(t)
	for query, want := range map[string]string{
		selectByID:    "SEARCH events USING INDEX events_message (message_id=?)",
		selectByTrace: "SEARCH events USING INDEX events_trace (trace=?) | USE TEMP B-TREE FOR ORDER BY",
	} {
		rows, err := store.Query("EXPLAIN QUERY PLAN "+query, make([]any, strings.Count(query, "?"))...)
		if err != nil {
			t.Fatal(err)
		}
		var steps []string
		for rows.Next() {
			var id, parent, unused int
			var step string
			if err := rows.Scan(&id, &parent, &unused, &step); err != nil {
				t.Fatal(err)
			}
			steps = append(steps, step)
		}
		rows.Close()
		if got := strings.Join(steps, " | "); got != want {
			t.Errorf("%s\ngot  %s\nwant %s", query, got, want)
		}
	}
}
