package trace

import (
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
)

func setUp(t *testing.T) (*Trace, *sql.DB) {
	t.Helper()
	store, err := db.Open(filepath.Join(t.TempDir(), "lens.sqlite"))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { store.Close() })
	return New(store), store
}

func process(t *testing.T, tr *Trace, batch ...event.Event) {
	t.Helper()
	tx, err := tr.db.Begin()
	if err != nil {
		t.Fatal(err)
	}
	defer tx.Rollback()
	if err := tr.Process(t.Context(), tx, batch); err != nil {
		t.Fatal(err)
	}
	if err := tx.Commit(); err != nil {
		t.Fatal(err)
	}
}

func TestStoresEveryKindButErrors(t *testing.T) {
	tr, store := setUp(t)
	examples, err := filepath.Glob("../../../protocol/valid/*.json")
	if err != nil || len(examples) == 0 {
		t.Fatalf("no examples: %v", err)
	}
	for _, path := range examples {
		t.Run(filepath.Base(path), func(t *testing.T) {
			line, err := os.ReadFile(path)
			if err != nil {
				t.Fatal(err)
			}
			want, err := event.Parse(line)
			if err != nil {
				t.Fatal(err)
			}
			if _, err := store.Exec("DELETE FROM events"); err != nil {
				t.Fatal(err)
			}
			// An error of an issue that came from this message has the same message id.
			if _, err := store.Exec("INSERT INTO events (kind, message_id, issue_id, time, data) VALUES ('occurrence', ?, 1, 1, '{}')", want.ID); err != nil {
				t.Fatal(err)
			}
			process(t, tr, want)

			data, err := tr.Get(t.Context(), want.ID)
			if want.Kind == event.Failure {
				if !errors.Is(err, ErrNotFound) {
					t.Errorf("got %s %v", data, err)
				}
				return
			}
			if err != nil {
				t.Fatal(err)
			}
			var got event.Event
			if err := json.Unmarshal(data, &got); err != nil {
				t.Fatal(err)
			}
			// Compared as JSON, because there an empty list and no list are the same.
			if got, want := mustJSON(t, got), mustJSON(t, want); got != want {
				t.Errorf("got\n%s\nwant\n%s", got, want)
			}
		})
	}
}

func mustJSON(t *testing.T, e event.Event) string {
	t.Helper()
	data, err := json.Marshal(e)
	if err != nil {
		t.Fatal(err)
	}
	return string(data)
}

func TestDeleteOld(t *testing.T) {
	tr, store := setUp(t)
	limit := time.UnixMilli(1_800_000_000_000)
	const old, kept = 2*deleteAtOnce + 1, 8
	var batch []event.Event
	for i := range old + kept {
		at := limit.UnixMilli() - 1
		if i >= old {
			at = limit.UnixMilli()
		}
		kind := []event.Kind{event.Request, event.Job, event.Command, event.Cron}[i%4]
		batch = append(batch, event.Event{ID: fmt.Sprintf("%032x", i), Kind: kind, Time: at})
	}
	process(t, tr, batch...)
	if _, err := store.Exec("INSERT INTO events (kind, message_id, issue_id, time, data) VALUES ('occurrence', 'a', 1, 1, '{}')"); err != nil {
		t.Fatal(err)
	}
	for step, want := range []bool{true, true, true, false} {
		if some, err := tr.DeleteOld(t.Context(), limit); err != nil || some != want {
			t.Errorf("step %d: got %v %v", step, some, err)
		}
	}
	var left int
	if err := store.QueryRow("SELECT count(*) FROM events").Scan(&left); err != nil || left != kept+1 {
		t.Errorf("%d rows left %v, want %d", left, err, kept+1)
	}
	if _, err := tr.Get(t.Context(), batch[old].ID); err != nil {
		t.Error(err)
	}
}

func TestByTrace(t *testing.T) {
	tr, store := setUp(t)
	process(t, tr,
		event.Event{ID: "job", Kind: event.Job, Time: 3, Trace: "t1"},
		event.Event{ID: "other", Kind: event.Request, Time: 1, Trace: "t2"},
		event.Event{ID: "none", Kind: event.Request, Time: 1},
		event.Event{ID: "request", Kind: event.Request, Time: 2, Trace: "t1"},
	)
	if _, err := store.Exec("INSERT INTO events (kind, message_id, trace, issue_id, time, data) VALUES ('occurrence', 'request', 't1', 1, 2, '{}')"); err != nil {
		t.Fatal(err)
	}
	for _, test := range []struct {
		trace string
		limit int
		want  string
	}{{"t1", 10, "request job"}, {"t1", 1, "request"}, {"t3", 10, ""}, {"", 10, ""}} {
		messages, err := tr.ByTrace(t.Context(), test.trace, time.UnixMilli(0), test.limit)
		if err != nil {
			t.Fatal(err)
		}
		var ids []string
		for _, data := range messages {
			var e event.Event
			if err := json.Unmarshal(data, &e); err != nil {
				t.Fatal(err)
			}
			ids = append(ids, e.ID)
		}
		if got := strings.Join(ids, " "); got != test.want {
			t.Errorf("trace %q, limit %d: got %q, want %q", test.trace, test.limit, got, test.want)
		}
	}
}

