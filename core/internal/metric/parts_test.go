package metric

import (
	"encoding/json/jsontext"
	"testing"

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
	e.Queries = []event.Query{{SQL: "often", N: 10, Ms: 10}, {SQL: "fine", N: 9, Ms: 9}}
	process(t, m, e, e)
	compare(t, store, "query 0 fine: 18 0 18 1", "query 0 often: 20 2 20 1", "request 0 GET /: 2 0 2 1")
	var works int
	if err := store.QueryRow("SELECT extra FROM metrics WHERE key = 'often'").Scan(&works); err != nil || works != 2 {
		t.Errorf("in %d pieces of work, want 2 %v", works, err)
	}
}
