package issue

import (
	"database/sql"
	"errors"
	"fmt"
	"path/filepath"
	"reflect"
	"slices"
	"strings"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
)

const start = 1_800_000_000_000

func setUp(t *testing.T) (*Issues, *sql.DB) {
	t.Helper()
	store, err := db.Open(filepath.Join(t.TempDir(), "lens.sqlite"))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { store.Close() })
	return New(store), store
}

func process(t *testing.T, i *Issues, batch ...event.Event) {
	t.Helper()
	tx, err := i.db.Begin()
	if err != nil {
		t.Fatal(err)
	}
	defer tx.Rollback()
	if err := i.Process(t.Context(), tx, batch); err != nil {
		t.Fatal(err)
	}
	if err := tx.Commit(); err != nil {
		t.Fatal(err)
	}
}

// failure is an error of one cause, at a number of milliseconds after start.
func failure(at int64, message string) event.Event {
	frame := event.Frame{File: "src/a.x", Line: int(at) + 1, Function: "a", InApp: true}
	return event.Event{ID: fmt.Sprintf("%032x", at), Kind: event.Failure, Time: start + at,
		Errors: []event.Error{{Class: "Failure", Message: message, Frames: frames{frame}}}}
}

func only(t *testing.T, i *Issues, status Status) Issue {
	t.Helper()
	list, err := i.List(t.Context(), status, 10)
	if err != nil || len(list) != 1 {
		t.Fatalf("%d %s issues %v, want 1", len(list), status, err)
	}
	one, err := i.Get(t.Context(), list[0].ID)
	if err != nil || one != list[0] {
		t.Fatalf("got %+v %v, the list has %+v", one, err, list[0])
	}
	return one
}

func occurrences(t *testing.T, i *Issues, id int64) []Occurrence {
	t.Helper()
	list, err := i.Occurrences(t.Context(), id)
	if err != nil {
		t.Fatal(err)
	}
	return list
}

func TestAnOccurrenceHasWhatItsPageShows(t *testing.T) {
	i, _ := setUp(t)
	app := event.App{Release: "1.4", Environment: "production", SDK: event.SDK{Name: "s", Version: "1"}}
	card := event.Error{Class: "Declined", Message: "no", Frames: frames{{File: "src/pay.x", Line: 8, Column: 2, Function: "pay", InApp: true}, {File: "lib/a.x"}}}
	stock := event.Error{Class: "Empty", Message: "no stock"}
	request := event.Event{ID: "a1", Kind: event.Request, Time: start, Trace: "f1", App: app, Name: "GET /orders/{id}", Path: "/orders/7",
		User: "42", Errors: []event.Error{card, stock}}
	browser := event.Event{ID: "a2", Kind: event.Failure, Time: start + 1, App: app, Errors: []event.Error{card}}
	process(t, i, request, event.Event{ID: "a3", Kind: event.Request, Time: start}, browser)

	list, err := i.List(t.Context(), Open, 10)
	if err != nil || len(list) != 2 {
		t.Fatalf("got %+v %v", list, err)
	}
	if got := list[0]; got.Class != "Declined" || got.Count != 2 || got.Place != "src/pay.x:8" {
		t.Errorf("got %+v", got)
	}
	if got := list[1]; got.Class != "Empty" || got.Count != 1 || got.Place != "" {
		t.Errorf("got %+v", got)
	}
	want := []Occurrence{
		{MessageID: "a2", Time: time.UnixMilli(start + 1), Kind: event.Failure, App: app, Error: card},
		{MessageID: "a1", Trace: "f1", Time: time.UnixMilli(start), Kind: event.Request, Name: "GET /orders/{id}", Path: "/orders/7", User: "42", App: app, Error: card},
	}
	if got := occurrences(t, i, list[0].ID); !reflect.DeepEqual(got, want) {
		t.Errorf("got\n%+v\nwant\n%+v", got, want)
	}
}

func TestOneMessageWithTheSameErrorTwice(t *testing.T) {
	i, _ := setUp(t)
	e := failure(1, "first")
	e.Errors = append(e.Errors, failure(1, "second").Errors...)
	process(t, i, e)
	got := only(t, i, Open)
	if got.Count != 2 || got.Message != "second" || len(occurrences(t, i, got.ID)) != 2 {
		t.Errorf("got %+v", got)
	}
}

// The same messages in any order, in one batch or in several, give the same issue.
func TestLateMessages(t *testing.T) {
	for _, order := range [][]int64{{1, 2, 3}, {3, 2, 1}, {2, 3, 1}, {3, 1, 2}} {
		for _, together := range []bool{true, false} {
			i, _ := setUp(t)
			var batch []event.Event
			for _, at := range order {
				batch = append(batch, failure(at, fmt.Sprint("text ", at)))
			}
			if together {
				process(t, i, batch...)
			} else {
				for _, e := range batch {
					process(t, i, e)
				}
			}
			got := only(t, i, Open)
			want := Issue{ID: got.ID, Class: "Failure", Message: "text 3", Place: "src/a.x:4", Status: Open, Count: 3,
				FirstSeen: time.UnixMilli(start + 1), LastSeen: time.UnixMilli(start + 3)}
			if got != want {
				t.Errorf("%v, together %v: got %+v", order, together, got)
			}
		}
	}
}

