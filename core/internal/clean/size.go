package clean

import (
	"context"
	"math"
	"time"
)

// endOfTime makes everything old.
var endOfTime = time.UnixMilli(math.MaxInt64)

// keepSize deletes the oldest data when the database gets too large, whatever its age.
func (c *Cleaner) keepSize(ctx context.Context) error {
	if must, err := c.file.MustShrink(); !must || err != nil {
		return err
	}
	for _, feature := range c.features {
		if err := c.shrink(ctx, feature); err != nil {
			return err
		}
	}
	for freed := true; freed; {
		var err error
		if freed, err = freeSome(ctx, c.db); err != nil {
			return err
		}
	}
	if err := shrinkFiles(ctx, c.db); err != nil {
		return err
	}
	if err := c.file.Shrunk(); err != nil {
		return err
	}
	if c.file.Stuck() {
		c.log.Warn("the database is at its size limit with only issues and hourly or daily numbers left, which always stay; storing goes on, and it grows past the limit: set a higher -max-db-mb",
			"max_mb", c.file.MaxSize()>>20)
	}
	return nil
}

// shrink works in small steps, and storing goes on between them. It ends when the database is small enough or
// the feature has nothing left to delete.
func (c *Cleaner) shrink(ctx context.Context, feature Feature) error {
	for {
		used, err := usedBytes(ctx, c.db)
		if err != nil || used <= c.file.Target() {
			return err
		}
		some, err := feature.DeleteOld(ctx, endOfTime)
		if err != nil || !some {
			return err
		}
		if _, err := freeSome(ctx, c.db); err != nil {
			return err
		}
	}
}
