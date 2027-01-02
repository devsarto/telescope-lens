package metric

import (
	"database/sql"
	"fmt"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
)

const hour = 3_600_000

// noon is the beginning of an hour.
var noon = time.Date(2026, 12, 31, 12, 0, 0, 0, time.UTC)

func setUp(t *testing.T) (*Metrics, *sql.DB) {
	t.Helper()
	store, err := db.Open(filepath.Join(t.TempDir(), "lens.sqlite"))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { store.Close() })
	return New(store), store
}

func process(t *testing.T, m *Metrics, batch ...event.Event) {
	t.Helper()
	tx, err := m.db.Begin()
	if err != nil {
		t.Fatal(err)
	}
	defer tx.Rollback()
	if err := m.Process(t.Context(), tx, batch); err != nil {
		t.Fatal(err)
	}
	if err := tx.Commit(); err != nil {
		t.Fatal(err)
	}
}

func run(kind event.Kind, name string, at int64, ms float64, outcome event.Outcome) event.Event {
	return event.Event{Kind: kind, Name: name, Time: noon.UnixMilli() + at, Ms: ms, Outcome: outcome}
}

// all is every row, as text.
func all(t *testing.T, store *sql.DB) []string {
	t.Helper()
	rows, err := store.Query("SELECT kind, (hour - ?) / 3600000, key, count, failed, total_ms, max_ms FROM metrics ORDER BY kind, hour, key", noon.UnixMilli())
	if err != nil {
		t.Fatal(err)
	}
	defer rows.Close()
	var list []string
	for rows.Next() {
		var kind, key string
		var hour, count, failed int
		var total, most float64
		if err := rows.Scan(&kind, &hour, &key, &count, &failed, &total, &most); err != nil {
			t.Fatal(err)
		}
		list = append(list, fmt.Sprintf("%s %d %s: %d %d %v %v", kind, hour, key, count, failed, total, most))
	}
	return list
}

func compare(t *testing.T, store *sql.DB, want ...string) {
	t.Helper()
	if got := all(t, store); !slices.Equal(got, want) {
		t.Errorf("got\n%s\nwant\n%s", strings.Join(got, "\n"), strings.Join(want, "\n"))
	}
}

func TestCountsEachKindAndName(t *testing.T) {
	batch := []event.Event{
		run(event.Request, "GET /a", 0, 10, event.OK),
		run(event.Request, "GET /a", hour-1, 30, event.Failed),
		run(event.Request, "GET /a", hour, 5, event.OK),
		run(event.Request, "GET /b", 0, 1, event.OK),
		run(event.Job, "GET /a", 0, 2, event.OK), // the same name, another kind
		run(event.Command, "clean", 0, 3, event.Failed),
		run(event.Cron, "clean", -1, 4, event.OK),
		run(event.Cron, "clean", 0, 0, event.Skipped),
		{Kind: event.Failure, Name: "/page", Time: noon.UnixMilli()},
	}
	want := []string{
		"attempt 0 GET /a\x1f\x1f: 1 0 2 2",
		"command 0 clean: 1 1 3 3",
		"cron -1 clean: 1 0 4 4",
		"job 0 GET /a: 1 0 2 2",
		"request 0 GET /a: 2 1 40 30",
		"request 0 GET /b: 1 0 1 1",
		"request 1 GET /a: 1 0 5 5",
	}
	m, store := setUp(t)
	process(t, m, batch...)
	compare(t, store, want...)

	// One by one gives the same.
	m, store = setUp(t)
	for _, e := range batch {
		process(t, m, e)
	}
	compare(t, store, want...)
}

func TestStatements(t *testing.T) {
	m, store := setUp(t)
	first, second := 0, 1
	e := run(event.Request, "GET /a", 0, 50, event.Failed)
	e.Queries = []event.Query{{SQL: "select 1", N: 4, Ms: 8}, {SQL: "select 2", N: 2, Ms: 6}}
	e.Timeline = []event.Step{
		{Type: event.StepQuery, Ref: &first, Ms: 5}, {Type: event.StepQuery, Ref: &first, Ms: 1},
		{Type: event.StepQuery, Ref: &second, Ms: 1}, // the slower one is missing
		{Type: "log", Ms: 99},
	}
	background := event.Event{Kind: event.Failure, Time: noon.UnixMilli(), Queries: []event.Query{{SQL: "select 1", N: 1, Ms: 3}}}
	process(t, m, e, background)
	compare(t, store, "query 0 select 1: 5 0 11 5", "query 0 select 2: 2 0 6 3", "request 0 GET /a: 1 1 50 50",
		"step 0 log: 1 0 0 0", "step 0 query: 3 0 0 0")
}

