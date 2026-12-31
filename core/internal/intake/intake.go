package intake

import (
	"context"
	"database/sql"

	"lensd/internal/event"
)

// Source is where messages come from. Run gives them to out until ctx is done, and returns nil then.
type Source interface {
	Run(ctx context.Context, out Sink) error
}

// Sink takes messages. When Store returns nil the whole batch was dealt with, and what also wrote is
// saved with it. When it returns an error nothing was saved, and the same batch can be given again.
//
// also is how a source remembers what it has handed over, so that a crash can neither lose a message
// nor store it twice. It can be nil. The batch can be empty, when only also has something to write.
type Sink interface {
	Store(ctx context.Context, batch []event.Event, also func(tx *sql.Tx) error) error
}
