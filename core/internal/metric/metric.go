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

// Issue is the kind under which the errors of each issue are counted, by its id.
const Issue = "issue"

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
	// Extra depends on the kind: how many statements the runs made, or of a statement in how many pieces of work it ran. For
	// those of parts.go see there.
	Extra int64
	Times Times

	Place, Connection string // of a statement, when it is known: one of those it had
}

// Add puts the numbers of other runs to these.
func (n *Numbers) Add(more Numbers) {
	n.Count += more.Count
	n.Failed += more.Failed
	n.TotalMs += more.TotalMs
	n.MaxMs = max(n.MaxMs, more.MaxMs)
	n.Extra += more.Extra
	n.Times.add(&more.Times)
	n.Place, n.Connection = cmp.Or(n.Place, more.Place), cmp.Or(n.Connection, more.Connection)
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
		sums[k].Add(n)
	}
	for i := range batch {
		e := &batch[i]
		hour := hourOf(e.Time)
		if hour < daysUntil {
			hour = dayOf(hour)
		}
		inHour := func(kind, name string, n Numbers) { add(kind, hour, name, n) }
		if e.Kind != event.Failure && e.Outcome != event.Skipped {
			run := Numbers{Count: 1, TotalMs: e.Ms, MaxMs: e.Ms}
			if e.Outcome == event.Failed {
				run.Failed = 1
			}
			for _, query := range e.Queries {
				run.Extra += int64(query.N)
			}
			run.Times.count(e.Ms, 1)
			add(string(e.Kind), hour, e.Name, run)
			if e.Kind == event.Job {
				countAttempt(e, inHour)
			}
		}
		countCalls(e, inHour)
		countSteps(e, inHour)
		slowest := slowestRuns(e)
		for q, query := range e.Queries {
			add(Query, hour, query.SQL, statement(query, slowest[q]))
		}
	}
	return sums
}

// statement knows the longest run and the time of all: the others share what is left. One that read very often in one piece
// of work counts as Failed: it should have been a single statement.
func statement(query event.Query, slowest float64) Numbers {
	n := Numbers{Count: int64(query.N), TotalMs: query.Ms, MaxMs: slowest, Extra: 1, Place: query.Place(), Connection: query.Connection}
	if query.IsRepeated() {
		n.Failed = 1
	}
	n.Times.count(slowest, 1)
	if others := n.Count - 1; others > 0 {
		n.Times.count(max(0, query.Ms-slowest)/float64(others), others)
	}
	return n
}

// Happened is how often something happened at a time.
type Happened struct {
	Name  string
	Time  int64 // unix milliseconds
	Times int64
}

// Count adds what is not in the messages themselves, such as the issue that an error belongs to.
func (m *Metrics) Count(ctx context.Context, tx *sql.Tx, kind string, list []Happened) error {
	daysUntil, err := readDaysUntil(ctx, tx)
	if err != nil {
		return err
	}
	sums := map[key]*Numbers{}
	for _, h := range list {
		hour := hourOf(h.Time)
		if hour < daysUntil {
			hour = dayOf(hour)
		}
		k := key{page{kind, hour}, h.Name}
		if sums[k] == nil {
			sums[k] = &Numbers{}
		}
		sums[k].Count += h.Times
	}
	return m.save(ctx, tx, sums)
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
			rest[k.page].Add(*sums[k])
			continue
		}
		if err := insert(ctx, tx, k, *sums[k]); err != nil {
			return err
		}
		names[k.page]++
	}
	for p, n := range rest {
		n.Place, n.Connection = "", "" // they are various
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
