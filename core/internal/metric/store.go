package metric

import (
	"context"
	"database/sql"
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
	inRange     = "WHERE kind = ? AND hour >= ? AND (hour >= ? OR hour < (" + selectDaysUntil + ")) AND hour < ?"
	selectNames = `SELECT key, sum(count), sum(failed), sum(total_ms) AS total, max(max_ms) FROM metrics
		` + inRange + ` GROUP BY key ORDER BY total DESC, key LIMIT ?`
	selectHours = `SELECT hour, hour < (` + selectDaysUntil + `), count, failed, total_ms, max_ms FROM metrics
		` + inRange + ` AND key = ? ORDER BY hour`
)

type Named struct {
	Name string
	Numbers
}

// Names returns the names of a kind that took the most time together, from the hour of from up to to. Of what
// is older than keepHours it counts whole days.
func (m *Metrics) Names(ctx context.Context, kind string, from, to time.Time, limit int) ([]Named, error) {
	names, err := db.ReadAll(ctx, m.db, func(rows *sql.Rows) (n Named, err error) {
		err = rows.Scan(&n.Name, &n.Count, &n.Failed, &n.TotalMs, &n.MaxMs)
		return n, err
	}, selectNames, kind, dayOf(from.UnixMilli()), hourOf(from.UnixMilli()), to.UnixMilli(), limit)
	if err != nil {
		return nil, fmt.Errorf("read the names of %s: %w", kind, err)
	}
	return names, nil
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
