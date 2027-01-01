package trace

import (
	"context"
	"database/sql"

	"lensd/internal/event"
)

// maxLooked is where a search stops that finds little.
const maxLooked = 10_000

type Trace struct {
	db        *sql.DB
	maxLooked int
}

func New(db *sql.DB) *Trace { return &Trace{db: db, maxLooked: maxLooked} }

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
