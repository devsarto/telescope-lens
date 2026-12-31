package clean

import (
	"context"
	"database/sql"
	"errors"
	"log/slog"
	"time"

	"lensd/internal/db"
)

const cleanEvery = time.Minute

// Feature has rows that get old.
type Feature interface {
	// DeleteOld deletes some of what is older than a time, few enough to take a moment only. It returns false
	// when nothing is left to delete.
	DeleteOld(ctx context.Context, before time.Time) (some bool, err error)
}

type Cleaner struct {
	db       *sql.DB
	file     *db.File
	log      *slog.Logger
	keep     time.Duration
	features []Feature
}

// New makes a Cleaner that has everything deleted that is older than keep.
func New(store *sql.DB, file *db.File, log *slog.Logger, keep time.Duration, features ...Feature) *Cleaner {
	return &Cleaner{db: store, file: file, log: log, keep: keep, features: features}
}

// Run cleans until ctx is done.
func (c *Cleaner) Run(ctx context.Context) {
	tick := time.NewTicker(time.Second)
	defer tick.Stop()
	var last time.Time
	for {
		if time.Since(last) >= cleanEvery || errors.Is(c.file.CheckRoom(), db.ErrNoRoom) {
			last = time.Now()
			if err := c.deleteBefore(ctx, last.Add(-c.keep)); err != nil && ctx.Err() == nil {
				c.log.Error("cannot delete old data, trying again", "error", err)
			}
		}
		select {
		case <-ctx.Done():
			return
		case <-tick.C:
		}
	}
}

// deleteBefore works in small steps, and storing goes on between them.
func (c *Cleaner) deleteBefore(ctx context.Context, before time.Time) error {
	for changed := false; ; changed = true {
		deleted, err := c.deleteSome(ctx, before)
		if err != nil {
			return err
		}
		freed, err := freeSome(ctx, c.db)
		if err != nil {
			return err
		}
		if deleted || freed {
			continue
		}
		if changed {
			return shrinkFiles(ctx, c.db)
		}
		return nil
	}
}

func (c *Cleaner) deleteSome(ctx context.Context, before time.Time) (some bool, err error) {
	for _, feature := range c.features {
		deleted, err := feature.DeleteOld(ctx, before)
		if err != nil {
			return false, err
		}
		some = some || deleted
	}
	return some, nil
}
