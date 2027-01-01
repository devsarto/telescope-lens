package clean

import (
	"context"
	"database/sql"
	"log/slog"
	"os"
	"path/filepath"
	"testing"
	"time"

	"lensd/internal/db"
)

// rows is a feature whose rows are those of one kind.
type rows struct {
	db   *sql.DB
	kind string
}

func (r rows) DeleteOld(ctx context.Context, before time.Time) (bool, error) {
	result, err := r.db.ExecContext(ctx, "DELETE FROM events WHERE id IN (SELECT id FROM events WHERE kind = ? AND time < ? LIMIT 100)", r.kind, before.UnixMilli())
	if err != nil {
		return false, err
	}
	n, err := result.RowsAffected()
	return n > 0, err
}

func nothing(context.Context, time.Time) (bool, error) { return false, nil }

func setUp(t *testing.T, reserve int64) (*Cleaner, string) {
	t.Helper()
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	store, err := db.Open(path)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { store.Close() })
	file, err := db.Watch(path, reserve, 1<<30)
	if err != nil {
		t.Fatal(err)
	}
	return New(store, file, slog.New(slog.DiscardHandler), time.Hour, nothing, rows{store, "a"}, rows{store, "b"}), path
}

// insert adds rows of 9 KB.
func insert(t *testing.T, c *Cleaner, count int, kind string, at int64) {
	t.Helper()
	if _, err := c.db.Exec(`WITH RECURSIVE n (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < ?)
		INSERT INTO events (kind, message_id, time, data) SELECT ?, i, ?, printf('%.9000c', 'x') FROM n`, count, kind, at); err != nil {
		t.Fatal(err)
	}
}

func count(t *testing.T, c *Cleaner) int {
	t.Helper()
	var n int
	if err := c.db.QueryRow("SELECT count(*) FROM events").Scan(&n); err != nil {
		t.Fatal(err)
	}
	return n
}

func TestDeleteBefore(t *testing.T) {
	c, path := setUp(t, 0)
	limit := time.UnixMilli(1_800_000_000_000)
	const old, kept = 2000, 50
	insert(t, c, old/2, "a", limit.UnixMilli()-1)
	insert(t, c, old/2, "b", limit.UnixMilli()-1)
	insert(t, c, kept, "a", limit.UnixMilli())
	before := fileSize(t, path)

	done := make(chan error, 1)
	go func() { done <- c.deleteBefore(t.Context(), limit) }()
	between := false // another query got its turn between two steps
	for running := true; running; {
		select {
		case err := <-done:
			if err != nil {
				t.Fatal(err)
			}
			running = false
		default:
			n := count(t, c)
			between = between || n > kept && n < old+kept
		}
	}
	if !between {
		t.Error("nothing else could use the database while it was deleting")
	}
	if got := count(t, c); got != kept {
		t.Errorf("%d rows left, want %d", got, kept)
	}
	if after := fileSize(t, path); after > before/10 {
		t.Errorf("the file had %d bytes and still has %d", before, after)
	}
}

// What gets old later is deleted within a second or two when there is no room, not after a minute.
func TestCleansSoonerWhenStoringWaits(t *testing.T) {
	c, _ := setUp(t, 1<<60)
	go c.Run(t.Context())
	time.Sleep(100 * time.Millisecond) // the first time has passed
	insert(t, c, 1, "a", 1)
	for end := time.Now().Add(10 * time.Second); count(t, c) > 0; time.Sleep(10 * time.Millisecond) {
		if time.Now().After(end) {
			t.Fatal("it is still there")
		}
	}
}

// It is tried again each second while the disk is almost full, so a little each time would fill it.
func TestDeleteBeforeWritesNothingWhileAnotherProgramReads(t *testing.T) {
	c, path := setUp(t, 0)
	insert(t, c, 5000, "a", 1)
	other, err := db.Open(path)
	if err != nil {
		t.Fatal(err)
	}
	defer other.Close()
	rows, err := other.Query("SELECT id FROM events")
	if err != nil || !rows.Next() {
		t.Fatal(err)
	}
	defer rows.Close()

	if err := c.deleteBefore(t.Context(), time.Now()); err != nil {
		t.Fatal(err)
	}
	before, left := fileSize(t, path), count(t, c)
	for range 3 {
		if err := c.deleteBefore(t.Context(), time.Now()); err != nil {
			t.Fatal(err)
		}
	}
	if after := fileSize(t, path); after != before || count(t, c) != left || left == 0 {
		t.Errorf("the files had %d bytes and have %d, %d rows were left and %d are", before, after, left, count(t, c))
	}

	if err := rows.Close(); err != nil {
		t.Fatal(err)
	}
	if err := c.deleteBefore(t.Context(), time.Now()); err != nil || count(t, c) != 0 {
		t.Errorf("%d rows are left %v", count(t, c), err)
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
	c, _ := setUp(t, 0)
	// The setting changes only when the whole file is written again, and not in WAL mode.
	for _, query := range []string{"PRAGMA journal_mode = DELETE", "PRAGMA auto_vacuum = NONE", "VACUUM"} {
		if _, err := c.db.Exec(query); err != nil {
			t.Fatal(err)
		}
	}
	insert(t, c, 10, "a", 1)
	ctx, stop := context.WithTimeout(t.Context(), 5*time.Second)
	defer stop()
	if err := c.deleteBefore(ctx, time.Now()); err != nil {
		t.Fatal(err)
	}
	if free, err := freePages(t.Context(), c.db); err != nil || free == 0 {
		t.Errorf("%d free pages %v, so this proves nothing", free, err)
	}
}
