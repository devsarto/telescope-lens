package issue

import (
	"context"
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
	return New(store, nil), store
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
	list, err := i.List(t.Context(), status, Position{}, 10)
	if err != nil || len(list) != 1 {
		t.Fatalf("%d %s issues %v, want 1", len(list), status, err)
	}
	one, err := i.Get(t.Context(), list[0].ID)
	if err != nil || !reflect.DeepEqual(one, list[0]) {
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

	list, err := i.List(t.Context(), Open, Position{}, 10)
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
		{ID: 2, IssueID: 1, MessageID: "a2", Time: time.UnixMilli(start + 1), Kind: event.Failure, App: app, Errors: []event.Error{card}},
		{ID: 1, IssueID: 1, MessageID: "a1", Trace: "f1", Time: time.UnixMilli(start), Kind: event.Request, Name: "GET /orders/{id}", Path: "/orders/7", User: "42", App: app, Errors: []event.Error{card}},
	}
	if got := occurrences(t, i, list[0].ID); !reflect.DeepEqual(got, want) {
		t.Errorf("got\n%+v\nwant\n%+v", got, want)
	}
}

func TestOneMessageWithTheSameErrorTwice(t *testing.T) {
	i, _ := setUp(t)
	e := failure(1, "try 1")
	e.Errors = append(e.Errors, failure(1, "try 2").Errors...)
	process(t, i, e)
	got := only(t, i, Open)
	if got.Count != 2 || got.Message != "try 2" || len(occurrences(t, i, got.ID)) != 2 {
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
				FirstSeen: time.UnixMilli(start + 1), LastSeen: time.UnixMilli(start + 3), Level: "error", Source: event.Failure, activity: []Entry{}}
			if !reflect.DeepEqual(got, want) {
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
			if err := i.Resolve(t.Context(), id, "", false, time.UnixMilli(start+resolved)); err != nil {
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
	if err := i.Resolve(t.Context(), 7, "", false, time.UnixMilli(start)); !errors.Is(err, ErrNotFound) {
		t.Errorf("got %v", err)
	}
	if _, err := i.Get(t.Context(), 7); !errors.Is(err, ErrNotFound) {
		t.Errorf("got %v", err)
	}
	// Each time it comes back is a regression. Resolving it does not take that away: a person can open it again.
	process(t, i, failure(1, ""))
	id := only(t, i, Open).ID
	for n, at := range []int64{10, 20} {
		if err := i.Resolve(t.Context(), id, "", false, time.UnixMilli(start+at)); err != nil {
			t.Fatal(err)
		}
		if got := only(t, i, Resolved); got.Regressed != (n > 0) {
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

	list, err := i.List(t.Context(), Open, Position{}, 10)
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

// A batch can have more than are kept, and not all issues in it have as many.
func TestKeepsEnoughOfOneBatch(t *testing.T) {
	i, _ := setUp(t)
	for _, count := range []int64{keepOccurrences - 1, keepOccurrences, keepOccurrences + 5} {
		var batch []event.Event
		for n := range count {
			e := failure(n, "")
			e.Errors[0].Class = fmt.Sprint("Failure ", count)
			batch = append(batch, e)
		}
		process(t, i, batch...)
		list, err := i.List(t.Context(), Open, Position{}, 10)
		if err != nil {
			t.Fatal(err)
		}
		for _, one := range list {
			if one.Class != fmt.Sprint("Failure ", count) {
				continue
			}
			got := occurrences(t, i, one.ID)
			if want := min(count, keepOccurrences); int64(len(got)) != want || one.Count != count {
				t.Errorf("%d in the batch: %d kept, want %d; %+v", count, len(got), want, one)
			}
		}
	}
}

// Of two in the same millisecond, the one that was stored last is the newest.
func TestSameMoment(t *testing.T) {
	i, _ := setUp(t)
	for _, line := range []int{5, 6} {
		e := failure(1, fmt.Sprintf("line \"%d\"", line))
		e.Errors[0].Frames[0].Line = line
		process(t, i, e)
	}
	got := only(t, i, Open)
	if got.Message != `line "6"` || got.Place != "src/a.x:6" || got.Count != 2 {
		t.Errorf("got %+v", got)
	}
}

func TestAnErrorAndWhatLedToIt(t *testing.T) {
	i, _ := setUp(t)
	named := func(class string, cause bool) event.Error { return event.Error{Class: class, Cause: cause} }
	place := func(n int) *int { return &n }
	e := event.Event{ID: "a", Kind: event.Failure, Time: start,
		Errors:  []event.Error{named("A", false), named("B", false), named("B1", true), named("B2", true), named("C", false)},
		Queries: []event.Query{{SQL: "select 1", N: 1}},
		Timeline: []event.Step{{Type: "click", Text: "Pay"}, {Type: event.StepQuery, Ref: place(0)}, {Type: event.StepError, Ref: place(0)},
			{Type: event.StepError, Ref: place(3)}, {Type: event.StepError, Ref: place(4)}},
	}
	process(t, i, e)
	list, err := i.List(t.Context(), Open, Position{}, 10)
	if err != nil || len(list) != 3 {
		t.Fatalf("got %+v %v", list, err)
	}
	for _, one := range list {
		if one.Class != "B" {
			continue
		}
		want := []Occurrence{{ID: one.ID, IssueID: one.ID, MessageID: "a", Time: time.UnixMilli(start), Kind: event.Failure, Errors: e.Errors[1:4], Queries: e.Queries,
			Timeline: []event.Step{{Type: "click", Text: "Pay"}, {Type: event.StepQuery, Ref: place(0)}, {Type: event.StepError, Ref: place(2)}}}}
		if got := occurrences(t, i, one.ID); !reflect.DeepEqual(got, want) {
			t.Errorf("got\n%+v\nwant\n%+v", got, want)
		}
	}
	if *e.Timeline[3].Ref != 3 {
		t.Error("the message itself was changed")
	}

	// The whole message of a request is kept by trace, so its timeline is not stored twice.
	e.Kind, e.Errors = event.Request, []event.Error{named("D", false)}
	process(t, i, e)
	list, err = i.List(t.Context(), Open, Position{}, 10)
	if err != nil || len(list) != 4 {
		t.Fatalf("got %+v %v", list, err)
	}
	for _, one := range list {
		if got := occurrences(t, i, one.ID)[0]; one.Class == "D" && (got.Timeline != nil || got.Queries != nil) {
			t.Errorf("got %+v", got)
		}
	}
}

// Slugs cannot be told from other words. They must not make an issue each, and none may be lost.
func TestOneFunctionHasALimitedNumberOfIssues(t *testing.T) {
	for _, size := range []int{1, 300} {
		i, store := setUp(t)
		letters := strings.NewReplacer("0", "a", "1", "b", "2", "c", "3", "d", "4", "e", "5", "f", "6", "g", "7", "h", "8", "i", "9", "j")
		const slugs = 1000
		var batch []event.Event
		for n := range int64(slugs) {
			batch = append(batch, failure(n, "no page "+letters.Replace(fmt.Sprintf("p%03d", n))))
		}
		for part := range slices.Chunk(batch, size) {
			process(t, i, part...)
		}
		other := failure(1, "no page at all")
		other.Errors[0].Frames[0].Function = "b"
		process(t, i, other, failure(slugs, "no page paaa")) // another function has room, and a known message its issue

		var issues, count int
		if err := store.QueryRow("SELECT count(*), sum(count) FROM issues").Scan(&issues, &count); err != nil {
			t.Fatal(err)
		}
		if issues != maxAtSpot+2 || count != slugs+2 {
			t.Errorf("batches of %d: %d issues that count %d, want %d and %d", size, issues, count, maxAtSpot+2, slugs+2)
		}
		list, err := i.List(t.Context(), Open, Position{}, 2)
		if err != nil || list[0].Message != "no page paaa" || list[0].Count != 2 || list[1].Count != slugs-maxAtSpot || list[1].Message != "no page pjjj" || !list[1].Mixed || list[0].Mixed {
			t.Errorf("batches of %d: got %+v %v", size, list, err)
		}
		if got := occurrences(t, i, list[1].ID); len(got) != keepOccurrences {
			t.Errorf("batches of %d: %d occurrences of the rest", size, len(got))
		}
	}
}

// What arrives after a mixed issue was resolved can be another error, so it is open again but not regressed.
func TestResolvedMixedIssue(t *testing.T) {
	i, _ := setUp(t)
	page := func(at int64, n int) event.Event { return failure(at, "no page "+string(rune('a'+n))) }
	for n := range maxAtSpot + 1 {
		process(t, i, page(1, n))
	}
	list, err := i.List(t.Context(), Open, Position{}, 100)
	if err != nil || len(list) != maxAtSpot+1 {
		t.Fatalf("%d issues %v", len(list), err)
	}
	for _, one := range list {
		if err := i.Resolve(t.Context(), one.ID, "", false, time.UnixMilli(start+10)); err != nil {
			t.Fatal(err)
		}
	}
	process(t, i, page(20, maxAtSpot+1))
	if got := only(t, i, Open); !got.Mixed || got.Regressed || got.Count != 2 {
		t.Errorf("got %+v", got)
	}
}

func TestDeleteOld(t *testing.T) {
	i, store := setUp(t)
	if _, err := store.Exec("INSERT INTO events (kind, message_id, time, data) VALUES ('request', 'r', 1, '{}')"); err != nil {
		t.Fatal(err)
	}
	// Three issues: all old, some old, and all old in the same millisecond.
	for class, times := range map[string][]int64{"all": {1, 2, 3}, "some": {4, 5, 100, 101}, "same": {7, 7, 7}} {
		for _, at := range times {
			e := failure(at, "")
			e.Errors[0].Class = class
			process(t, i, e)
		}
	}
	for step, want := range []bool{true, false} {
		if some, err := i.DeleteOld(t.Context(), time.UnixMilli(start+100)); err != nil || some != want {
			t.Errorf("step %d: got %v %v", step, some, err)
		}
	}
	list, err := i.List(t.Context(), Open, Position{}, 10)
	if err != nil {
		t.Fatal(err)
	}
	left := map[string][]int64{}
	for _, one := range list {
		for _, o := range occurrences(t, i, one.ID) {
			left[one.Class] = append(left[one.Class], o.Time.UnixMilli()-start)
		}
	}
	if want := map[string][]int64{"all": {3}, "some": {101, 100}, "same": {7}}; !reflect.DeepEqual(left, want) {
		t.Errorf("left %v, want %v", left, want)
	}
	var requests int
	if err := store.QueryRow("SELECT count(*) FROM events WHERE kind = 'request'").Scan(&requests); err != nil || requests != 1 {
		t.Errorf("%d requests %v", requests, err)
	}
}

// Many issues of the same millisecond, and one that happens again between two pages.
func TestListGoesOnWhereItWas(t *testing.T) {
	i, _ := setUp(t)
	for n := range 23 {
		e := failure(int64(n/5), "")
		e.Errors[0].Class = fmt.Sprint(n)
		process(t, i, e)
	}
	var got []string
	after := Position{}
	for {
		list, err := i.List(t.Context(), Open, after, 4)
		if err != nil {
			t.Fatal(err)
		}
		if len(list) == 0 {
			break
		}
		for _, one := range list {
			got = append(got, one.Class)
		}
		after = list[len(list)-1].Position()
		if len(got) == 4 {
			again := failure(100, "")
			again.Errors[0].Class = "22"
			process(t, i, again)
		}
	}
	var want []string
	for n := 22; n >= 0; n-- {
		want = append(want, fmt.Sprint(n))
	}
	if !slices.Equal(got, want) {
		t.Errorf("got %v", got)
	}
}

func TestReadOneOccurrence(t *testing.T) {
	i, _ := setUp(t)
	traced := func(at int64, class, trace string) event.Event {
		e := failure(at, "")
		e.Errors[0].Class, e.Trace, e.DetailsDropped = class, trace, true
		return e
	}
	process(t, i, traced(1, "A", "f1"), traced(3, "A", "f2"), traced(2, "B", "f1"))
	list, err := i.List(t.Context(), Open, Position{}, 10)
	if err != nil || len(list) != 2 {
		t.Fatalf("got %+v %v", list, err)
	}
	a, b := list[0].ID, list[1].ID
	kept, err := i.Kept(t.Context(), a)
	if err != nil || len(kept) != 2 {
		t.Fatalf("kept %v %v", kept, err)
	}
	if o, err := i.Occurrence(t.Context(), a, kept[0]); err != nil || o.ID != kept[0] || o.IssueID != a || o.Trace != "f2" || !o.DetailsDropped {
		t.Errorf("got %+v %v", o, err)
	}
	if _, err := i.Occurrence(t.Context(), b, kept[0]); !errors.Is(err, ErrNotFound) {
		t.Errorf("of another issue: %v", err)
	}
	both, err := i.ByTrace(t.Context(), "f1", time.UnixMilli(start), 10)
	if err != nil || len(both) != 2 || both[0].IssueID != a || both[1].IssueID != b {
		t.Errorf("got %+v %v", both, err)
	}
	if one, err := i.ByTrace(t.Context(), "f1", time.UnixMilli(start+3), 1); err != nil || len(one) != 1 || one[0].IssueID != b {
		t.Errorf("got %+v %v", one, err)
	}
}

func TestCountByTrace(t *testing.T) {
	i, _ := setUp(t)
	for n := range 4 {
		e := failure(int64(n), "")
		e.Trace = "f1"
		process(t, i, e)
	}
	for atMost, want := range map[int]int{10: 4, 3: 3} {
		if n, err := i.CountByTrace(t.Context(), "f1", atMost); err != nil || n != want {
			t.Errorf("at most %d: %d %v", atMost, n, err)
		}
	}
}

// Somebody who opens an issue again knows about it: that is no news, and neither is the next error.
func TestReopen(t *testing.T) {
	_, store := setUp(t)
	told := 0
	i := New(store, func(_ context.Context, _ *sql.Tx, news []News) error {
		told += len(news)
		return nil
	})
	process(t, i, failure(1, ""))
	id := only(t, i, Open).ID
	if err := i.Resolve(t.Context(), id, "", false, time.UnixMilli(start+5)); err != nil {
		t.Fatal(err)
	}
	if err := i.Reopen(t.Context(), id, "", time.Now()); err != nil {
		t.Fatal(err)
	}
	process(t, i, failure(10, ""))
	if got := only(t, i, Open); got.Regressed || got.Count != 2 || told != 1 {
		t.Errorf("told %d times, got %+v", told, got)
	}
	if err := i.Reopen(t.Context(), id+1, "", time.Now()); !errors.Is(err, ErrNotFound) {
		t.Errorf("another: %v", err)
	}
}

// The order must not come from an index by chance. Without the index, neither the order in which the rows were stored
// nor that of their issues is the order of time.
func TestDeletesTheOldestFirst(t *testing.T) {
	i, store := setUp(t)
	const count = 2*deleteAtOnce + 1
	if _, err := store.Exec(`DROP INDEX events_age;
		WITH RECURSIVE n (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM n WHERE n < ?)
		INSERT INTO events (kind, message_id, issue_id, time, data) SELECT 'occurrence', n, n / 101, ? - n, '{}' FROM n`, count, count+1); err != nil {
		t.Fatal(err)
	}
	if some, err := i.DeleteOld(t.Context(), time.UnixMilli(count+1)); !some || err != nil {
		t.Fatal(some, err)
	}
	var oldest, left int
	if err := store.QueryRow("SELECT min(time), count(*) FROM events").Scan(&oldest, &left); err != nil || oldest != deleteAtOnce+1 || left != count-deleteAtOnce {
		t.Errorf("the oldest of %d is %d %v", left, oldest, err)
	}
}

func TestOfMessage(t *testing.T) {
	i, _ := setUp(t)
	e := failure(0, "no stock")
	e.Errors = append(e.Errors, event.Error{Class: "Cause", Cause: true}, event.Error{Class: "Other"})
	process(t, i, e)
	find := func(e event.Event) []Member {
		t.Helper()
		members, err := i.OfMessage(t.Context(), e)
		if err != nil {
			t.Fatal(err)
		}
		return members
	}
	got := find(e)
	if len(got) != 2 || len(got[0].Errors) != 2 || got[1].Errors[0].Class != "Other" || got[0].IssueID == got[1].IssueID {
		t.Fatalf("got %+v", got)
	}
	for _, m := range got {
		if o, err := i.Occurrence(t.Context(), m.IssueID, m.Occurrence); err != nil || o.MessageID != e.ID || o.Errors[0].Class != m.Errors[0].Class {
			t.Errorf("%+v leads to %+v %v", m, o, err)
		}
	}
	// So many came after it that its issue does not keep it.
	for n := range int64(keepOccurrences) {
		process(t, i, failure(n+1, "no stock"))
	}
	if again := find(e); again[0].IssueID != got[0].IssueID || again[0].Occurrence != 0 || again[1].Occurrence != got[1].Occurrence {
		t.Errorf("got %+v, before %+v", again, got)
	}
	if none := find(failure(0, "another text")); len(none) != 1 || none[0].IssueID != 0 {
		t.Errorf("an error that was never stored: %+v", none)
	}
	if none := find(event.Event{}); none != nil {
		t.Errorf("no error: %+v", none)
	}
}

// One that had no room is in the mixed issue, and one that came before that in its own.
func TestOfMessageWithAMixedIssue(t *testing.T) {
	i, _ := setUp(t)
	var list []event.Event
	for n := range maxAtSpot + 2 {
		list = append(list, failure(int64(n), "no page p"+strings.Repeat("a", n)+"x"))
		process(t, i, list[n])
	}
	for n, e := range list {
		members, err := i.OfMessage(t.Context(), e)
		if err != nil || len(members) != 1 || members[0].Occurrence == 0 {
			t.Fatalf("%d: %+v %v", n, members, err)
		}
		if one, err := i.Get(t.Context(), members[0].IssueID); err != nil || one.Mixed != (n >= maxAtSpot) {
			t.Errorf("%d: %+v %v", n, one, err)
		}
	}
}

func TestQueriesUseAnIndex(t *testing.T) {
	_, store := setUp(t)
	for query, want := range map[string]string{
		selectIssue:  "SEARCH issues USING INTEGER PRIMARY KEY (rowid=?)",
		selectIssues: "SEARCH issues USING INDEX issues_status (status=? AND last_seen<?)",
		// In the order of the index, so it can stop at any row.
		selectBoth:      "MERGE (UNION ALL)\nLEFT\nSEARCH issues USING INDEX issues_status (status=? AND last_seen>? AND last_seen<?)\nRIGHT\nSEARCH issues USING INDEX issues_status (status=? AND last_seen>? AND last_seen<?)",
		selectOne:       "SEARCH issues USING INDEX issues_status (status=? AND last_seen>? AND last_seen<?)",
		selectByMessage: "SEARCH events USING INDEX events_message (message_id=?)",
		selectRoom: "SCAN CONSTANT ROW\nSCALAR SUBQUERY 1\nSEARCH issues USING COVERING INDEX sqlite_autoindex_issues_1 (fingerprint=?)\n" +
			"SCALAR SUBQUERY 2\nSEARCH issues USING COVERING INDEX issues_spot (spot=?)",
		selectOccurrences: "SEARCH events USING INDEX events_issue (issue_id=?)",
		selectKept:        "SEARCH events USING COVERING INDEX events_issue (issue_id=?)",
		selectOccurrence:  "SEARCH events USING INTEGER PRIMARY KEY (rowid=?)",
		selectByTrace:     "SEARCH events USING INTEGER PRIMARY KEY (rowid=?)\nLIST SUBQUERY 2\nSEARCH events USING INDEX events_trace (trace=?)\n" +
			"CORRELATED SCALAR SUBQUERY 1\nSEARCH issues USING INTEGER PRIMARY KEY (rowid=?)\nUSE TEMP B-TREE FOR ORDER BY\nUSE TEMP B-TREE FOR ORDER BY",
		countByTrace:      "CO-ROUTINE (subquery-2)\nSEARCH events USING INDEX events_trace (trace=?)\n" +
			"CORRELATED SCALAR SUBQUERY 1\nSEARCH issues USING INTEGER PRIMARY KEY (rowid=?)\nSCAN (subquery-2)",
		selectOfError: "MULTI-INDEX OR\nINDEX 1\nSEARCH issues USING INDEX sqlite_autoindex_issues_1 (fingerprint=?)\n" +
			"INDEX 2\nSCALAR SUBQUERY 2\nSEARCH state USING PRIMARY KEY (key=?)\nSEARCH issues USING INTEGER PRIMARY KEY (rowid=?)\n" +
			"CORRELATED SCALAR SUBQUERY 1\nSEARCH events USING INDEX events_message (message_id=?)\nUSE TEMP B-TREE FOR ORDER BY",
		selectTarget:    "SEARCH state USING PRIMARY KEY (key=?)\nSEARCH issues USING INTEGER PRIMARY KEY (rowid=?)",
		openAgain:       "SEARCH issues USING INDEX sqlite_autoindex_issues_1 (fingerprint=?)",
		deleteOverLimit: "SEARCH events USING INTEGER PRIMARY KEY (rowid=?)\nLIST SUBQUERY 1\nSEARCH events USING COVERING INDEX events_issue (issue_id=?)",
		deleteOldOnes: "SEARCH events USING INTEGER PRIMARY KEY (rowid=?)\nLIST SUBQUERY 2\nSEARCH old USING INDEX events_age (kind=? AND time<?)\n" +
			"SEARCH newer EXISTS USING COVERING INDEX events_issue (issue_id=? AND time>?)",
	} {
		if got, err := db.QueryPlan(t.Context(), store, query); err != nil || got != want {
			t.Errorf("%s\ngot  %q %v\nwant %q", query, got, err, want)
		}
	}
}
