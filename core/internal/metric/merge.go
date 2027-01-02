package metric

import (
	"context"
	"database/sql"
	"fmt"
)

const addToOther = `INSERT INTO metrics (kind, hour, key, count, failed, total_ms, max_ms, extra, times)
	SELECT kind, hour, ?, count, failed, total_ms, max_ms, extra, times FROM metrics WHERE kind = ? AND key = ?
	ON CONFLICT DO UPDATE SET count = count + excluded.count, failed = failed + excluded.failed, total_ms = total_ms + excluded.total_ms,
		max_ms = max(max_ms, excluded.max_ms), extra = extra + excluded.extra, times = add_times(times, excluded.times)`

// Merge puts the numbers of one name to those of another one, in every hour.
func Merge(ctx context.Context, tx *sql.Tx, kind, from, into string) error {
	if _, err := tx.ExecContext(ctx, addToOther, into, kind, from); err != nil {
		return fmt.Errorf("add the numbers of %s %s to %s: %w", kind, from, into, err)
	}
	if _, err := tx.ExecContext(ctx, "DELETE FROM metrics WHERE kind = ? AND key = ?", kind, from); err != nil {
		return fmt.Errorf("delete the numbers of %s %s: %w", kind, from, err)
	}
	return nil
}
