package clean

import (
	"context"
	"testing"
	"time"

	"lensd/internal/db"
)

func countKind(t *testing.T, c *Cleaner, kind string) (n int) {
	t.Helper()
	if err := c.db.QueryRow("SELECT count(*) FROM events WHERE kind = ?", kind).Scan(&n); err != nil {
		t.Fatal(err)
	}
	return n
}

func setUpWithLimit(t *testing.T) (*Cleaner, string) {
	t.Helper()
	c, path := setUp(t, 0)
	var err error
	if c.file, err = db.Watch(path, 0, 64<<20); err != nil {
		t.Fatal(err)
	}
	return c, path
}

func TestKeepSize(t *testing.T) {
	c, path := setUpWithLimit(t)
	young := time.Now().UnixMilli()
	insert(t, c, 1000, "a", young) // 9 MB
	insert(t, c, 1000, "b", young)
	if err := c.keepSize(t.Context()); err != nil || count(t, c) != 2000 {
		t.Errorf("%d rows are left %v, though all have room", count(t, c), err)
	}

	insert(t, c, 3000, "a", young)
	insert(t, c, 100, "other", young)
	if err := c.keepSize(t.Context()); err != nil {
		t.Fatal(err)
	}
	if a, b := countKind(t, c, "a"), countKind(t, c, "b"); a == 0 || a >= 4000 || b != 1000 {
		t.Errorf("%d of a and %d of b are left, want some of a and all of b", a, b)
	}
	if size := fileSize(t, path); size > c.file.Target() || size < c.file.Target()*3/4 {
		t.Errorf("%d bytes, want a little less than %d", size, c.file.Target())
	}

	insert(t, c, 4000, "b", young)
	if err := c.keepSize(t.Context()); err != nil {
		t.Fatal(err)
	}
	if a, b := countKind(t, c, "a"), countKind(t, c, "b"); a != 0 || b == 0 || b >= 5000 {
		t.Errorf("%d of a and %d of b are left, want none of a and some of b", a, b)
	}

	insert(t, c, 5000, "other", young) // 45 MB that no feature deletes
	if err := c.keepSize(t.Context()); err != nil {
		t.Fatal(err)
	}
	if n := count(t, c); n != 5100 || !c.file.Stuck() {
		t.Errorf("%d rows are left, stuck %v", n, c.file.Stuck())
	}
	if err := c.file.CheckSize(); err != nil {
		t.Errorf("storing must go on: %v", err)
	}
}

// It has nothing to delete, but its steps must be taken all the same, and in the same small way.
func TestSummarizes(t *testing.T) {
	c, _ := setUp(t, 0)
	left := 3
	c.summarize = func(context.Context, time.Time) (bool, error) {
		if left == 0 {
			return false, nil
		}
		left--
		return true, nil
	}
	if err := c.deleteBefore(t.Context(), time.UnixMilli(1)); err != nil || left != 0 {
		t.Errorf("%d steps left %v", left, err)
	}
}
