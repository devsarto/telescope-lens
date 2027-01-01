package backup

import (
	"context"
	"database/sql"
	"fmt"
	"time"
)

const (
	// tellAfter is how long there may be no good copy when no try has failed: such as on a restored server, where none is
	// begun. A night in which all tries failed is told at once.
	tellAfter = 3 * 24 * time.Hour
	tellAgain = 7 * 24 * time.Hour
)

// News is what people have to hear who do not look at the page.
type News struct {
	Good                bool // it works again
	Again               bool // it was told before, and goes on
	Title, Text, Reason string
}

// told is there from when people heard that there is no backup until they heard that there is one again.
type told struct {
	At   int64  `json:"at"`   // the last time, in unix milliseconds
	Name string `json:"name"` // of the last good copy then. A time would not do, as clocks can be wrong
}

// tell says once that there is no backup, then once a week, and once that it works again. failed is why no try could begin
// now, or nil.
func (b *Backups) tell(ctx context.Context, failed error) error {
	if b.Tell == nil {
		return nil
	}
	if isSet, err := has(ctx, b.db, keyStorage); err != nil || !isSet {
		return err
	}
	h, err := readHistory(ctx, b.db)
	if err != nil {
		return err
	}
	var before told
	wasTold, err := readInto(ctx, b.db, keyTold, &before)
	if err != nil {
		return err
	}
	if wasTold && h.Name != "" && h.Name != before.Name {
		return b.tellAnd(ctx, News{Good: true, Title: "Backups work again", Text: "A good copy of the Lens database was made on " + b.date(h.Good) + "."},
			func(tx *sql.Tx) error {
				_, err := tx.ExecContext(ctx, "DELETE FROM state WHERE key = ?", keyTold)
				return err
			})
	}
	now := b.clock()
	if wasTold && now.Sub(time.UnixMilli(before.At)).Abs() < tellAgain {
		return nil
	}
	reason, err := b.trouble(ctx, h, now, failed)
	if err != nil || reason == "" {
		return err
	}
	text := "Lens has made no good copy of its database yet. If this server is lost now, all that Lens has stored is lost with it."
	if h.Good > 0 {
		text = "The last good copy of the Lens database is from " + b.date(h.Good) + ". If this server is lost now, everything since then is lost with it."
	}
	return b.tellAnd(ctx, News{Again: wasTold, Title: "No backup was made", Reason: reason, Text: text + " You hear of this again each week until it works."},
		func(tx *sql.Tx) error { return write(ctx, tx, keyTold, told{At: now.UnixMilli(), Name: h.Name}) })
}

// tellAnd notes in the same transaction that it was told, so that a restart neither loses nor repeats it.
func (b *Backups) tellAnd(ctx context.Context, news News, note func(tx *sql.Tx) error) error {
	err := inTransaction(ctx, b.db, func(tx *sql.Tx) error {
		if err := b.Tell(ctx, tx, news); err != nil {
			return err
		}
		return note(tx)
	})
	if err != nil {
		return fmt.Errorf("tell how the backups go: %w", err)
	}
	return nil
}

// trouble is why there is no new good copy, or empty when that is not worth telling.
func (b *Backups) trouble(ctx context.Context, h history, now time.Time, failed error) (string, error) {
	plan, ok, err := readPlan(ctx, b.db)
	if err != nil || ok && plan.At == "" { // somebody has chosen that none is made
		return "", err
	}
	var restored int64
	held, err := readInto(ctx, b.db, keyRestored, &restored)
	if err != nil {
		return "", err
	}
	last := time.Time{}
	for _, ms := range []int64{h.Good, h.From, plan.Since, restored} {
		if at := time.UnixMilli(ms); at.After(last) && at.Before(now.Add(24*time.Hour)) { // later is from a wrong clock
			last = at
		}
	}
	hasFailed := h.Tries > len(pauses) // a good copy begins to count anew
	if !hasFailed && now.Sub(last) < tellAfter {
		return "", nil
	}
	switch {
	case held:
		return ErrRestored.Error(), nil
	case !ok:
		return "nobody has said when copies are made, or that cannot be read any more: choose the time on the page Backup", nil
	case failed != nil: // what was noted is from a try before that
		return "no copy can be begun: " + failed.Error(), nil
	case h.Reason != "":
		return h.Reason, nil
	}
	return "no try came to its end: lensd was ended during each one, or another backup held it up. Its log says more", nil
}

// date is in the time zone of this server, as on the page.
func (b *Backups) date(ms int64) string {
	return time.UnixMilli(ms).Format("2 January 2006, 15:04 MST")
}
