package pipeline

import (
	"context"
	"database/sql"
	"fmt"
)

// The keys in the table state.
const (
	keyStored = "pipeline.stored"
	keyFailed = "pipeline.failed"
)

func count(tx *sql.Tx, stored, failed int) error {
	for key, n := range map[string]int{keyStored: stored, keyFailed: failed} {
		if n == 0 {
			continue
		}
		if _, err := tx.Exec("INSERT INTO state VALUES (?, ?) ON CONFLICT DO UPDATE SET value = value + excluded.value", key, n); err != nil {
			return fmt.Errorf("count %s: %w", key, err)
		}
	}
	return nil
}

// Counts returns how many messages were stored and how many were left out because a processor failed
// on them, since the database was made.
func (p *Pipeline) Counts(ctx context.Context) (map[string]int64, error) {
	var stored, failed int64
	err := p.db.QueryRowContext(ctx, `SELECT coalesce(sum(value) FILTER (WHERE key = ?1), 0), coalesce(sum(value) FILTER (WHERE key = ?2), 0)
		FROM state WHERE key IN (?1, ?2)`, keyStored, keyFailed).Scan(&stored, &failed)
	if err != nil {
		return nil, fmt.Errorf("read the pipeline's counts: %w", err)
	}
	return map[string]int64{"stored": stored, "failed": failed}, nil
}
