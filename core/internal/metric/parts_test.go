package metric

import (
	"encoding/json/jsontext"
	"maps"
	"testing"
	"time"

	"lensd/internal/event"
)

func TestAttemptsOfAJob(t *testing.T) {
	m, store := setUp(t)
	attempt := func(outcome event.Outcome, facts string) event.Event {
		e := run(event.Job, "Send", 0, 10, outcome)
		e.Facts = jsontext.Value(facts)
		return e
	}
	process(t, m,
		attempt(event.OK, `{"queue":"mails","connection":"redis","attempt":1,"wait_ms":40}`),
		attempt(event.Failed, `{"queue":"mails","connection":"redis","attempt":1,"released":true}`),
		attempt(event.Failed, `{"queue":"mails","connection":"redis","attempt":2,"timed_out":true,"released":true}`),
		attempt(event.Failed, `{"queue":"mails","connection":"redis","attempt":3,"timed_out":true}`),
		attempt(event.OK, `{"queue":"slow","connection":"redis","wait_ms":"soon"}`),
	)
	compare(t, store,
		"attempt 0 Send\x1fmails\x1fredis: 4 1 40 10", "attempt 0 Send\x1fslow\x1fredis: 1 0 10 10",
		"job 0 Send: 5 3 50 10",
		"timedout 0 Send\x1fmails\x1fredis: 1 0 0 0",
		"wait 0 Send\x1fmails\x1fredis: 1 0 40 40")
	var again int
	if err := store.QueryRow("SELECT sum(extra) FROM metrics WHERE kind = 'attempt'").Scan(&again); err != nil || again != 2 {
		t.Errorf("%d were tried again, want 2 %v", again, err)
	}
	if k := ReadJobKey(JobKey{"a", "b", "c"}.String()); k != (JobKey{"a", "b", "c"}) {
		t.Errorf("%+v", k)
	}
}

func TestCallsToOtherServices(t *testing.T) {
	m, store := setUp(t)
	e := run(event.Request, "GET /", 0, 1, event.OK)
	for _, text := range []string{"GET https://API.test/a 200", "POST https://user:secret@api.test/b 404", "GET https://api.test:8443 503", "GET https://api.test/c failed", "nonsense", ""} {
		e.Timeline = append(e.Timeline, event.Step{Type: "http", Text: text, Ms: 5})
	}
	process(t, m, e)
	compare(t, store, "call 0 api.test: 3 1 10 5", "call 0 api.test:8443: 1 1 5 5", "noanswer 0 api.test: 1 0 0 0", "request 0 GET /: 1 0 1 1", "step 0 http: 6 0 0 0")
}

func TestStatementsThatRunTooOften(t *testing.T) {
	m, store := setUp(t)
	e := run(event.Request, "GET /", 0, 1, event.OK)
	e.Queries = []event.Query{{SQL: "select often", N: 10, Ms: 10}, {SQL: "select fine", N: 9, Ms: 9}, {SQL: "insert often", N: 99, Ms: 99}}
	process(t, m, e, e)
	compare(t, store, "query 0 insert often: 198 0 198 1", "query 0 select fine: 18 0 18 1", "query 0 select often: 20 2 20 1", "request 0 GET /: 2 0 2 1")
	var works int
	if err := store.QueryRow("SELECT extra FROM metrics WHERE key = 'select often'").Scan(&works); err != nil || works != 2 {
		t.Errorf("in %d pieces of work, want 2 %v", works, err)
	}
}

func TestThePlaceOfAStatement(t *testing.T) {
	m, _ := setUp(t)
	m.maxNames = 2
	ran := func(at int64, sql, file string, line int) event.Event {
		e := run(event.Request, "GET /a", at, 1, event.OK)
		e.Queries = []event.Query{{SQL: sql, N: 1, Ms: 1, File: file, Line: line, Connection: "mysql"}}
		return e
	}
	const begin = -12 * hour // midnight
	process(t, m, ran(begin, "a", "app/Old.php", 1), ran(begin+hour, "b", "", 0))
	process(t, m, ran(begin, "a", "app/New.php", 2), ran(begin+hour, "b", "app/B.php", 0), ran(begin+hour, "a", "app/Newest.php", 3))
	process(t, m, ran(begin+hour, "a", "", 0), ran(begin+hour, "c", "app/C.php", 4)) // an older SDK says nothing, and c has no room
	for _, when := range []string{"hours", "days"} {
		names, err := m.Names(t.Context(), Query, midnight, midnight.Add(24*time.Hour), ByCount, 10)
		if err != nil {
			t.Fatal(err)
		}
		got := map[string]string{}
		for _, n := range names.List {
			got[n.Name] = n.Place + " " + n.Connection
		}
		if want := (map[string]string{"a": "app/Newest.php:3 mysql", "b": "app/B.php mysql", Rest: " "}); !maps.Equal(got, want) {
			t.Errorf("%s: got %q, want %q", when, got, want)
		}
		allToDays(t, m, midnight.Add(48*time.Hour+keepHours))
	}
}
