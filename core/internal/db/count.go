package db

import (
	"context"
	"database/sql"
	"fmt"
)

// The counters are here because several features count, and a feature may import only event and db.
const countPrefix = "count."

// Count adds n to a counter that is kept for as long as the database.
func Count(tx *sql.Tx, name string, n int) error {
	if n == 0 {
		return nil
	}
	_, err := tx.Exec("INSERT INTO state VALUES (?, ?) ON CONFLICT DO UPDATE SET value = value + excluded.value", countPrefix+name, n)
	if err != nil {
		return fmt.Errorf("count %s: %w", name, err)
	}
	return nil
}

// ReadCounts returns the counters by name. One that never counted is 0.
func ReadCounts(ctx context.Context, db *sql.DB, names ...string) (map[string]int64, error) {
	counts := map[string]int64{}
	for _, name := range names {
		var n int64
		err := db.QueryRowContext(ctx, "SELECT coalesce((SELECT value FROM state WHERE key = ?), 0)", countPrefix+name).Scan(&n)
		if err != nil {
			return nil, fmt.Errorf("read the count %s: %w", name, err)
		}
		counts[name] = n
	}
	return counts, nil
}
