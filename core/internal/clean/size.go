package clean

import (
	"context"
	"math"
	"time"
)

// endOfTime makes everything old.
var endOfTime = time.UnixMilli(math.MaxInt64)

// keepSize deletes the oldest data when the database gets too large, whatever its age. It works in small steps, and
// storing goes on between them as long as there is room.
func (c *Cleaner) keepSize(ctx context.Context) error {
	must, err := c.file.MustShrink()
	if err != nil || !must {
		return err
	}
	// Deleting would only make the files larger while another program reads. And without it this can be enough.
	done, err := c.shrinkFiles(ctx)
	if err != nil || !done {
		return err
	}
	if must, err := c.file.MustShrink(); err != nil || !must {
		return err
	}
	for {
		// Measured before looking for something to delete: when there is nothing, all of this always stays.
		used, err := usedBytes(ctx, c.db)
		if err != nil {
			return err
		}
		if used <= c.file.Target() {
			c.file.SetStays(0)
			break
		}
		some, err := c.deleteFirst(ctx)
		if err != nil {
			return err
		}
		if !some {
			c.file.SetStays(used)
			c.log.Warn("issues and numbers always stay, and leave too little room: storing goes on, and the database can grow past -max-db-mb",
				"stays_mb", used>>20, "max_mb", c.file.MaxSize()>>20)
			break
		}
		if _, blocked, err := c.giveBack(ctx); err != nil || blocked {
			return err
		}
	}
	for {
		freed, blocked, err := c.giveBack(ctx)
		if err != nil || blocked {
			return err
		}
		if !freed {
			_, err := c.shrinkFiles(ctx)
			return err
		}
	}
}

// deleteFirst deletes some of the first feature that has anything to delete.
func (c *Cleaner) deleteFirst(ctx context.Context) (some bool, err error) {
	for _, feature := range c.features {
		if some, err := feature.DeleteOld(ctx, endOfTime); some || err != nil {
			return some, err
		}
	}
	return false, nil
}

// checkStays notices when what always stays has become small enough, such as after hours were added to days.
func (c *Cleaner) checkStays(ctx context.Context) error {
	if !c.file.LimitUnreachable() {
		return nil
	}
	used, err := usedBytes(ctx, c.db)
	if err == nil && used <= c.file.Target() {
		c.file.SetStays(0)
	}
	return err
}
