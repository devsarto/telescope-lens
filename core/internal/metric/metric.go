package metric

import (
	"cmp"
	"context"
	"database/sql"
	"slices"

	"lensd/internal/event"
)

// Query is the kind under which statements are counted. The other kinds are those of the messages.
const Query = "query"

// Rest is the name for all that came after an hour had maxNames different names.
const Rest = "(other)"

// maxNames is for each kind and hour. An application has fewer routes, jobs or statements in use in an hour.
const maxNames = 500

// maxSums is how many names of a range are kept in memory, a few megabytes.
const maxSums = 10_000

// Numbers are of all runs together.
type Numbers struct {
	Count   int64
	Failed  int64
	TotalMs float64
	MaxMs   float64
}

func (n *Numbers) add(more Numbers) {
	n.Count += more.Count
	n.Failed += more.Failed
	n.TotalMs += more.TotalMs
	n.MaxMs = max(n.MaxMs, more.MaxMs)
}

type Metrics struct {
	db       *sql.DB
	maxNames int
	maxSums  int
}

func New(db *sql.DB) *Metrics { return &Metrics{db: db, maxNames: maxNames, maxSums: maxSums} }

// page is what is limited together: one kind in one hour, or in one day when its hours were added together.
type page struct {
	kind string
	hour int64
}

type key struct {
	page
	name string
}

// Process adds the batch up in memory, and then writes each name once.
func (m *Metrics) Process(ctx context.Context, tx *sql.Tx, batch []event.Event) error {
	daysUntil, err := readDaysUntil(ctx, tx)
	if err != nil {
		return err
	}
	return m.save(ctx, tx, sum(batch, daysUntil))
}

func sum(batch []event.Event, daysUntil int64) map[key]*Numbers {
	sums := map[key]*Numbers{}
	add := func(kind string, hour int64, name string, n Numbers) {
		k := key{page{kind, hour}, name}
		if sums[k] == nil {
			sums[k] = &Numbers{}
		}
		sums[k].add(n)
	}
	for i := range batch {
		e := &batch[i]
		hour := hourOf(e.Time)
		if hour < daysUntil {
			hour = dayOf(hour)
		}
		if e.Kind != event.Failure && e.Outcome != event.Skipped {
			run := Numbers{Count: 1, TotalMs: e.Ms, MaxMs: e.Ms}
			if e.Outcome == event.Failed {
				run.Failed = 1
			}
			add(string(e.Kind), hour, e.Name, run)
		}
		slowest := slowestRuns(e)
		for q, query := range e.Queries {
			add(Query, hour, query.SQL, Numbers{Count: int64(query.N), TotalMs: query.Ms, MaxMs: slowest[q]})
		}
	}
	return sums
}

// slowestRuns gives the longest run of each statement. The timeline has each run, but it can be cut or left
// out. The average is then the best that is known: the longest run was not shorter.
func slowestRuns(e *event.Event) []float64 {
	slowest := make([]float64, len(e.Queries))
	for i, query := range e.Queries {
		slowest[i] = query.Ms / float64(query.N)
	}
	for _, step := range e.Timeline {
		if step.Type == event.StepQuery {
			slowest[*step.Ref] = max(slowest[*step.Ref], step.Ms)
		}
	}
	return slowest
}

// save writes in a fixed order, so that the same batch always gives the same names their place.
func (m *Metrics) save(ctx context.Context, tx *sql.Tx, sums map[key]*Numbers) error {
	keys := make([]key, 0, len(sums))
	for k := range sums {
		keys = append(keys, k)
	}
	slices.SortFunc(keys, func(a, b key) int {
		return cmp.Or(cmp.Compare(a.kind, b.kind), cmp.Compare(a.hour, b.hour), cmp.Compare(a.name, b.name))
	})

	names := map[page]int{} // how many an hour has; read only when there is a new one
	rest := map[page]*Numbers{}
	for _, k := range keys {
		known, err := update(ctx, tx, k, *sums[k])
		if err != nil {
			return err
		}
		if known {
			continue
		}
		if _, counted := names[k.page]; !counted {
			if names[k.page], err = countNames(ctx, tx, k.page); err != nil {
				return err
			}
		}
		if names[k.page] >= m.maxNames {
			if rest[k.page] == nil {
				rest[k.page] = &Numbers{}
			}
			rest[k.page].add(*sums[k])
			continue
		}
		if err := insert(ctx, tx, k, *sums[k]); err != nil {
			return err
		}
		names[k.page]++
	}
	for p, n := range rest {
		if err := saveRest(ctx, tx, key{p, Rest}, *n); err != nil {
			return err
		}
	}
	return nil
}

func saveRest(ctx context.Context, tx *sql.Tx, k key, n Numbers) error {
	known, err := update(ctx, tx, k, n)
	if known || err != nil {
		return err
	}
	return insert(ctx, tx, k, n)
}
