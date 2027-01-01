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
	// DeleteOld deletes some of what is older than a time, the oldest first and few enough to take a moment
	// only. It returns false when nothing is left to delete.
	DeleteOld(ctx context.Context, before time.Time) (some bool, err error)
}

// Summarize makes some of what always stays smaller, and is as quick as DeleteOld. It returns false when
// there is nothing to do.
type Summarize func(ctx context.Context, now time.Time) (some bool, err error)

type Cleaner struct {
	db        *sql.DB
	file      *db.File
	log       *slog.Logger
	keep      time.Duration
	summarize Summarize
	features  []Feature
}

// New makes a Cleaner that has everything deleted that is older than keep. When the database gets too large,
// the first feature loses its rows first.
func New(store *sql.DB, file *db.File, log *slog.Logger, keep time.Duration, summarize Summarize, features ...Feature) *Cleaner {
	return &Cleaner{db: store, file: file, log: log, keep: keep, summarize: summarize, features: features}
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
		if err := errors.Join(c.keepSize(ctx), c.checkStays(ctx)); err != nil && ctx.Err() == nil {
			c.log.Error("cannot make the database smaller, trying again", "error", err)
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
	// Nothing at all when another program is reading already: even a step each time would fill the disk in the end.
	if blocked, err := c.isBlocked(ctx); err != nil || blocked {
		return err
	}
	for changed := false; ; changed = true {
		summarized, err := c.summarize(ctx, time.Now())
		if err != nil {
			return err
		}
		deleted, err := c.deleteSome(ctx, before)
		if err != nil {
			return err
		}
		freed, blocked, err := c.giveBack(ctx)
		if err != nil || blocked {
			return err
		}
		if summarized || deleted || freed {
			continue
		}
		if changed {
			_, err := c.shrinkFiles(ctx)
			return err
		}
		return nil
	}
}

// giveBack makes the file somewhat smaller. When it is blocked the rest has to wait.
func (c *Cleaner) giveBack(ctx context.Context) (freed, blocked bool, err error) {
	if freed, err = freeSome(ctx, c.db); err != nil {
		return false, false, err
	}
	blocked, err = c.isBlocked(ctx)
	return freed, blocked, err
}

// isBlocked says that another program has been reading for so long that deleting only makes the -wal file grow.
func (c *Cleaner) isBlocked(ctx context.Context) (bool, error) {
	long, err := c.file.HasLongWAL()
	if err != nil || !long {
		return false, err
	}
	done, err := c.shrinkFiles(ctx)
	return !done, err
}

func (c *Cleaner) shrinkFiles(ctx context.Context) (done bool, err error) {
	done, err = shrinkFiles(ctx, c.db)
	if err == nil && !done {
		c.log.Warn("another program is reading the database, so its files cannot get smaller until that has finished")
	}
	return done, err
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
