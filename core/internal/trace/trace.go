package trace

import (
	"context"
	"database/sql"
	"log/slog"
	"time"

	"lensd/internal/event"
)

const cleanEvery = time.Minute

type Trace struct {
	db   *sql.DB
	log  *slog.Logger
	keep time.Duration
}

// New makes a Trace that keeps messages for as long as keep.
func New(db *sql.DB, log *slog.Logger, keep time.Duration) *Trace {
	return &Trace{db: db, log: log, keep: keep}
}

// Process stores each message that has a timeline page.
func (t *Trace) Process(ctx context.Context, tx *sql.Tx, batch []event.Event) error {
	for _, e := range batch {
		if e.Kind == event.Failure {
			continue
		}
		if err := insert(ctx, tx, e); err != nil {
			return err
		}
	}
	return nil
}

// Run deletes what is too old, once a minute, until ctx is done.
func (t *Trace) Run(ctx context.Context) {
	tick := time.NewTicker(cleanEvery)
	defer tick.Stop()
	for {
		if err := t.DeleteBefore(ctx, time.Now().Add(-t.keep)); err != nil && ctx.Err() == nil {
			t.log.Error("cannot delete old messages, trying again", "error", err)
		}
		select {
		case <-ctx.Done():
			return
		case <-tick.C:
		}
	}
}

// DeleteBefore deletes the messages that began before a time and gives their space back to the disk. It
// does so in small steps, and storing goes on between them.
func (t *Trace) DeleteBefore(ctx context.Context, before time.Time) error {
	for changed := false; ; changed = true {
		deleted, err := deleteSome(ctx, t.db, before.UnixMilli())
		if err != nil {
			return err
		}
		freed, err := freeSome(ctx, t.db)
		if err != nil {
			return err
		}
		if deleted || freed {
			continue
		}
		if changed {
			return shrinkFiles(ctx, t.db)
		}
		return nil
	}
}
