package issue

import (
	"cmp"
	"context"
	"database/sql"
	"slices"
	"time"

	"lensd/internal/event"
)

// keepOccurrences is how many occurrences of one issue are kept, the newest.
const keepOccurrences = 50

type Status string

const (
	Open     Status = "open"
	Resolved Status = "resolved"
)

type Issue struct {
	ID        int64
	Class     string
	Message   string // of the newest occurrence, as Place
	Place     string // file:line
	Status    Status
	Regressed bool // open because it happened again after it was resolved
	Count     int64
	FirstSeen time.Time
	LastSeen  time.Time
}

// Occurrence is one time an issue happened: what its page shows. The message it came from has more, but is
// deleted sooner.
type Occurrence struct {
	MessageID string      `json:"-"` // these three have a column of their own
	Trace     string      `json:"-"`
	Time      time.Time   `json:"-"`
	Kind      event.Kind  `json:"kind"`
	Name      string      `json:"name"` // of the request, job, command or cron run
	Path      string      `json:"path"`
	User      string      `json:"user"`
	App       event.App   `json:"app"`
	Error     event.Error `json:"error"`
}

type Issues struct{ db *sql.DB }

func New(db *sql.DB) *Issues { return &Issues{db: db} }

// Process counts each error in the batch. An issue is written once, however many of its errors are there.
func (i *Issues) Process(ctx context.Context, tx *sql.Tx, batch []event.Event) error {
	for _, g := range group(batch) {
		id, err := save(ctx, tx, g)
		if err != nil {
			return err
		}
		for _, h := range g.newest() {
			if err := insertOccurrence(ctx, tx, id, h); err != nil {
				return err
			}
		}
		if err := deleteOldOccurrences(ctx, tx, id); err != nil {
			return err
		}
	}
	return nil
}

// happening is one error and the message it came in.
type happening struct {
	in    *event.Event
	error *event.Error
}

// issueGroup is the errors of one issue in one batch.
type issueGroup struct {
	fingerprint string
	happenings  []happening // sorted by time
}

// group keeps the order in which the issues are first seen, so that the same batch is always written in
// the same way.
func group(batch []event.Event) []*issueGroup {
	var groups []*issueGroup
	known := map[string]*issueGroup{}
	for i := range batch {
		for j := range batch[i].Errors {
			h := happening{&batch[i], &batch[i].Errors[j]}
			key := fingerprint(*h.error)
			g := known[key]
			if g == nil {
				g = &issueGroup{fingerprint: key}
				known[key] = g
				groups = append(groups, g)
			}
			g.happenings = append(g.happenings, h)
		}
	}
	for _, g := range groups {
		slices.SortStableFunc(g.happenings, func(a, b happening) int { return cmp.Compare(a.in.Time, b.in.Time) })
	}
	return groups
}

func (g *issueGroup) first() happening { return g.happenings[0] }
func (g *issueGroup) last() happening  { return g.happenings[len(g.happenings)-1] }

// newest leaves out what would be deleted again at once.
func (g *issueGroup) newest() []happening {
	return g.happenings[max(0, len(g.happenings)-keepOccurrences):]
}
