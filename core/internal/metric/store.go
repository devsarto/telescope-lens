package metric

import (
	"context"
	"database/sql"
	"fmt"
	"time"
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
	err = tx.QueryRowContext(ctx, "SELECT count(*) FROM metrics WHERE kind = ? AND hour = ? AND key <> ?", p.kind, p.hour, Rest).Scan(&n)
	if err != nil {
		return 0, fmt.Errorf("count the names of %s: %w", p.kind, err)
	}
	return n, nil
}

const (
	selectNames = `SELECT key, sum(count), sum(failed), sum(total_ms) AS total, max(max_ms) FROM metrics
		WHERE kind = ? AND hour >= ? AND hour < ? GROUP BY key ORDER BY total DESC, key LIMIT ?`

	// CROSS JOIN tells SQLite to go through the hours and look each one up, not the other way round.
	selectHours = `WITH RECURSIVE hours (hour) AS (SELECT ?1 WHERE ?1 < ?2 UNION ALL SELECT hour + 3600000 FROM hours WHERE hour + 3600000 < ?2)
		SELECT hours.hour, count, failed, total_ms, max_ms FROM hours CROSS JOIN metrics
		WHERE kind = ?3 AND metrics.hour = hours.hour AND key = ?4 ORDER BY hours.hour`
)

type Named struct {
	Name string
	Numbers
}

// Names returns the names of a kind that took the most time together, from the hour of from up to to.
func (m *Metrics) Names(ctx context.Context, kind string, from, to time.Time, limit int) ([]Named, error) {
	return query(ctx, m.db, func(rows *sql.Rows) (n Named, err error) {
		return n, rows.Scan(&n.Name, &n.Count, &n.Failed, &n.TotalMs, &n.MaxMs)
	}, selectNames, kind, hourOf(from.UnixMilli()), to.UnixMilli(), limit)
}

type Hour struct {
	Began time.Time
	Numbers
}

// Hours returns the numbers of one name, from the hour of from up to to. An hour in which it did not run
// is not there.
func (m *Metrics) Hours(ctx context.Context, kind, name string, from, to time.Time) ([]Hour, error) {
	return query(ctx, m.db, func(rows *sql.Rows) (h Hour, err error) {
		var began int64
		err = rows.Scan(&began, &h.Count, &h.Failed, &h.TotalMs, &h.MaxMs)
		h.Began = time.UnixMilli(began)
		return h, err
	}, selectHours, hourOf(from.UnixMilli()), to.UnixMilli(), kind, name)
}

func query[T any](ctx context.Context, db *sql.DB, scan func(*sql.Rows) (T, error), text string, values ...any) ([]T, error) {
	rows, err := db.QueryContext(ctx, text, values...)
	if err != nil {
		return nil, fmt.Errorf("read the numbers: %w", err)
	}
	defer rows.Close()
	var list []T
	for rows.Next() {
		one, err := scan(rows)
		if err != nil {
			return nil, fmt.Errorf("read the numbers: %w", err)
		}
		list = append(list, one)
	}
	if err := rows.Err(); err != nil {
		return nil, fmt.Errorf("read the numbers: %w", err)
	}
	return list, nil
}
