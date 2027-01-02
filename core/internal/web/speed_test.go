package web

import (
	"database/sql"
	"encoding/json/v2"
	"fmt"
	"net/url"
	"os"
	"slices"
	"strings"
	"testing"
	"time"

	"lensd/internal/event"
)

// TestSpeed measures and does not judge: 200 routes, 30 days of hours, and 200,000 requests of two days. It wants a
// quiet machine and 1 GB:
//
//	LENS_TEST_SPEED=1 TMPDIR=/a/real/disk GOMAXPROCS=1 go test -count=1 -v -run TestSpeed ./internal/web
func TestSpeed(t *testing.T) {
	if os.Getenv("LENS_TEST_SPEED") == "" {
		t.Skip("only when LENS_TEST_SPEED is set")
	}
	const routes, requests = 200, 200_000
	s := loggedIn(t)
	s.latestTime = latestTime
	now := time.Now()
	fill(t, s.store, routes, requests, now)
	var size int64
	if err := s.store.QueryRow("SELECT page_count * page_size FROM pragma_page_count, pragma_page_size").Scan(&size); err != nil {
		t.Fatal(err)
	}
	t.Logf("%d MB", size>>20)

	for _, path := range []string{
		"/issues", "/requests?last=hour", "/requests", "/requests?last=week", "/requests?last=month", "/requests?last=month&by=failed",
		"/requests/latest", "/requests/latest?only=failed", "/requests/latest?only=slow",
		"/requests/latest?name=" + url.QueryEscape("GET /route7/{id}"), "/requests/latest?name=rare", "/requests/latest?name=none",
		"/requests/" + fmt.Sprintf("%032x", requests/2),
	} {
		var times []time.Duration
		for range 20 {
			began := time.Now()
			if a := s.get(path); a.StatusCode != 200 {
				t.Fatalf("%s: %d %s", path, a.StatusCode, a.text)
			}
			times = append(times, time.Since(began))
		}
		slices.Sort(times)
		t.Logf("%-50s median %6.1f ms, slowest %6.1f ms", path, times[10].Seconds()*1000, times[19].Seconds()*1000)
	}
}

func fill(t *testing.T, store *sql.DB, routes, requests int, now time.Time) {
	t.Helper()
	tx, err := store.Begin()
	if err != nil {
		t.Fatal(err)
	}
	defer tx.Rollback()
	exec := func(query string, values ...any) {
		t.Helper()
		if _, err := tx.Exec(query, values...); err != nil {
			t.Fatal(err)
		}
	}
	const hour = int64(time.Hour / time.Millisecond)
	first := now.UnixMilli() - now.UnixMilli()%hour
	exec(`WITH hours (h) AS (VALUES (0) UNION ALL SELECT h + 1 FROM hours WHERE h < 30 * 24), names (n) AS (VALUES (0) UNION ALL SELECT n + 1 FROM names WHERE n < ? - 1)
		INSERT INTO metrics (kind, hour, key, count, failed, total_ms, max_ms, extra, times) SELECT 'request', ? - h * 3600000, 'GET /route' || n || '/{id}', 20 + n, n % 3, (20 + n) * (5 + h % 7), 50 + h % 90, n, x'280329041E02' FROM hours, names`, routes, first)
	exec("INSERT INTO metrics (kind, hour, key, count, failed, total_ms, max_ms, extra, times) VALUES ('request', ?, 'rare', 1, 0, 5, 5, 0, x'')", first-40*hour)

	e := event.Event{Kind: event.Request, Outcome: event.OK, App: event.App{Release: "1.4.0", Environment: "production", SDK: event.SDK{Name: "lens-laravel", Version: "2"}}, Input: []byte(`{"coupon":"SPRING"}`)}
	for n := range 15 {
		e.Queries = append(e.Queries, event.Query{SQL: fmt.Sprintf("select * from `table%d` where `table%d`.`id` = ? and `table%d`.`deleted_at` is null limit 1", n, n, n), N: 1, Ms: 0.4})
		e.Timeline = append(e.Timeline, event.Step{Type: event.StepQuery, At: float64(n) * 2.5, Ms: 0.4, Ref: ref(n)})
	}
	insert, err := tx.Prepare("INSERT INTO events (kind, message_id, trace, time, data) VALUES ('request', ?, ?, ?, ?)")
	if err != nil {
		t.Fatal(err)
	}
	for n := range requests {
		e.ID, e.Trace = fmt.Sprintf("%032x", n), fmt.Sprintf("%032x", n+1)
		e.Time = now.UnixMilli() - int64(requests-n)*48*hour/int64(requests)
		e.Name, e.Path, e.Status, e.Outcome, e.Ms = fmt.Sprintf("GET /route%d/{id}", n*7919%routes), fmt.Sprintf("/route%d/%d", n*7919%routes, n), 200, event.OK, float64(n%90)
		if n%500 == 0 {
			e.Status, e.Outcome = 500, event.Failed
		}
		if n == requests/6 {
			e.Name = "rare"
		}
		data, err := json.Marshal(e, json.OmitZeroStructFields(true))
		if err != nil {
			t.Fatal(err)
		}
		if _, err := insert.Exec(e.ID, e.Trace, e.Time, string(data)); err != nil {
			t.Fatal(err)
		}
	}
	if err := tx.Commit(); err != nil {
		t.Fatal(err)
	}
}

// The largest messages there can be: a search stops by time then, and the page comes all the same.
func TestSpeedOfTheLargest(t *testing.T) {
	if os.Getenv("LENS_TEST_SPEED") == "" {
		t.Skip("only when LENS_TEST_SPEED is set")
	}
	s := loggedIn(t)
	s.latestTime = latestTime
	for n := range 100 {
		e := failedRequest()
		e.ID, e.Time, e.Errors = fmt.Sprintf("%032x", n), e.Time-int64(n), nil
		e.Queries, e.Timeline = nil, nil
		for q := range 200 {
			e.Queries = append(e.Queries, event.Query{SQL: strings.Repeat(fmt.Sprint("é", q%10), 660), N: 1})
		}
		for range 500 {
			e.Timeline = append(e.Timeline, event.Step{Type: "log", Text: strings.Repeat("a", 1000)})
		}
		s.put(e)
	}
	for _, path := range []string{"/requests/latest", "/requests/latest?name=none", "/requests/" + fmt.Sprintf("%032x", 7)} {
		began := time.Now()
		a := s.get(path)
		t.Logf("%-30s %d, %v, looked at all: %v", path, a.StatusCode, time.Since(began), !strings.Contains(a.text, `class="cut"`))
	}
}