func TestResolvedIssueThatHappensAgain(t *testing.T) {
	const resolved = 100
	for name, test := range map[string]struct {
		times []int64
		opens bool
	}{
		"began before, arrives late":   {[]int64{50}, false},
		"began in the same moment":     {[]int64{resolved}, false},
		"began after":                  {[]int64{resolved + 1}, true},
		"one before and one after":     {[]int64{resolved + 1, 50}, true},
		"after an older one came late": {[]int64{50, resolved + 9}, true},
	} {
		for _, together := range []bool{true, false} {
			i, _ := setUp(t)
			process(t, i, failure(1, ""))
			id := only(t, i, Open).ID
			if err := i.Resolve(t.Context(), id, time.UnixMilli(start+resolved)); err != nil {
				t.Fatal(err)
			}
			var batch []event.Event
			for _, at := range test.times {
				batch = append(batch, failure(at, ""))
				if !together {
					process(t, i, batch[len(batch)-1])
				}
			}
			if together {
				process(t, i, batch...)
			}
			want := Resolved
			if test.opens {
				want = Open
			}
			got := only(t, i, want)
			if got.Regressed != test.opens || got.Count != int64(1+len(test.times)) {
				t.Errorf("%s, together %v: got %+v", name, together, got)
			}
		}
	}
}

func TestResolve(t *testing.T) {
	i, _ := setUp(t)
	if err := i.Resolve(t.Context(), 7, time.UnixMilli(start)); !errors.Is(err, ErrNotFound) {
		t.Errorf("got %v", err)
	}
	if _, err := i.Get(t.Context(), 7); !errors.Is(err, ErrNotFound) {
		t.Errorf("got %v", err)
	}
	// Each time it comes back is a regression, and resolving it takes the mark away.
	process(t, i, failure(1, ""))
	id := only(t, i, Open).ID
	for _, at := range []int64{10, 20} {
		if err := i.Resolve(t.Context(), id, time.UnixMilli(start+at)); err != nil {
			t.Fatal(err)
		}
		if got := only(t, i, Resolved); got.Regressed {
			t.Errorf("got %+v", got)
		}
		process(t, i, failure(at+1, ""), failure(at+2, ""))
		if got := only(t, i, Open); !got.Regressed {
			t.Errorf("got %+v", got)
		}
	}
	// More of the same does not change it.
	process(t, i, failure(30, ""))
	if got := only(t, i, Open); !got.Regressed || got.Count != 6 {
		t.Errorf("got %+v", got)
	}
}

// The newest by time are kept, whatever order they come in, and other rows are left alone.
func TestKeepsTheNewestOccurrences(t *testing.T) {
	i, store := setUp(t)
	if _, err := store.Exec("INSERT INTO events (kind, message_id, time, data) VALUES ('request', 'r', 1, '{}')"); err != nil {
		t.Fatal(err)
	}
	other := failure(1, "")
	other.Errors[0].Class = "Other"
	process(t, i, other)
	const count = 3*keepOccurrences + 7
	var batch []event.Event
	for n := range int64(count) {
		batch = append(batch, failure(n*37%count, "")) // each number once, mixed
	}
	process(t, i, batch[:keepOccurrences+20]...)
	for _, e := range batch[keepOccurrences+20:] {
		process(t, i, e)
	}

	list, err := i.List(t.Context(), Open, 10)
	if err != nil || len(list) != 2 {
		t.Fatalf("got %+v %v", list, err)
	}
	if list[0].Count != count {
		t.Errorf("counted %d, want %d", list[0].Count, count)
	}
	var got, want []int64
	for _, o := range occurrences(t, i, list[0].ID) {
		got = append(got, o.Time.UnixMilli()-start)
	}
	for n := range int64(keepOccurrences) {
		want = append(want, count-1-n)
	}
	if !slices.Equal(got, want) {
		t.Errorf("got %v, want %v", got, want)
	}
	var rows int
	if err := store.QueryRow("SELECT count(*) FROM events").Scan(&rows); err != nil || rows != keepOccurrences+2 {
		t.Errorf("%d rows %v, want %d", rows, err, keepOccurrences+2)
	}
}

func TestQueriesUseAnIndex(t *testing.T) {
	_, store := setUp(t)
	for query, want := range map[string]string{
		selectIssue:       "SEARCH issues USING INTEGER PRIMARY KEY (rowid=?)",
		selectIssues:      "SEARCH issues USING INDEX issues_status (status=?)",
		selectOccurrences: "SEARCH events USING INDEX events_issue (issue_id=?)",
		deleteOld:         "SEARCH events USING INTEGER PRIMARY KEY (rowid=?) | LIST SUBQUERY 1 | SEARCH events USING COVERING INDEX events_issue (issue_id=?)",
	} {
		if got := plan(t, store, query); got != want {
			t.Errorf("%s\ngot  %s\nwant %s", query, got, want)
		}
	}
}

// plan is how SQLite says it will run a query. SCAN means that it reads all rows.
func plan(t *testing.T, store *sql.DB, query string) string {
	t.Helper()
	rows, err := store.Query("EXPLAIN QUERY PLAN "+query, make([]any, strings.Count(query, "?"))...)
	if err != nil {
		t.Fatalf("%s: %v", query, err)
	}
	defer rows.Close()
	var steps []string
	for rows.Next() {
		var id, parent, unused int
		var step string
		if err := rows.Scan(&id, &parent, &unused, &step); err != nil {
			t.Fatal(err)
		}
		steps = append(steps, step)
	}
	return strings.Join(steps, " | ")
}
