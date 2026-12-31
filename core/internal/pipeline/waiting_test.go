package pipeline

import (
	"context"
	"errors"
	"fmt"
	"testing"
	"time"

	"lensd/internal/db"
)

func TestWaiting(t *testing.T) {
	var w waiting
	began := time.Unix(1_800_000_000, 0)
	noRoom, tooLarge := fmt.Errorf("a: %w", db.ErrNoRoom), errors.Join(nil, db.ErrTooLarge)
	for _, step := range []struct {
		after  time.Duration // since the first
		err    error
		reason string
		since  time.Duration
	}{
		{0, nil, "", 0},
		{1 * time.Second, noRoom, "disk almost full", 1 * time.Second},
		{2 * time.Second, noRoom, "disk almost full", 1 * time.Second},
		{3 * time.Second, tooLarge, "size limit", 1 * time.Second}, // another reason, and still waiting
		{4 * time.Second, db.ErrReplaced, "database not usable", 1 * time.Second},
		{5 * time.Second, errors.New("an odd message"), "", 0},
		{6 * time.Second, tooLarge, "size limit", 6 * time.Second},
		{7 * time.Second, nil, "", 0},
		{8 * time.Second, noRoom, "disk almost full", 8 * time.Second},
		{8*time.Second + 2*forgetAfter, noRoom, "disk almost full", 8*time.Second + 2*forgetAfter}, // not since then
	} {
		now := began.Add(step.after)
		w.note(t.Context(), step.err, now)
		reason, since := w.get(now)
		if reason != step.reason || reason != "" && !since.Equal(began.Add(step.since)) {
			t.Errorf("after %v: got %q since %v", step.after, reason, since.Sub(began))
		}
	}
	// Nobody tries any more, so nothing waits.
	if reason, _ := w.get(began.Add(time.Hour)); reason != "" {
		t.Errorf("got %q", reason)
	}
	stopped, stop := context.WithCancel(t.Context())
	stop()
	w = waiting{}
	w.note(stopped, noRoom, began)
	if reason, _ := w.get(began); reason != "" {
		t.Errorf("stopped: got %q", reason)
	}
}

func TestNothingIsStoredAtTheSizeLimit(t *testing.T) {
	p, _, path := setUp(t, nil)
	var err error
	if p.file, err = db.Watch(path, 0, 1); err != nil {
		t.Fatal(err)
	}
	// It is allowed to be as large as it was, and some room more.
	exec(t, p.db, "WITH RECURSIVE n (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM n WHERE n < 20) INSERT INTO source SELECT zeroblob(1000000) FROM n")
	if err := p.Store(t.Context(), messages("a"), nil); !errors.Is(err, db.ErrTooLarge) {
		t.Errorf("got %v", err)
	}
	if reason, _ := p.Waiting(); reason != "size limit" {
		t.Errorf("got %q", reason)
	}
}