func TestBefore(t *testing.T) {
	tr, _ := setUp(t)
	long := event.Event{ID: "long", Kind: event.Request, Time: 2, Trace: "t1", Outcome: event.Failed, Errors: []event.Error{{Class: "E"}},
		Queries: []event.Query{{SQL: "select 1", N: 1}}, Timeline: []event.Step{{Type: "log"}}, Input: []byte(`{"a":1}`)}
	process(t, tr, long, event.Event{ID: "first", Kind: event.Request, Time: 1, Trace: "t1"}, event.Event{ID: "after", Kind: event.Job, Time: 4, Trace: "t1"},
		event.Event{ID: "same", Kind: event.Job, Time: 3, Trace: "t1"}, event.Event{ID: "other", Kind: event.Job, Time: 3, Trace: "t2"})
	found, err := tr.Before(t.Context(), "t1", time.UnixMilli(3), 2)
	if err != nil || len(found) != 2 || !strings.Contains(string(found[0]), `"same"`) || !strings.Contains(string(found[1]), `"long"`) {
		t.Fatalf("got %s %v", found, err)
	}
	near, err := tr.ByTrace(t.Context(), "t1", time.UnixMilli(2), 1)
	if err != nil || len(near) != 1 {
		t.Fatalf("got %s %v", near, err)
	}
	for _, data := range [][]byte{found[1], near[0]} {
		var e event.Event
		if err := json.Unmarshal(data, &e); err != nil || e.Queries != nil || e.Timeline != nil || e.Input != nil || len(e.Errors) != 1 || e.Outcome != event.Failed {
			t.Errorf("got %+v %v", e, err)
		}
	}
}

func TestLast(t *testing.T) {
	tr, _ := setUp(t)
	if at, ok, err := tr.Last(t.Context()); ok || err != nil {
		t.Errorf("without messages: %v %v", at, err)
	}
	process(t, tr, event.Event{ID: "a", Kind: event.Job, Time: 3000}, event.Event{ID: "b", Kind: event.Request, Time: 2000}, event.Event{ID: "c", Kind: event.Failure, Time: 4000})
	if at, ok, err := tr.Last(t.Context()); !ok || err != nil || at.UnixMilli() != 3000 {
		t.Errorf("got %v %v %v", at, ok, err)
	}
}

func TestQueriesUseAnIndex(t *testing.T) {
	_, store := setUp(t)
	for query, want := range map[string]string{
		selectByID:    "SEARCH events USING INDEX events_message (message_id=?)",
		selectByTrace: "SEARCH events USING INTEGER PRIMARY KEY (rowid=?)\nLIST SUBQUERY 1\nSEARCH events USING INDEX events_trace (trace=?)\nUSE TEMP B-TREE FOR ORDER BY\nUSE TEMP B-TREE FOR ORDER BY",
		selectBefore:  "SEARCH events USING INTEGER PRIMARY KEY (rowid=?)\nLIST SUBQUERY 1\nSEARCH events USING INDEX events_trace (trace=?)\nUSE TEMP B-TREE FOR ORDER BY\nUSE TEMP B-TREE FOR ORDER BY",
		selectOldest:  "SEARCH events USING COVERING INDEX events_age (kind=?)",
		// In the order of the index, so it can stop at any row.
		selectNewest:    "SEARCH events USING INDEX events_age (kind=? AND time>? AND time<?)",
		selectSummaries: "SEARCH events USING INTEGER PRIMARY KEY (rowid=?)\nLIST SUBQUERY 2\nSCAN json_each VIRTUAL TABLE INDEX 1:\nCORRELATED SCALAR SUBQUERY 1\nSCAN json_each VIRTUAL TABLE INDEX 3:\nUSE TEMP B-TREE FOR ORDER BY",
		selectLast:      "SEARCH 4-ROW VALUES CLAUSE\nCORRELATED SCALAR SUBQUERY 1\nSEARCH events USING COVERING INDEX events_age (kind=?)",
	} {
		if got, err := db.QueryPlan(t.Context(), store, query); err != nil || got != want {
			t.Errorf("%s\ngot  %s %v\nwant %s", query, got, err, want)
		}
	}
}

