package issue

import (
	"context"
	"database/sql"
	"fmt"
	"maps"
	"slices"
	"strings"
	"testing"

	"lensd/internal/event"
)

func request(name string, ms float64, queries ...event.Query) event.Event {
	e := event.Event{ID: fmt.Sprintf("%032x", 1), Kind: event.Request, Name: name, Time: 1_798_740_000_000, Ms: ms, Outcome: event.OK, Queries: queries}
	for i, q := range queries {
		e.Timeline = append(e.Timeline, event.Step{Type: event.StepQuery, Ref: &i, Ms: q.Ms / float64(q.N)})
	}
	return e
}

func TestSlowness(t *testing.T) {
	const sql = "select * from orders where id = ?"
	job := request("App\\Import", 9000, event.Query{SQL: sql, N: 50, Ms: 9000})
	job.Kind = event.Job
	for name, test := range map[string]struct {
		in   event.Event
		want []string
	}{
		"quick":              {request("GET /a", 2999, event.Query{SQL: sql, N: 9, Ms: 8900}), nil},
		"slow":               {request("GET /a", 3000), []string{"perf.slow_request Slow request: GET /a took 3000 ms"}},
		"a slow statement":   {request("GET /a", 10, event.Query{SQL: sql, N: 1, Ms: 1000}), []string{"perf.slow_query Slow query (1000 ms): " + sql}},
		"read too often":     {request("GET /a", 10, event.Query{SQL: " SELECT 1", N: 10, Ms: 1}), []string{"perf.n_plus_one N+1 query: ran 10 times in GET /a:  SELECT 1"}},
		"written very often": {request("GET /a", 10, event.Query{SQL: "insert into a values (?)", N: 99, Ms: 1}), nil},
		"a job":              {job, nil},
	} {
		var got []string
		for _, h := range slowness(&test.in) {
			got = append(got, h.errors[0].Class+" "+h.errors[0].Message)
		}
		if !slices.Equal(got, test.want) {
			t.Errorf("%s: got %q, want %q", name, got, test.want)
		}
	}
	many := request("GET /a", 1, slices.Repeat([]event.Query{{SQL: strings.Repeat("é", 400), N: 1, Ms: 2000}}, 8)...)
	if list := slowness(&many); len(list) != maxSlow || len([]rune(list[0].errors[0].Message)) != len("Slow query (2000 ms): ")+301 {
		t.Errorf("%d of them, the first is %q", len(list), list[0].errors[0].Message)
	}
}

func TestIssuesAboutTime(t *testing.T) {
	var told []News
	issues, _ := setUp(t)
	issues.tell = func(_ context.Context, _ *sql.Tx, news []News) error { told = append(told, news...); return nil }
	n1 := event.Query{SQL: "select * from items where order_id = ?", N: 12, Ms: 6, File: "app/Order.php", Line: 31}
	failed := request("GET /orders", 4000, n1)
	failed.Outcome = event.Failed
	process(t, issues, request("GET /orders", 5000, n1), request("GET /users", 3100, n1), failed)
	list, err := issues.List(t.Context(), Open, Position{}, 10)
	if err != nil {
		t.Fatal(err)
	}
	got := map[string]int64{}
	for _, one := range list {
		got[one.Class+" "+one.Culprit+" "+one.Place] += one.Count
		if one.Level != "warning" || one.Source != Performance || !one.Handled {
			t.Errorf("%s is %s, from %s, handled %v", one.Message, one.Level, one.Source, one.Handled)
		}
	}
	want := map[string]int64{"perf.slow_request GET /orders ": 2, "perf.slow_request GET /users ": 1,
		"perf.n_plus_one GET /orders app/Order.php:31": 2, "perf.n_plus_one GET /users app/Order.php:31": 1}
	if !maps.Equal(got, want) {
		t.Errorf("got %v, want %v", got, want)
	}
	if len(told) > 0 {
		t.Errorf("somebody was told of %d", len(told))
	}

	// Statements that are always another one fill no list.
	var all []event.Event
	for i := range 30 {
		all = append(all, request("GET /search", 1, event.Query{SQL: fmt.Sprint("select ", i), N: 1, Ms: 1500}))
	}
	process(t, issues, all...)
	if list, err = issues.List(t.Context(), Open, Position{}, 100); err != nil || len(list) != len(want)+maxAtSpot+1 {
		t.Errorf("%d issues, %v", len(list), err)
	}
}