func TestTooManyNames(t *testing.T) {
	m, store := setUp(t)
	m.maxNames = 3
	process(t, m, run(event.Request, "a", 0, 1, event.OK), run(event.Request, "b", 0, 1, event.OK))
	process(t, m,
		run(event.Request, "c", 0, 1, event.OK),
		run(event.Request, "d", 0, 7, event.Failed),
		run(event.Request, "e", 0, 2, event.OK),
		run(event.Request, "a", 0, 1, event.OK),
		run(event.Request, "e", hour, 1, event.OK), // another hour and another kind have room
		run(event.Job, "e", 0, 1, event.OK),
	)
	process(t, m, run(event.Request, "f", 0, 1, event.OK), run(event.Request, "c", 0, 1, event.OK))
	compare(t, store,
		"attempt 0 e\x1f\x1f: 1 0 1 1",
		"job 0 e: 1 0 1 1",
		"request 0 (other): 3 1 10 7",
		"request 0 a: 2 0 2 1",
		"request 0 b: 1 0 1 1",
		"request 0 c: 2 0 2 1",
		"request 1 e: 1 0 1 1",
	)
}

func TestABrokenClientDoesNotFillTheTable(t *testing.T) {
	m, store := setUp(t)
	for b := range 4 {
		var batch []event.Event
		for n := range maxNames {
			batch = append(batch, run(event.Request, fmt.Sprintf("GET /orders/%d", b*maxNames+n), 0, 1, event.OK))
		}
		process(t, m, batch...)
	}
	var rows, count int
	if err := store.QueryRow("SELECT count(*), sum(count) FROM metrics").Scan(&rows, &count); err != nil {
		t.Fatal(err)
	}
	if rows != maxNames+1 || count != 4*maxNames {
		t.Errorf("%d rows that count %d, want %d and %d", rows, count, maxNames+1, 4*maxNames)
	}
}

func TestNamesAndHours(t *testing.T) {
	m, _ := setUp(t)
	process(t, m,
		run(event.Request, "fast", -hour, 1, event.OK), // the same day, but before the range
		run(event.Request, "fast", 0, 1, event.OK), run(event.Request, "fast", 2*hour, 2, event.Failed),
		run(event.Request, "slow", hour, 50, event.OK), run(event.Request, "slow", 5*hour, 50, event.OK),
		run(event.Job, "job", 0, 99, event.OK),
	)
	from, to := noon.Add(20*time.Minute), noon.Add(3*time.Hour)
	names, err := m.Names(t.Context(), "request", from, to, ByTotal, 10)
	if want := []Named{{"slow", Numbers{Count: 1, Failed: 0, TotalMs: 50, MaxMs: 50}}, {"fast", Numbers{Count: 2, Failed: 1, TotalMs: 3, MaxMs: 2}}}; err != nil || !slices.Equal(plain(names.List), want) || names.All != 2 || names.Count != 3 || names.Failed != 1 || !names.From.Equal(noon) || names.Day {
		t.Errorf("got %+v %v, want %+v", names, err, want)
	}
	for order, want := range map[Order]string{ByTotal: "slow", BySlowest: "slow", ByCount: "fast", ByFailed: "fast"} {
		if names, err = m.Names(t.Context(), "request", from, to, order, 1); err != nil || len(names.List) != 1 || names.List[0].Name != want || names.All != 2 || names.Count != 3 {
			t.Errorf("the first by %s: got %+v %v, want %s", order, names, err, want)
		}
	}
	hours, err := m.Hours(t.Context(), "request", "fast", from, to)
	if err != nil || len(hours) != 2 || !hours[0].Began.Equal(noon) || !hours[1].Began.Equal(noon.Add(2*time.Hour)) ||
		plain([]Named{{"", hours[0].Numbers}})[0].Numbers != (Numbers{Count: 1, Failed: 0, TotalMs: 1, MaxMs: 1}) || plain([]Named{{"", hours[1].Numbers}})[0].Numbers != (Numbers{Count: 1, Failed: 1, TotalMs: 2, MaxMs: 2}) {
		t.Errorf("got %+v %v", hours, err)
	}
	if hours, err = m.Hours(t.Context(), "request", "fast", to, to); err != nil || len(hours) != 0 {
		t.Errorf("no time at all: got %+v %v", hours, err)
	}
}

