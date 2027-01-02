package metric

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"time"

	"lensd/internal/event"
)

const (
	hourMs = int64(time.Hour / time.Millisecond)
	dayMs  = 24 * hourMs
)

// keepHours is how long each hour is kept apart.
const keepHours = 30 * 24 * time.Hour

var kinds = []string{string(event.Request), string(event.Job), string(event.Command), string(event.Cron), Query, Issue, Attempt, TimedOut, Wait, Call, NoAnswer, Step}

func hourOf(milliseconds int64) int64 { return milliseconds - milliseconds%hourMs }
func dayOf(milliseconds int64) int64  { return milliseconds - milliseconds%dayMs }

// HoursToDays adds one hour that is older than keepHours to the row of its day, which has the time of the day's
// first hour. It returns false when there is none left.
//
// The hour, its day and how far this has come are saved together, so no hour is added twice, however often
// this runs or is killed.
func (m *Metrics) HoursToDays(ctx context.Context, now time.Time) (some bool, err error) {
	tx, err := m.db.BeginTx(ctx, nil)
	if err != nil {
		return false, fmt.Errorf("begin adding hours to days: %w", err)
	}
	defer tx.Rollback()

	until, err := readDaysUntil(ctx, tx)
	if err != nil {
		return false, err
	}
	hour, found, err := nextHour(ctx, tx, until)
	if err != nil || !found || hour >= dayOf(now.Add(-keepHours).UnixMilli()) {
		return false, err
	}
	if day := dayOf(hour); day != hour { // the first hour is in the right place already
		if err := moveHour(ctx, tx, hour, day); err != nil {
			return false, err
		}
	}
	if err := saveDaysUntil(ctx, tx, hour+hourMs); err != nil {
		return false, err
	}
	if err := tx.Commit(); err != nil {
		return false, fmt.Errorf("commit adding an hour to its day: %w", err)
	}
	return true, nil
}

// keyDaysUntil is the key in the table state for how far this has come: a row with an earlier hour is of a
// whole day. A late message is counted in the day's row then.
const keyDaysUntil = "metric.days_until"

const selectDaysUntil = "SELECT coalesce((SELECT value FROM state WHERE key = '" + keyDaysUntil + "'), 0)"

func readDaysUntil(ctx context.Context, tx *sql.Tx) (until int64, err error) {
	if err := tx.QueryRowContext(ctx, selectDaysUntil).Scan(&until); err != nil {
		return 0, fmt.Errorf("read which hours are in days: %w", err)
	}
	return until, nil
}

func saveDaysUntil(ctx context.Context, tx *sql.Tx, until int64) error {
	_, err := tx.ExecContext(ctx, "INSERT INTO state VALUES (?, ?) ON CONFLICT DO UPDATE SET value = excluded.value", keyDaysUntil, until)
	if err != nil {
		return fmt.Errorf("save which hours are in days: %w", err)
	}
	return nil
}

const selectNextHour = "SELECT hour FROM metrics WHERE kind = ? AND hour >= ? ORDER BY hour LIMIT 1"

// nextHour is the first one that has numbers. It asks for each kind, because then the table's own order is enough.
func nextHour(ctx context.Context, tx *sql.Tx, from int64) (first int64, found bool, err error) {
	for _, kind := range kinds {
		var hour int64
		err := tx.QueryRowContext(ctx, selectNextHour, kind, from).Scan(&hour)
		if errors.Is(err, sql.ErrNoRows) {
			continue
		}
		if err != nil {
			return 0, false, fmt.Errorf("look for hours of %s: %w", kind, err)
		}
		if !found || hour < first {
			first, found = hour, true
		}
	}
	return first, found, nil
}

func moveHour(ctx context.Context, tx *sql.Tx, hour, day int64) error {
	for _, kind := range kinds {
		_, err := tx.ExecContext(ctx, `INSERT INTO metrics (kind, hour, key, count, failed, total_ms, max_ms, extra, times, place, connection)
			SELECT kind, ?, key, count, failed, total_ms, max_ms, extra, times, place, connection FROM metrics WHERE kind = ? AND hour = ?
			ON CONFLICT DO UPDATE SET count = count + excluded.count, failed = failed + excluded.failed,
				total_ms = total_ms + excluded.total_ms, max_ms = max(max_ms, excluded.max_ms),
				extra = extra + excluded.extra, times = add_times(times, excluded.times),
				place = coalesce(nullif(excluded.place, ''), place), connection = coalesce(nullif(excluded.connection, ''), connection)`, day, kind, hour)
		if err != nil {
			return fmt.Errorf("add an hour of %s to its day: %w", kind, err)
		}
		if _, err := tx.ExecContext(ctx, "DELETE FROM metrics WHERE kind = ? AND hour = ?", kind, hour); err != nil {
			return fmt.Errorf("delete an hour of %s: %w", kind, err)
		}
	}
	return nil
}
