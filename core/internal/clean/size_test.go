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
	if n := count(t, c); n != 5100 || !c.file.LimitUnreachable() {
		t.Errorf("%d rows are left, unreachable %v", n, c.file.LimitUnreachable())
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

// While another program reads, nothing is deleted for nothing, and the connection is free again at once.
func TestKeepSizeWhileAnotherProgramReads(t *testing.T) {
	c, path := setUpWithLimit(t)
	insert(t, c, 5000, "a", time.Now().UnixMilli())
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
	insert(t, c, 1, "a", time.Now().UnixMilli())
	began := time.Now()
	if err := c.keepSize(t.Context()); err != nil {
		t.Fatal(err)
	}
	if took := time.Since(began); took > 3*time.Second {
		t.Errorf("it took %v", took)
	}
	if n := count(t, c); n != 5001 || c.file.LimitUnreachable() {
		t.Errorf("%d rows are left, unreachable %v", n, c.file.LimitUnreachable())
	}
	var wait int
	if err := c.db.QueryRow("PRAGMA busy_timeout").Scan(&wait); err != nil || wait != 5000 {
		t.Errorf("the database waits %d ms %v", wait, err)
	}

	if err := rows.Close(); err != nil {
		t.Fatal(err)
	}
	if err := c.keepSize(t.Context()); err != nil {
		t.Fatal(err)
	}
	if size := fileSize(t, path); size > c.file.Target() || c.file.LimitUnreachable() {
		t.Errorf("%d bytes, unreachable %v", size, c.file.LimitUnreachable())
	}
}

// A long -wal file is counted twice until it is moved into the database. When all fits after that, nothing is deleted.
func TestKeepSizeDeletesNothingWhenMovingIsEnough(t *testing.T) {
	c, path := setUpWithLimit(t)
	young := time.Now().UnixMilli()
	insert(t, c, 2000, "a", young) // 18 MB
	if done, err := c.shrinkFiles(t.Context()); err != nil || !done {
		t.Fatal(done, err)
	}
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
	insert(t, c, 2000, "a", young) // stays in the -wal file
	if err := rows.Close(); err != nil {
		t.Fatal(err)
	}

	must, err := c.file.MustShrink()
	if err != nil {
		t.Fatal(err)
	}
	used, err := usedBytes(t.Context(), c.db)
	if err != nil {
		t.Fatal(err)
	}
	if !must || used <= c.file.Target() {
		t.Fatalf("must shrink %v, %d bytes are used of %d: this proves nothing", must, used, c.file.Target())
	}
	if err := c.keepSize(t.Context()); err != nil {
		t.Fatal(err)
	}
	if n := count(t, c); n != 4000 {
		t.Errorf("%d rows are left of 4000, though all have room", n)
	}
}

func TestStaysCanGetSmallEnough(t *testing.T) {
	c, _ := setUpWithLimit(t)
	c.file.SetStays(1 << 30)
	if err := c.checkStays(t.Context()); err != nil || c.file.LimitUnreachable() {
		t.Errorf("unreachable %v %v", c.file.LimitUnreachable(), err)
	}
}
