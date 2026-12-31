package pipeline

import (
	"context"

	"lensd/internal/db"
)

const (
	countStored = "stored"
	countFailed = "failed"
)

// Counts returns how many messages were stored and how many were left out because a processor failed
// on them, since the database was made.
func (p *Pipeline) Counts(ctx context.Context) (map[string]int64, error) {
	return db.ReadCounts(ctx, p.db, countStored, countFailed)
}
