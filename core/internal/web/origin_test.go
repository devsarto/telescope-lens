package web

import (
	"fmt"
	"strings"
	"testing"
	"time"

	"lensd/internal/deploy"
	"lensd/internal/event"
	"lensd/internal/repo"
)

// noted tells the deploys of a run of a version, and of an issue that began with it.
func (s *site) noted(e event.Event, begins int64) {
	s.t.Helper()
	tx, err := s.store.Begin()
	if err != nil {
		s.t.Fatal(err)
	}
	defer tx.Rollback()
	deploys := deploy.New(s.store)
	err = deploys.Process(s.t.Context(), tx, []event.Event{e})
	if err == nil && begins != 0 {
		err = deploys.NoteIssue(s.t.Context(), tx, begins, deploy.Beginning{Version: deploy.VersionOf(e.App), Environment: e.App.Environment, At: e.Time})
	}
	if err == nil {
		err = tx.Commit()
	}
	if err != nil {
		s.t.Fatal(err)
	}
}

func TestLikelyCommit(t *testing.T) {
	s := loggedIn(t)
	older, newer := strings.Repeat("a", 40), strings.Repeat("b", 40)
	run := func(id int, commit string, ago time.Duration) event.Event {
		e := event.Event{ID: fmt.Sprintf("%032x", id), Kind: event.Request, Time: time.Now().Add(-ago).UnixMilli(), Name: "GET /cart", Status: 200, Outcome: event.OK,
			App: event.App{Commit: commit, Environment: "production"}}
		s.put(e)
		return e
	}
	s.noted(run(1, older, 72*time.Hour), 0)
	s.noted(run(2, newer, 50*time.Hour), 0)
	failed := run(3, newer, time.Hour)
	failed.ID, failed.Status, failed.Outcome = fmt.Sprintf("%032x", 4), 500, event.Failed
	failed.App = event.App{Release: newer, Environment: "Production"} // as the SDK sends it, and the same environment
	failed.Errors = []event.Error{{Class: "Broken", Message: "broke", Frames: []event.Frame{{File: "vendor/a.php", Line: 3}, {File: "app/Price.php", Line: 9, InApp: true}, {File: "app/$(id).php", Line: 9, InApp: true}}}}
	s.put(failed)
	s.noted(failed, 1)

	got := s.ask("GET", "/issues/1", "", 200)
	wantAt(t, got, "bbbbbbbbbb", "origin", "began", "name")
	wantAt(t, got, newer, "origin", "began", "commit")
	wantAt(t, got, nil, "origin", "began", "url")
	wantAt(t, got, older, "origin", "before", 0, "commit")
	wantAt(t, got, nil, "origin", "compare_url")
	wantAt(t, got, repo.Between(older, newer), "origin", "compare")
	wantAt(t, got, "app/Price.php:9", "origin", "places", 0, "place")
	wantAt(t, got, nil, "origin", "places", 0, "url")
	wantAt(t, got, nil, "repository")
	if places := at(t, got, "origin", "places").([]any); len(places) != 1 {
		t.Errorf("a place that is not safe in a command is there: %v", places)
	}
	if notes := fmt.Sprint(at(t, got, "origin", "notes")); !strings.Contains(notes, "had run for 2 days") {
		t.Errorf("got %s", notes)
	}

	s.settings.Repository, _ = repo.ReadAddress("https://github.com/acme/shop")
	got = s.ask("GET", "/issues/1", "", 200)
	wantAt(t, got, "https://github.com/acme/shop/commit/"+newer, "origin", "began", "url")
	wantAt(t, got, "https://github.com/acme/shop/compare/"+older+"..."+newer, "origin", "compare_url")
	wantAt(t, got, "https://github.com/acme/shop/blame/"+newer+"/app/Price.php#L9", "origin", "places", 0, "url")
	wantAt(t, got, newer, "repository", "ref")

	list := s.ask("GET", "/releases", "", 200)
	wantAt(t, list, newer, "releases", 0, "version")
	wantAt(t, list, "https://github.com/acme/shop/commit/"+newer, "releases", 0, "url")
	wantAt(t, list, "https://github.com/acme/shop/compare/"+older+"..."+newer, "releases", 0, "compare_url")
	wantAt(t, list, nil, "releases", 1, "compare_url") // nothing is known to have run before it
	wantAt(t, list, 1.0, "releases", 0, "new_issues")
}

func TestNoCommitIsKnown(t *testing.T) {
	s := loggedIn(t)
	s.aDay()
	got := s.ask("GET", "/issues/1", "", 200)
	wantAt(t, got, nil, "origin", "began")
	if places := at(t, got, "origin", "places").([]any); len(places) != 0 {
		t.Errorf("got %v", places)
	}
}
