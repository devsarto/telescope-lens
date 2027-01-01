package backup

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"os"
	"strings"
	"time"

	"lensd/internal/clock"
)

// Plan is when a copy is made, and how many there are.
type Plan struct {
	At    string `json:"at,omitzero"` // such as 04:00; empty: only when somebody asks for one
	Zone  string `json:"zone,omitzero"`
	Keep  int    `json:"keep"`
	Since int64  `json:"since"` // unix milliseconds: an hour before this is not made up
	// KeepAll is after a restore: nobody knows how many copies were made since, so the next good one raises Keep to that.
	KeepAll bool `json:"keep_all,omitzero"`
}

const (
	// defaultAt is when few people use an application, and no time zone that changes its clock leaves this hour out.
	defaultAt = "04:00"
	// defaultKeep is two weeks to notice that something went wrong, and fits in the 10 GB that some storages give for free.
	defaultKeep = 14
	mostKeep    = 10_000
)

func (p Plan) checked() (Plan, error) {
	if p.Keep < 1 || p.Keep > mostKeep {
		return p, fmt.Errorf("the number of copies must be from 1 to %d", mostKeep)
	}
	if p.At = strings.TrimSpace(p.At); p.At == "" {
		return p, nil
	}
	at, err := time.Parse(clock.Layout, p.At)
	if err != nil {
		return p, errors.New("the time must be from 00:00 to 23:59")
	}
	p.At = at.Format(clock.Layout)
	if _, err := time.LoadLocation(p.Zone); err != nil || p.Zone == "" || p.Zone == "Local" {
		return p, errors.New("choose the time zone")
	}
	return p, nil
}

// Check says what is wrong with it.
func (p Plan) Check() error {
	if _, err := p.checked(); err != nil {
		return &WrongError{err}
	}
	return nil
}

// sinceAfter is for a change of the plan: an hour that has passed is not made up, unless the last good copy is from the
// night before. Then the one of tonight is still missing, and the change must not take it away.
func (p Plan) sinceAfter(h history, now time.Time) int64 {
	if p.At != "" && now.Sub(time.UnixMilli(h.Good)) > 20*time.Hour {
		return p.Since
	}
	return now.UnixMilli()
}

// SetPlan changes when copies are made and how many are kept.
func (b *Backups) SetPlan(ctx context.Context, plan Plan) error {
	plan, err := plan.checked()
	if err != nil {
		return &WrongError{err}
	}
	return inTransaction(ctx, b.db, func(tx *sql.Tx) error {
		before, _, err := readPlan(ctx, tx)
		if err != nil {
			return err
		}
		h, err := readHistory(ctx, tx)
		if err != nil {
			return err
		}
		plan.Since = before.sinceAfter(h, b.clock())
		return write(ctx, tx, keyPlan, plan)
	})
}

// pauses are those before each further try in one night. After the last one the next night comes.
var pauses = []time.Duration{10 * time.Minute, 30 * time.Minute, time.Hour, 2 * time.Hour}

// due says when the next copy comes, which can be a time that has passed. night is the hour it is for. Both are zero
// when none comes by itself.
//
// Any good copy since an hour counts as the one for it, whoever has made it. So after days without lensd one is made up,
// and not one for each day. A time that is more than a day ahead is from a wrong clock, and nothing waits for that.
func (p Plan) due(h history, now time.Time) (at, night time.Time, err error) {
	if p.At == "" {
		return at, night, nil
	}
	last, err := clock.Last(p.At, p.Zone, now)
	if err != nil {
		return at, night, err
	}
	next, err := clock.Next(p.At, p.Zone, now)
	if err != nil {
		return at, night, err
	}
	isTrue := func(ms int64) bool { return ms < now.Add(24*time.Hour).UnixMilli() }
	isDone := func(ms int64) bool { return ms >= last.UnixMilli() && isTrue(ms) }
	if isDone(h.Good) || isDone(p.Since) {
		return next, next, nil
	}
	if h.Night != last.UnixMilli() || h.Tries == 0 {
		return last, last, nil
	}
	if h.Tries > len(pauses) {
		return next, next, nil
	}
	pause := pauses[h.Tries-1]
	if at = time.UnixMilli(h.Tried).In(last.Location()).Add(pause); at.After(now.Add(pause)) { // the clock was put back
		at = last
	}
	return at, last, nil
}

// zoneHere is the time zone of this server, or UTC when it does not say its name.
func zoneHere() string {
	link, _ := os.Readlink("/etc/localtime")
	_, name, _ := strings.Cut(link, "zoneinfo/")
	if _, err := time.LoadLocation(name); err != nil || name == "" || strings.HasPrefix(name, "Etc/") {
		return "UTC"
	}
	return name
}

// ErrRestored is for a database that came from a copy. The server it is from can still run, and write to its folder.
var ErrRestored = errors.New("this database was restored from a copy, and the server from before could still use the same folder in " +
	"the storage. Say where the copies of this one go, with lensd backup set or on the dashboard: the same folder when that server is gone, or else another one")

// HoldBack is for a restored database, before a lensd uses it: no copy is made or deleted until somebody has said where
// they go.
func HoldBack(ctx context.Context, store *sql.DB) error {
	return inTransaction(ctx, store, func(tx *sql.Tx) error {
		if _, err := tx.ExecContext(ctx, "DELETE FROM state WHERE key IN (?, ?)", keyHistory, keyTold); err != nil { // it is that of the other server
			return fmt.Errorf("forget how the backups went: %w", err)
		}
		_, err := tx.ExecContext(ctx, "INSERT OR REPLACE INTO state SELECT ?, ? WHERE EXISTS (SELECT 1 FROM state WHERE key = ?)",
			keyRestored, time.Now().UnixMilli(), keyStorage)
		if err != nil {
			return fmt.Errorf("hold the backups back: %w", err)
		}
		return nil
	})
}

// GoOn says that the folder from before the restore belongs to this server now. It does not ask the storage.
func (b *Backups) GoOn(ctx context.Context) error {
	return inTransaction(ctx, b.db, func(tx *sql.Tx) error {
		plan, ok, err := readPlan(ctx, tx)
		if err != nil {
			return err
		}
		if ok {
			plan.Since, plan.KeepAll = b.clock().UnixMilli(), true
			if err := write(ctx, tx, keyPlan, plan); err != nil {
				return err
			}
		}
		if err := write(ctx, tx, keyHistory, history{From: b.clock().UnixMilli()}); err != nil {
			return err
		}
		_, err = tx.ExecContext(ctx, "DELETE FROM state WHERE key = ?", keyRestored)
		return err
	})
}
