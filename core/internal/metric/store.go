package metric

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"time"

	"lensd/internal/db"
)

// update adds to a name the hour already has. It returns false when it does not have it.
func update(ctx context.Context, tx *sql.Tx, k key, n Numbers) (known bool, err error) {
	result, err := tx.ExecContext(ctx, `UPDATE metrics SET count = count + ?, failed = failed + ?, total_ms = total_ms + ?, max_ms = max(max_ms, ?)
		WHERE kind = ? AND hour = ? AND key = ?`, n.Count, n.Failed, n.TotalMs, n.MaxMs, k.kind, k.hour, k.name)
	if err != nil {
		return false, fmt.Errorf("count %s %.100q: %w", k.kind, k.name, err)
	}
	rows, err := result.RowsAffected()
	return rows > 0, err
}

func insert(ctx context.Context, tx *sql.Tx, k key, n Numbers) error {
	_, err := tx.ExecContext(ctx, "INSERT INTO metrics (kind, hour, key, count, failed, total_ms, max_ms) VALUES (?, ?, ?, ?, ?, ?, ?)",
		k.kind, k.hour, k.name, n.Count, n.Failed, n.TotalMs, n.MaxMs)
	if err != nil {
		return fmt.Errorf("count %s %.100q: %w", k.kind, k.name, err)
	}
	return nil
}

func countNames(ctx context.Context, tx *sql.Tx, p page) (n int, err error) {
	err = tx.QueryRowContext(ctx, "SELECT count(*) FROM metrics WHERE kind = ? AND hour = ?", p.kind, p.hour).Scan(&n)
	if err != nil {
		return 0, fmt.Errorf("count the names of %s: %w", p.kind, err)
	}
	return n, nil
}

// A row of a whole day belongs to every range that touches the day. inRange takes the kind, the day and the
// hour in which the range begins, and its end.
const (
	inRange = "WHERE kind = ? AND hour >= ? AND (hour >= ? OR hour < (" + selectDaysUntil + ")) AND hour < ?"
	// The last three are of all names, also of those over the limit.
	selectNames = `SELECT key, sum(count) AS runs, sum(failed) AS failures, sum(total_ms) AS total, max(max_ms) AS slowest,
		count(*) OVER (), sum(sum(count)) OVER (), sum(sum(failed)) OVER () FROM metrics
		` + inRange + ` GROUP BY key ORDER BY `
	thenNames   = ` DESC, total DESC, key LIMIT ?`
	selectFirst = "SELECT hour FROM metrics WHERE kind = ? ORDER BY hour LIMIT 1"
	// selectLastLike reads back from a time until there is one.
	selectLastLike = `SELECT hour, hour < (` + selectDaysUntil + `) FROM metrics
		WHERE kind = ? AND hour < ? AND (? = '' OR key = ?) AND failed >= ? AND max_ms >= ? ORDER BY hour DESC LIMIT 1`
	selectHours = `SELECT hour, hour < (` + selectDaysUntil + `), count, failed, total_ms, max_ms FROM metrics
		` + inRange + ` AND key = ? ORDER BY hour`
)

type Named struct {
	Name string
	Numbers
}

// Order is what Names puts first: the column with the highest number.
type Order string

const (
	ByTotal   Order = "total"
	ByCount   Order = "runs"
	ByFailed  Order = "failures"
	BySlowest Order = "slowest"
)

// Names is a part of the names of a kind, and what it is a part of.
type Names struct {
	List   []Named
	All    int   // how many names there are
	Count  int64 // of all names together, as Failed
	Failed int64
	From   time.Time // where the numbers really begin: see Began
	Day    bool
}

// Names returns the first names of a kind in an order, from the hour of from up to to. Of what is older than
// keepHours it counts whole days.
func (m *Metrics) Names(ctx context.Context, kind string, from, to time.Time, order Order, limit int) (n Names, err error) {
	if n.From, n.Day, err = m.began(ctx, from); err != nil {
		return n, err
	}
	n.List, err = db.ReadAll(ctx, m.db, func(rows *sql.Rows) (one Named, err error) {
		err = rows.Scan(&one.Name, &one.Count, &one.Failed, &one.TotalMs, &one.MaxMs, &n.All, &n.Count, &n.Failed)
		return one, err
	}, selectNames+string(order)+thenNames, kind, dayOf(from.UnixMilli()), hourOf(from.UnixMilli()), to.UnixMilli(), limit)
	if err != nil {
		return n, fmt.Errorf("read the names of %s: %w", kind, err)
	}
	return n, nil
}

// began is where a range begins: its first hour, or the whole day when the hours of that day were added together.
func (m *Metrics) began(ctx context.Context, from time.Time) (at time.Time, day bool, err error) {
	var until int64
	if err := m.db.QueryRowContext(ctx, selectDaysUntil).Scan(&until); err != nil {
		return at, false, fmt.Errorf("read which hours are in days: %w", err)
	}
	hour := hourOf(from.UnixMilli())
	if hour < until {
		return time.UnixMilli(dayOf(hour)), true, nil
	}
	return time.UnixMilli(hour), false, nil
}

// First returns the first hour that has numbers of a kind. ok is false when there is none.
func (m *Metrics) First(ctx context.Context, kind string) (hour time.Time, ok bool, err error) {
	var ms int64
	err = m.db.QueryRowContext(ctx, selectFirst, kind).Scan(&ms)
	if errors.Is(err, sql.ErrNoRows) {
		return hour, false, nil
	}
	if err != nil {
		return hour, false, fmt.Errorf("read the first hour of %s: %w", kind, err)
	}
	return time.UnixMilli(ms), true, nil
}

// Like says which runs LastLike looks for. An empty name is any.
type Like struct {
	Name   string
	Failed bool
	FromMs float64 // took this long or longer
}

// LastLike returns the last hour, or whole day, that began before a time and had such a run. With both Failed and
// FromMs it can have been two runs. A name that was counted as Rest is not found.
func (m *Metrics) LastLike(ctx context.Context, kind string, like Like, before time.Time) (began, ended time.Time, ok bool, err error) {
	var hour int64
	var day bool
	err = m.db.QueryRowContext(ctx, selectLastLike, kind, before.UnixMilli(), like.Name, like.Name, like.Failed, like.FromMs).Scan(&hour, &day)
	if errors.Is(err, sql.ErrNoRows) {
		return began, ended, false, nil
	}
	if err != nil {
		return began, ended, false, fmt.Errorf("look for the last hour of %s %.100q: %w", kind, like.Name, err)
	}
	length := time.Hour
	if day {
		length = 24 * time.Hour
	}
	began = time.UnixMilli(hour)
	return began, began.Add(length), true, nil
}

type Hour struct {
	Began time.Time
	Day   bool // a whole day (UTC), whose hours were added together
	Numbers
}

// Hours returns the numbers of one name, from the hour of from up to to. An hour in which it did not run
// is not there. What is older than keepHours comes as whole days.
func (m *Metrics) Hours(ctx context.Context, kind, name string, from, to time.Time) ([]Hour, error) {
	hours, err := db.ReadAll(ctx, m.db, func(rows *sql.Rows) (h Hour, err error) {
		var began int64
		err = rows.Scan(&began, &h.Day, &h.Count, &h.Failed, &h.TotalMs, &h.MaxMs)
		h.Began = time.UnixMilli(began)
		return h, err
	}, selectHours, kind, dayOf(from.UnixMilli()), hourOf(from.UnixMilli()), to.UnixMilli(), name)
	if err != nil {
		return nil, fmt.Errorf("read the hours of %s %.100q: %w", kind, name, err)
	}
	return hours, nil
}
