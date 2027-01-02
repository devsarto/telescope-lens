package trace

import (
	"context"
	"encoding/json/v2"
	"fmt"
	"math"
	"strings"
	"time"

	"lensd/internal/event"
)

// Browse says which whole messages to read, the one that began last first.
type Browse struct {
	Kinds        []event.Kind // none for all
	After        Position
	Since, Until time.Time // the zero time is no limit
	Within       time.Duration
	// Containing are texts that the JSON of a message must all have, in any case of ASCII. SQLite looks for them, so what has
	// none of them costs a twentieth.
	Containing []string
}

// Browsed is how far Each got.
type Browsed struct {
	Last Position // the last message that was read
	Cut  bool     // it stopped for its time, and not because there was no more or nobody wanted more
}

// Each reads messages until take returns false, there are no more or it took too long. It is for what the other ways to
// search do not know: what happened inside the messages.
func (t *Trace) Each(ctx context.Context, b Browse, take func(Position, *event.Event) (more bool)) (done Browsed, err error) {
	began := time.Now()
	kinds := b.Kinds
	if len(kinds) == 0 {
		kinds = []event.Kind{event.Request, event.Job, event.Command, event.Cron}
	}
	before, id := b.After.Time.UnixMilli(), b.After.ID
	if b.After == (Position{}) {
		before, id = math.MaxInt64, math.MaxInt64
	}
	until := int64(math.MaxInt64)
	if !b.Until.IsZero() {
		until = b.Until.UnixMilli()
	}
	// Each kind is in order in the index, and SQLite takes the next of them without reading them all.
	var parts []string
	var values []any
	data := "data"
	for i, text := range b.Containing {
		data = fmt.Sprintf("iif(data LIKE ?%d ESCAPE '\\', %s, NULL)", i+1, data)
		values = append(values, "%"+strings.NewReplacer(`\`, `\\`, "%", `\%`, "_", `\_`).Replace(text)+"%")
	}
	for _, kind := range kinds {
		parts = append(parts, "SELECT id, time, "+data+" FROM events WHERE kind = ? AND (time, id) < (?, ?) AND time >= ? AND time <= ?")
		values = append(values, string(kind), before, id, b.Since.UnixMilli(), until)
	}
	rows, err := t.db.QueryContext(ctx, strings.Join(parts, " UNION ALL ")+" ORDER BY time DESC, id DESC", values...)
	if err != nil {
		return done, fmt.Errorf("read the messages: %w", err)
	}
	defer rows.Close()
	for looked := 0; rows.Next(); looked++ {
		if looked > 0 && time.Since(began) > b.Within {
			done.Cut = true
			return done, nil
		}
		var at int64
		var data []byte
		if err := rows.Scan(&done.Last.ID, &at, &data); err != nil {
			return done, fmt.Errorf("read a message: %w", err)
		}
		done.Last.Time = time.UnixMilli(at)
		if data == nil {
			continue
		}
		var e event.Event
		if err := json.Unmarshal(data, &e); err != nil {
			return done, fmt.Errorf("read a message as JSON: %w", err)
		}
		if !take(done.Last, &e) {
			return done, nil
		}
	}
	return done, rows.Err()
}
