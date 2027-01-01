package trace

import (
	"context"
	"database/sql"
	"time"

	"lensd/internal/event"
)

// Where a search stops that finds little. The time is for messages of most of a megabyte: storing waits for its turn
// on the processor meanwhile.
const (
	maxLooked  = 10_000
	maxLooking = 500 * time.Millisecond
)

type Trace struct {
	db         *sql.DB
	maxLooked  int
	maxLooking time.Duration
}

func New(db *sql.DB) *Trace { return &Trace{db: db, maxLooked: maxLooked, maxLooking: maxLooking} }

// Process stores each message that has a timeline page.
func (t *Trace) Process(ctx context.Context, tx *sql.Tx, batch []event.Event) error {
	for _, e := range batch {
		if e.Kind == event.Failure {
			continue
		}
		if err := insert(ctx, tx, e); err != nil {
			return err
		}
	}
	return nil
}