// Each kind is read from the index in order of time, and only as far as needed.
func TestDeletingUsesAnIndex(t *testing.T) {
	_, store := setUp(t)
	got, err := db.QueryPlan(t.Context(), store, deleteOldest)
	if n := strings.Count(got, "SEARCH events USING COVERING INDEX events_age (kind=? AND time<?)"); err != nil || n != 4 || strings.Contains(got, "B-TREE") || strings.Contains(got, "SCAN events") {
		t.Errorf("got %s %v", got, err)
	}
}

// Whatever the kind and the order in which they came.
func TestDeletesTheOldestFirst(t *testing.T) {
	tr, store := setUp(t)
	kinds := []event.Kind{event.Cron, event.Request, event.Command, event.Job}
	const count = 3 * deleteAtOnce
	var batch []event.Event
	for i := range count {
		at := int64((i*7)%count + 1) // every number once
		batch = append(batch, event.Event{ID: fmt.Sprintf("%032x", i), Kind: kinds[i%4], Time: at})
	}
	process(t, tr, batch...)
	for step := range 2 {
		if some, err := tr.DeleteOld(t.Context(), time.UnixMilli(count+1)); !some || err != nil {
			t.Fatal(some, err)
		}
		var oldest, left int
		want := (step+1)*deleteAtOnce + 1
		if err := store.QueryRow("SELECT min(time), count(*) FROM events").Scan(&oldest, &left); err != nil || oldest != want || left != count-want+1 {
			t.Errorf("step %d: the oldest of %d is %d %v, want %d", step, left, oldest, err, want)
		}
	}
}

// ids are those of the messages that were found, the newest first.
func (f Found) ids() string {
	var ids []string
	for _, one := range f.List {
		ids = append(ids, one.MessageID)
	}
	return strings.Join(ids, " ")
}

func TestNewest(t *testing.T) {
	tr, _ := setUp(t)
	full := event.Event{ID: "full", Kind: event.Request, Time: 50, Name: "GET /a", Path: "/a", Outcome: event.Failed, Status: 500, Ms: 84.5, User: "42", DetailsDropped: true,
		Errors: []event.Error{{Class: "E"}, {Class: "F"}}, Queries: []event.Query{{SQL: "select 1", N: 15}, {SQL: "select 2", N: 2}}}
	process(t, tr, full,
		event.Event{ID: "late", Kind: event.Request, Time: 10, Name: "GET /a", Outcome: event.OK, Status: 200, Ms: 1000},
		event.Event{ID: "first", Kind: event.Request, Time: 20, Name: "GET /b", Outcome: event.OK, Status: 200},
		event.Event{ID: "second", Kind: event.Request, Time: 20, Name: "GET /a", Outcome: event.Failed, Status: 503, Ms: 2000},
		event.Event{ID: "job", Kind: event.Job, Time: 60, Name: "GET /a", Outcome: event.OK})

	for name, test := range map[string]struct {
		search Search
		want   string
	}{
		"all":                {Search{}, "full second first late"},
		"one name":           {Search{Name: "GET /a"}, "full second late"},
		"failed":             {Search{Failed: true}, "full second"},
		"slow":               {Search{FromMs: 1000}, "second late"},
		"since":              {Search{Since: time.UnixMilli(20)}, "full second first"},
		"all three":          {Search{Name: "GET /a", Failed: true, FromMs: 1000}, "second"},
		"after one":          {Search{After: Position{time.UnixMilli(20), 4}}, "first late"}, // the same millisecond
		"another name":       {Search{Name: "GET /"}, ""},
		"words":              {Search{Words: db.NewWords("/A get")}, "full second late"},
		"a path and a user":  {Search{Words: db.NewWords("42 /a")}, "full"},
		"words and failed":   {Search{Words: db.NewWords("get"), Failed: true}, "full second"},
		"no result or error": {Search{Words: db.NewWords("failed")}, ""},
		"as many as it asks": {Search{Limit: 4}, "full second first late"},
	} {
		test.search.Kind, test.search.Within = event.Request, time.Hour
		if test.search.Limit == 0 {
			test.search.Limit = 10
		}
		f, err := tr.Newest(t.Context(), test.search)
		if err != nil || f.ids() != test.want || f.Cut || f.Older != (Position{}) {
			t.Errorf("%s: got %s, %+v %v, want %s", name, f.ids(), f, err, test.want)
		}
	}

	f, err := tr.Newest(t.Context(), Search{Kind: event.Request, Limit: 1, Within: time.Hour})
	want := Summary{Position: Position{time.UnixMilli(50), 1}, MessageID: "full", Name: "GET /a", Path: "/a", Outcome: event.Failed, Status: 500, Ms: 84.5, User: "42", Queries: 17, Errors: 2, DetailsDropped: true}
	if err != nil || len(f.List) != 1 || f.List[0] != want || f.Older != want.Position || f.Cut {
		t.Errorf("got %+v %v, want %+v", f, err, want)
	}
}

