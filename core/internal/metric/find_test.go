package metric

import (
	"fmt"
	"slices"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
)

func TestFind(t *testing.T) {
	m, store := setUp(t)
	process(t, m,
		run(event.Request, "GET /orders/{id}", 0, 10, event.OK), run(event.Request, "GET /orders/{id}", 30*hour, 20, event.Failed),
		run(event.Request, "POST /orders", hour, 5, event.OK), run(event.Request, "GET /users", hour, 5, event.OK), run(event.Job, "orders", hour, 5, event.OK))
	if _, err := store.Exec("INSERT INTO metrics (kind, hour, key, count, failed, total_ms, max_ms, extra, times) VALUES ('request', 0, ?, 9, 0, 9, 9, 0, x'')", Rest); err != nil {
		t.Fatal(err)
	}
	find := func(text string, within time.Duration) Found {
		t.Helper()
		f, err := m.Find(t.Context(), "request", db.NewWords(text), within)
		if err != nil {
			t.Fatal(err)
		}
		return f
	}
	want := []Named{{"GET /orders/{id}", Numbers{Count: 2, Failed: 1, TotalMs: 30, MaxMs: 20}}, {"POST /orders", Numbers{Count: 1, Failed: 0, TotalMs: 5, MaxMs: 5}}}
	if f := find("ORDERS", time.Hour); !slices.Equal(plain(f.List), want) || !f.From.IsZero() {
		t.Errorf("got %+v, want %+v", f, want)
	}
	if f := find("orders get", time.Hour); len(f.List) != 1 || f.List[0].Name != "GET /orders/{id}" {
		t.Errorf("two words: %+v", f)
	}
	if f := find("other", time.Hour); len(f.List) != 0 { // what was counted together is no name
		t.Errorf("got %+v", f)
	}
	// Without time it has looked at the newest hour only, and says so.
	if f := find("orders", 0); len(f.List) != 1 || f.List[0].Count != 1 || f.From.UnixMilli() != hourOf(noon.UnixMilli()+30*hour) {
		t.Errorf("without time: %+v", f)
	}
}

func TestFindStopsAfterEnoughNumbers(t *testing.T) {
	m, store := setUp(t)
	if _, err := store.Exec(`WITH n (i) AS (VALUES (1) UNION ALL SELECT i + 1 FROM n WHERE i <= ?)
		INSERT INTO metrics (kind, hour, key, count, failed, total_ms, max_ms, extra, times) SELECT 'request', i * 3600000, iif(i = 1, 'oldest', 'name'), 1, 0, 1, 1, 0, x'' FROM n`, maxLooked); err != nil {
		t.Fatal(err)
	}
	f, err := m.Find(t.Context(), "request", nil, time.Hour)
	if got := fmt.Sprint(f.List, f.From.UnixMilli()/hour, err); got != fmt.Sprint([]Named{{"name", Numbers{Count: maxLooked, Failed: 0, TotalMs: maxLooked, MaxMs: 1}}}, 2, error(nil)) {
		t.Errorf("got %s", got)
	}
}

func TestFindReadsInTheOrderOfTheTable(t *testing.T) {
	_, store := setUp(t)
	if got, err := db.QueryPlan(t.Context(), store, selectNewest); err != nil || got != "SEARCH metrics USING PRIMARY KEY (kind=?)" {
		t.Errorf("got %s %v", got, err)
	}
}
