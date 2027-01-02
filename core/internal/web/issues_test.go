package web

import (
	"fmt"
	"html"
	"regexp"
	"slices"
	"strings"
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

func (s *site) resolveAll(at time.Time) {
	s.t.Helper()
	list, err := s.issues.List(s.t.Context(), issue.Open, issue.Position{}, 100)
	if err != nil {
		s.t.Fatal(err)
	}
	for _, one := range list {
		if err := issue.New(s.store, nil).Resolve(s.t.Context(), one.ID, "", false, at); err != nil {
			s.t.Fatal(err)
		}
	}
}

func loggedIn(t *testing.T) *site {
	t.Helper()
	s := newSite(t)
	s.addUser()
	s.login()
	return s
}

func (s *site) wantTexts(path string, texts ...string) {
	s.t.Helper()
	page := s.get(path).text
	for _, text := range texts {
		if !strings.Contains(page, text) {
			s.t.Errorf("%s: no %q in\n%s", path, text, page)
		}
	}
}

var timesShown = regexp.MustCompile(`<span class="times">([^<]*)<`)

func TestIssues(t *testing.T) {
	s := loggedIn(t)
	s.happen(`App\Errors\OutOfStock`, "no chairs", 3*time.Minute)
	s.happen(`App\Errors\OutOfStock`, "no chairs", 50*time.Hour)
	s.happen("TypeError", "", 2*time.Hour)
	if got := timesShown.FindAllStringSubmatch(s.get("/issues").text, -1); len(got) != 2 || got[0][1] != "2" || got[1][1] != "1" {
		t.Errorf("how often: %q", got)
	}
	s.wantTexts("/issues", "Last hour", "Last 24 hours", `App\Errors\`, "OutOfStock", "no chairs", "app/", "Cart.php:12", "3 min ago", "2 days ago", "No message", "2 hours ago")
	if page := s.get("/issues").text; strings.Contains(page, "came back") || strings.Contains(page, "various errors") || strings.Contains(page, "Older issues") {
		t.Errorf("too much:\n%s", page)
	}

	s.resolveAll(time.Now().Add(-time.Minute))
	s.wantTexts("/issues", "No open issues")
	s.wantTexts("/issues?status=resolved", "OutOfStock", "TypeError")
	s.happen("TypeError", "", 0)
	s.wantTexts("/issues", "TypeError", "came back", "just now")
	if _, err := s.store.Exec("UPDATE issues SET mixed = 1"); err != nil {
		t.Fatal(err)
	}
	s.wantTexts("/issues", "various errors")

	// It came back before it was resolved once more, so that is no news any more.
	s.resolveAll(time.Now())
	for _, path := range []string{"/issues?status=resolved", "/issues/2"} {
		if page := s.get(path).text; !strings.Contains(page, "TypeError") || strings.Contains(page, "came back") {
			t.Errorf("%s: a resolved issue says that it came back\n%s", path, page)
		}
	}
}

func TestPagesWithoutIssues(t *testing.T) {
	s := loggedIn(t)
	s.wantTexts("/issues", "No errors, and no recent messages", "/srv/shop/inbox")
	s.wantTexts("/issues?status=resolved", "No resolved issues")
	s.wantTexts("/issues?after=1-1", "No older issues")
	s.put(event.Event{ID: "a", Kind: event.Job, Time: time.Now().Add(-5 * time.Minute).UnixMilli(), Name: "mail"})
	s.wantTexts("/issues", "No errors so far", "5 min ago")
}

// What an application sends is shown as it is, and is never markup.
func TestHostileText(t *testing.T) {
	s := loggedIn(t)
	hostile := "<script>alert(1)</script> \"quotes' \x00 \u202egpj.exe </details> {{.}} &amp; javascript:alert(1)"
	e := event.Event{ID: "a", Kind: event.Failure, Time: time.Now().UnixMilli(),
		Errors: []event.Error{{Class: hostile, Message: hostile, Frames: []event.Frame{{File: hostile, Line: 1}}}}}
	s.put(e)
	page := s.get("/issues").text
	if strings.Contains(page, "<script") || strings.Contains(page, "\x00") || strings.Contains(page, "</details>") {
		t.Errorf("not escaped:\n%s", page)
	}
	// One sign that turns the direction round must not put the end of a name before its beginning.
	if strings.Count(page, `<bdi class="long" dir="ltr">`) != 2 || strings.Count(page, `<bdi class="end" dir="ltr">`) != 2 {
		t.Errorf("a name can turn round:\n%s", page)
	}
	// Between the marks that keep its direction to itself, and with a sign where the null byte was.
	want := `<bdi class="message">` + "([^<]*)</bdi>"
	found := regexp.MustCompile(want).FindStringSubmatch(page)
	if found == nil || html.UnescapeString(found[1]) != strings.ReplaceAll(hostile, "\x00", "\ufffd") {
		t.Errorf("got %q", found)
	}
}

var shownMessage = regexp.MustCompile(`<bdi class="message">([^<]*)</bdi>`)

func TestPagingHasNoGaps(t *testing.T) {
	s := loggedIn(t)
	// Many of the same millisecond, over the end of a page.
	if _, err := s.store.Exec(`WITH RECURSIVE n (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 120)
		INSERT INTO issues (fingerprint, spot, class, message, place, count, first_seen, last_seen, status)
		SELECT i, i, 'E', i, '', 1, 1, 1800000000000 + i / 40, 'resolved' FROM n`); err != nil {
		t.Fatal(err)
	}
	var got []string
	pages := 0
	for path := "/issues?status=resolved"; path != ""; pages++ {
		page := s.get(path).text
		for _, found := range shownMessage.FindAllStringSubmatch(page, -1) {
			got = append(got, found[1])
		}
		path = ""
		if found := regexp.MustCompile(`href="([^"]*)" rel="next"`).FindStringSubmatch(page); found != nil {
			path = html.UnescapeString(found[1])
		}
	}
	var want []string
	for i := 120; i > 0; i-- {
		want = append(want, fmt.Sprint(i))
	}
	if !slices.Equal(got, want) || pages != 3 {
		t.Errorf("%d pages: %v", pages, got)
	}
}
