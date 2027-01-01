package web

import (
	"fmt"
	"os"
	"slices"
	"testing"
	"time"
)

// TestSpeedOfSearch measures and does not judge: 20,000 issues and 200,000 requests. See TestSpeed for how to run it.
func TestSpeedOfSearch(t *testing.T) {
	if os.Getenv("LENS_TEST_SPEED") == "" {
		t.Skip("only when LENS_TEST_SPEED is set")
	}
	s := loggedIn(t)
	s.latestTime, s.searchTime, s.idTime = latestTime, searchTime, idTime
	now := time.Now()
	fill(t, s.store, 200, 200_000, now)
	if _, err := s.store.Exec(`WITH n (i) AS (VALUES (1) UNION ALL SELECT i + 1 FROM n WHERE i < 20000)
		INSERT INTO issues (fingerprint, spot, class, message, place, status, count, first_seen, last_seen)
		SELECT i, i / 10, 'App\Exceptions\Refused' || i % 700, 'General error: no such table: invoices' || i || ' (SQL: select max(number) from invoices where shop = ?)',
			'app/Http/Controllers/Shop/Checkout' || i % 300 || '.php:12', iif(i % 3 = 0, 'resolved', 'open'), i, 1, ? - i * 7919 % 20000 * 60000 FROM n`, now.UnixMilli()); err != nil {
		t.Fatal(err)
	}
	for _, path := range []string{searchFor("nothing here"), searchFor("invoices"), searchFor("invoices777"), searchFor("/route7/1000"), searchFor(fmt.Sprintf("%032x", 1000)),
		"/search/issues?q=nothing", "/requests/latest?q=nothing"} {
		var times []time.Duration
		for range 20 {
			began := time.Now()
			if a := s.get(path); a.StatusCode >= 400 {
				t.Fatalf("%s: %d %s", path, a.StatusCode, a.text)
			}
			times = append(times, time.Since(began))
		}
		slices.Sort(times)
		t.Logf("%-50s median %6.1f ms, slowest %6.1f ms", path, times[10].Seconds()*1000, times[19].Seconds()*1000)
	}
}