func TestFirstAndLastLike(t *testing.T) {
	m, _ := setUp(t)
	if at, ok, err := m.First(t.Context(), "request"); ok || err != nil {
		t.Errorf("without numbers: %v %v", at, err)
	}
	process(t, m, run(event.Request, "a", 0, 1, event.OK), run(event.Request, "a", 2*hour, 900, event.Failed), run(event.Request, "b", 5*hour, 1, event.OK), run(event.Job, "a", 8*hour, 1, event.OK))
	if at, ok, err := m.First(t.Context(), "request"); !ok || err != nil || !at.Equal(noon) {
		t.Errorf("the first: %v %v %v", at, ok, err)
	}
	for _, test := range []struct {
		like   Like
		before time.Duration
		want   time.Duration // from noon; below 0 for none
	}{
		{Like{}, 9 * time.Hour, 5 * time.Hour}, {Like{Name: "a"}, 9 * time.Hour, 2 * time.Hour}, {Like{Name: "a"}, 2 * time.Hour, 0}, {Like{Name: "a", Failed: true}, 2 * time.Hour, -1},
		{Like{Failed: true}, 9 * time.Hour, 2 * time.Hour}, {Like{FromMs: 900}, 9 * time.Hour, 2 * time.Hour}, {Like{FromMs: 901}, 9 * time.Hour, -1}, {Like{Name: "c"}, 9 * time.Hour, -1},
	} {
		began, ended, ok, err := m.LastLike(t.Context(), "request", test.like, noon.Add(test.before))
		if err != nil || ok != (test.want >= 0) || ok && (!began.Equal(noon.Add(test.want)) || ended.Sub(began) != time.Hour) {
			t.Errorf("%+v: got %v to %v %v %v", test, began, ended, ok, err)
		}
	}
}

func TestQueriesUseAnIndex(t *testing.T) {
	_, store := setUp(t)
	const search = "SEARCH metrics USING PRIMARY KEY (kind=? AND hour>? AND hour<?)"
	for query, want := range map[string]string{
		selectRuns:     search,
		selectHours:    search,
		selectFirst:    "SEARCH metrics USING PRIMARY KEY (kind=?)",
		selectLastLike: "SEARCH metrics USING PRIMARY KEY (kind=? AND hour<?)",
		selectNextHour: "SEARCH metrics USING PRIMARY KEY (kind=? AND hour>?)",
	} {
		// The rest is the lookup of one value in state, and sorting what was found.
		got, err := db.QueryPlan(t.Context(), store, query)
		if first, rest, _ := strings.Cut(got, "\n"); err != nil || first != want || strings.Contains(rest, "metrics") || strings.Contains(rest, "SCAN state") {
			t.Errorf("%s\ngot  %s %v\nwant %s", query, got, err, want)
		}
	}
	// Sorting would write all rows of a month to a file.
	if got, err := db.QueryPlan(t.Context(), store, selectRuns); err != nil || strings.Contains(got, "B-TREE") {
		t.Errorf("got %s %v", got, err)
	}
}

func TestTooManyNamesInARange(t *testing.T) {
	m, _ := setUp(t)
	m.maxSums = 2
	process(t, m, run(event.Request, "old", 0, 1, event.Failed), run(event.Request, "older", 0, 2, event.OK), run(event.Request, "a", hour, 9, event.OK), run(event.Request, "b", hour, 8, event.OK), run(event.Request, "a", 0, 1, event.OK))
	names, err := m.Names(t.Context(), "request", noon, noon.Add(2*time.Hour), ByTotal, 10)
	want := []Named{{"a", Numbers{Count: 2, Failed: 0, TotalMs: 10, MaxMs: 9}}, {"b", Numbers{Count: 1, Failed: 0, TotalMs: 8, MaxMs: 8}}, {Rest, Numbers{Count: 2, Failed: 1, TotalMs: 3, MaxMs: 2}}}
	if err != nil || !slices.Equal(plain(names.List), want) || names.All != 3 || names.Count != 5 || names.Failed != 1 || !names.Rest {
		t.Errorf("got %+v %v, want %+v", names, err, want)
	}
}
