package main

import (
	"context"
	"database/sql"
	"errors"
	"log/slog"
	"testing"

	"lensd/internal/db"
	"lensd/internal/event"
	"lensd/internal/issue"
	"lensd/internal/metric"
	"lensd/internal/pipeline"
	"lensd/internal/trace"
)

// failing comes after the other processors, when they have already written.
type failing struct {
	fails func(batch []event.Event) error
}

func (f failing) Process(_ context.Context, _ *sql.Tx, batch []event.Event) error {
	return f.fails(batch)
}

// The issue, its occurrence, the hourly numbers and the message are saved together or not at all, so that
// a message that is processed again is counted once.
func TestAMessageProcessedAgainCountsOnce(t *testing.T) {
	odd := errors.New("odd")
	for name, test := range map[string]struct {
		fails  func(try int, batch []event.Event) error
		source func(try int) error
		want   int
	}{
		// The pipeline undoes the batch and takes the messages one by one.
		"one message is odd": {fails: func(_ int, batch []event.Event) error {
			for _, e := range batch {
				if e.ID == newID(0, 1) {
					return odd
				}
			}
			return nil
		}, want: 2},
		// Everything was written, but the source could not save its place, and gives the batch again.
		"the source fails first": {source: func(try int) error {
			if try == 0 {
				return odd
			}
			return nil
		}, want: 3},
	} {
		t.Run(name, func(t *testing.T) {
			p := newPlace(t)
			store, err := db.Open(p.database)
			if err != nil {
				t.Fatal(err)
			}
			defer store.Close()
			file, err := db.Watch(p.database, 0, 1<<30)
			if err != nil {
				t.Fatal(err)
			}
			log := slog.New(slog.DiscardHandler)
			try := 0
			last := failing{func(batch []event.Event) error {
				if test.fails == nil {
					return nil
				}
				return test.fails(try, batch)
			}}
			pipe := pipeline.New(store, file, log, trace.New(store), issue.New(store, nil), metric.New(store), last)

			var batch []event.Event
			for n := range 3 {
				e, err := event.Parse([]byte(message(newID(0, n))))
				if err != nil {
					t.Fatal(err)
				}
				batch = append(batch, e)
			}
			for ; ; try++ {
				err := pipe.Store(t.Context(), batch, func(*sql.Tx) error {
					if test.source == nil {
						return nil
					}
					return test.source(try)
				})
				if err == nil {
					break
				}
				if !errors.Is(err, odd) || try > 0 {
					t.Fatal(err)
				}
			}
			for query, times := range map[string]int{
				"SELECT count(*) FROM events WHERE kind = 'request'":                  1,
				"SELECT count(*) FROM events WHERE kind = 'occurrence'":               1,
				"SELECT sum(count) FROM issues":                                       1,
				"SELECT sum(count) FROM metrics WHERE kind = 'request'":               1,
				"SELECT sum(count) FROM metrics WHERE kind = 'query'":                 15 * 16 / 2,
				"SELECT count(*) FROM events WHERE trace = message_id AND issue_id=1": 1,
			} {
				var got int
				if err := store.QueryRow(query).Scan(&got); err != nil || got != test.want*times {
					t.Errorf("%s: got %d %v, want %d", query, got, err, test.want*times)
				}
			}
		})
	}
}
