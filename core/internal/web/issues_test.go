package web

import (
	"fmt"
	"testing"
	"time"

	"lensd/internal/event"
	"lensd/internal/issue"
	"lensd/internal/metric"
	"lensd/internal/schedule"
)

// happen stores an error that happened some time ago.
func (s *site) happen(class, message string, ago time.Duration) {
	s.t.Helper()
	s.put(event.Event{ID: fmt.Sprintf("%032x", ago), Kind: event.Failure, Time: time.Now().Add(-ago).UnixMilli(),
		Errors: []event.Error{{Class: class, Message: message, Frames: []event.Frame{{File: "app/Cart.php", Line: 12, Function: class, InApp: true}}}}})
}

func (s *site) put(e event.Event) {
	s.t.Helper()
	tx, err := s.store.Begin()
	if err != nil {
		s.t.Fatal(err)
	}
	defer tx.Rollback()
	if err := issue.New(s.store, nil).Process(s.t.Context(), tx, []event.Event{e}); err != nil {
		s.t.Fatal(err)
	}
	if err := s.traces.Process(s.t.Context(), tx, []event.Event{e}); err != nil {
		s.t.Fatal(err)
	}
	if err := schedule.New(s.store).Process(s.t.Context(), tx, []event.Event{e}); err != nil {
		s.t.Fatal(err)
	}
	if err := metric.New(s.store).Process(s.t.Context(), tx, []event.Event{e}); err != nil {
		s.t.Fatal(err)
	}
	if err := tx.Commit(); err != nil {
		s.t.Fatal(err)
	}
}

func loggedIn(t *testing.T) *site {
	t.Helper()
	s := newSite(t)
	s.addUser()
	s.login()
	return s
}

// work of a kind that began some time ago.
func (s *site) work(id string, kind event.Kind, name string, ago time.Duration, change func(*event.Event)) {
	s.t.Helper()
	e := event.Event{ID: id, Kind: kind, Name: name, Time: time.Now().Add(-ago).UnixMilli(), Outcome: event.OK, Ms: 12}
	if kind == event.Request {
		e.Status = 200
	}
	if change != nil {
		change(&e)
	}
	s.put(e)
}

func TestIssuesThatCameBack(t *testing.T) {
	s := loggedIn(t)
	s.happen(`App\Errors\OutOfStock`, "no chairs", 3*time.Minute)
	s.happen(`App\Errors\OutOfStock`, "no chairs", 50*time.Hour)
	s.happen("TypeError", "", 2*time.Hour)
	list := s.ask("GET", "/issues?status=unresolved", "", 200)
	wantAt(t, list, 2, "total")
	wantAt(t, list, 2, "issues", 0, "occurrences")
	wantAt(t, list, "OutOfStock", "issues", 0, "short_class")
	wantAt(t, list, false, "issues", 1, "is_regression")

	path := s.address("TypeError")
	s.ask("POST", path+"/status", `{"status":"resolved"}`, 200)
	wantAt(t, s.ask("GET", "/issues?status=unresolved", "", 200), 1, "total")
	wantAt(t, s.ask("GET", "/issues?status=resolved", "", 200), "TypeError", "issues", 0, "exception_class")
	s.happen("TypeError", "", -time.Second)
	wantAt(t, s.ask("GET", path, "", 200), true, "is_regression")

	// It came back before it was resolved once more, so that is no news any more.
	s.ask("POST", path+"/status", `{"status":"resolved"}`, 200)
	wantAt(t, s.ask("GET", path, "", 200), false, "is_regression")
}

// A new user has to see where Lens looks, and nobody else.
func TestWhatAnEmptyLensSays(t *testing.T) {
	s := loggedIn(t)
	wantAt(t, s.ask("GET", "/issues", "", 200), "/srv/shop/inbox", "inbox")
	s.work("one", event.Request, "GET /", time.Minute, nil)
	wantAt(t, s.ask("GET", "/issues", "", 200), nil, "inbox")
}

// What an early 2.0 had at other addresses. The login leads on to them too.
func TestOldAddresses(t *testing.T) {
	s := loggedIn(t)
	old := map[string]string{"/issues": "/?view=issues", "/issues/7": "/?issue=7&view=issues", "/requests": "/?type=request&view=explore", "/jobs/latest?name=x": "/?type=job&view=explore",
		"/commands/a1": "/?batch_id=a1&view=explore", "/cron": "/?view=performance", "/cron/latest": "/?type=schedule&view=explore", "/requests/a%26b": "/?batch_id=a%26b&view=explore"}
	for from, to := range old {
		if a := s.get(from); a.StatusCode != 303 || a.Header.Get("Location") != to {
			t.Errorf("%s: %d to %q, want %q", from, a.StatusCode, a.Header.Get("Location"), to)
		}
	}
	if a := s.get("/issues/x"); a.StatusCode != 404 {
		t.Errorf("%d", a.StatusCode)
	}
	s.cookie = nil
	for from := range old {
		s.wantOut(s.get(from))
	}
}