func TestSlowest(t *testing.T) {
	tr, _ := setUp(t)
	for i, ms := range []float64{5, 90, 7, 90, 1, 30} {
		process(t, tr, event.Event{ID: fmt.Sprint(i), Kind: event.Request, Time: int64(i + 1), Name: "GET /a", Outcome: event.OK, Ms: ms})
	}
	for name, test := range map[string]struct {
		search Search
		looks  int
		want   string
		cut    bool
	}{
		"the newer of two equal ones first": {Search{Limit: 3}, 100, "3 1 5", false},
		"fewer than it may return":          {Search{Limit: 10, Since: time.UnixMilli(5)}, 100, "5 4", false},
		"it says when it did not see all":   {Search{Limit: 1}, 2, "5", true},
		"and goes on":                       {Search{Limit: 1, After: Position{time.UnixMilli(5), 5}}, 2, "3", true},
	} {
		tr.maxLooked = test.looks
		test.search.Kind, test.search.Within = event.Request, time.Hour
		f, err := tr.Slowest(t.Context(), test.search)
		if err != nil || f.ids() != test.want || f.Cut != test.cut || f.Cut != (f.Older != Position{}) {
			t.Errorf("%s: got %s, %+v %v, want %s", name, f.ids(), f, err, test.want)
		}
	}
}

// Going on from each place gives every message once, whatever the limits are.
func TestNewestStopsAndGoesOn(t *testing.T) {
	tr, _ := setUp(t)
	tr.maxLooked = 7
	var batch []event.Event
	var want []string
	for i := range 40 {
		e := event.Event{ID: fmt.Sprint(i), Kind: event.Request, Time: int64(1000 - i/3), Name: "often", Outcome: event.OK}
		if i%10 == 9 {
			e.Name = "rare"
			want = append(want, e.ID)
		}
		batch = append(batch, e)
	}
	slices.Reverse(batch) // the one with the highest id is then the newest of its millisecond
	process(t, tr, batch...)
	var got []string
	parts, after := 0, Position{}
	for {
		f, err := tr.Newest(t.Context(), Search{Kind: event.Request, Name: "rare", After: after, Limit: 2, Within: time.Hour})
		if err != nil || f.Looked > 7 || f.Cut != (f.Older != (Position{})) {
			t.Fatalf("got %+v %v", f, err)
		}
		if f.ids() != "" {
			got = append(got, strings.Fields(f.ids())...)
		}
		parts++
		if after = f.Older; after == (Position{}) {
			break
		}
	}
	if !slices.Equal(got, want) || parts != 6 {
		t.Errorf("%d parts: got %v, want %v", parts, got, want)
	}
}

// With very large messages the time ends a search. It still gets one message further each time.
func TestNewestStopsAfterSomeTime(t *testing.T) {
	tr, _ := setUp(t)
	process(t, tr, event.Event{ID: "old", Kind: event.Request, Time: 1}, event.Event{ID: "new", Kind: event.Request, Time: 2})
	f, err := tr.Newest(t.Context(), Search{Kind: event.Request, Limit: 10})
	if err != nil || f.ids() != "new" || !f.Cut || f.Looked != 1 {
		t.Errorf("got %+v %v", f, err)
	}
	if f, err = tr.Newest(t.Context(), Search{Kind: event.Request, Limit: 10, After: f.Older}); err != nil || f.ids() != "old" || f.Cut {
		t.Errorf("going on: got %+v %v", f, err)
	}
}

func TestOldest(t *testing.T) {
	tr, _ := setUp(t)
	if at, ok, err := tr.Oldest(t.Context(), event.Request); ok || err != nil {
		t.Errorf("without messages: %v %v", at, err)
	}
	process(t, tr, event.Event{ID: "a", Kind: event.Request, Time: 3000}, event.Event{ID: "b", Kind: event.Request, Time: 2000}, event.Event{ID: "c", Kind: event.Job, Time: 1000})
	if at, ok, err := tr.Oldest(t.Context(), event.Request); !ok || err != nil || at.UnixMilli() != 2000 {
		t.Errorf("got %v %v %v", at, ok, err)
	}
}
