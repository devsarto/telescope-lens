package web

import (
	"fmt"
	"html"
	"net/url"
	"regexp"
	"strings"
	"testing"
	"time"

	"lensd/internal/event"
)

func searchFor(text string) string { return searchPath + "?q=" + url.QueryEscape(text) }

func (s *site) wantTo(path, want string) {
	s.t.Helper()
	if a := s.get(path); a.StatusCode != 303 || a.Header.Get("Location") != want {
		s.t.Errorf("%s: %d to %q, want %s", path, a.StatusCode, a.Header.Get("Location"), want)
	}
}

// follow returns where a link with this text leads.
func (s *site) follow(path, text string) string {
	s.t.Helper()
	page := s.get(path).text
	found := regexp.MustCompile(`href="([^"]*)"[^>]*>` + text).FindStringSubmatch(page)
	if found == nil {
		s.t.Fatalf("%s: no link %q in\n%s", path, text, page)
	}
	return html.UnescapeString(found[1])
}

func TestSearch(t *testing.T) {
	s := loggedIn(t)
	s.happen("App\\CardDeclined", "The card was declined", time.Hour)
	s.resolveAll(time.Now())
	s.happen("App\\CardStolen", "The card was stolen", time.Minute)
	s.work("order", event.Request, "GET /orders/{id}", time.Minute, func(e *event.Event) { e.Path, e.User = "/orders/130", "jane-7" })
	s.work("other", event.Request, "GET /users", time.Minute, func(e *event.Event) { e.Path = "/users" })
	s.work("job", event.Job, "App\\Jobs\\SendOrders", time.Minute, failed)
	s.work("command", event.Command, "orders:clean", time.Minute, nil)
	s.work("cron", event.Cron, "orders:count", time.Minute, nil)

	s.wantWords("/search", "What you can search for")
	s.wantWords(searchFor("CARD the"), "First seen App\\ CardStolen The card was stolen", "App\\ CardDeclined resolved The card was declined")
	s.wantNo(searchFor("card"), "Names", "Requests 1", "Nothing found", "Look", "All issues")
	s.wantWords(searchFor("app/cart.php:12"), "CardStolen", "CardDeclined")
	s.wantWords(searchFor("card stolen"), "CardStolen")
	s.wantNo(searchFor("card stolen"), "CardDeclined")

	s.wantWords(searchFor("/orders/130"), "GET /orders/{id} /orders/130 200 12 ms", "user jane-7")
	s.wantNo(searchFor("/orders/130"), "/users", "Names", "Issues App", "SendOrders")
	s.wantWords(searchFor("jane-7"), "/orders/130")
	s.wantWords(searchFor("orders"), "Names", "Route GET /orders/{id} 1 time", "Job App\\Jobs\\SendOrders 1 time, 1 failed", "Command orders:clean 1 time", "Cron run orders:count 1 time", "App\\Jobs\\SendOrders failed 3 s")
	if got, want := s.shown(searchFor("orders")), "order job command cron"; got != want {
		t.Errorf("got %s, want %s", got, want)
	}
	if got := s.follow(searchFor("orders"), `<bdi class="code" dir="ltr">orders:clean`); got != "/commands/latest?name=orders%3Aclean" {
		t.Errorf("a name leads to %s", got)
	}

	// % and _ are no wildcards.
	for _, text := range []string{"c_rd", "card%declined", "%", "nothing", "card nothing"} {
		s.wantWords(searchFor(text), "Nothing found", "All that is kept was looked at")
	}
	// The box keeps the text, and who is not logged in comes back to it.
	s.wantTexts(searchFor("card"), `name="q" value="card"`, "<title>card - Search - Lens</title>")
	s.cookie = nil
	s.wantTo(searchFor("card stolen"), "/login?next="+url.QueryEscape(searchFor("card stolen")))
}

const messageID = "0123456789abcdef0123456789abcdef"

func TestSearchForAnID(t *testing.T) {
	s := loggedIn(t)
	s.work(messageID, event.Request, "GET /a", time.Minute, nil)
	s.wantTo(searchFor(messageID), "/requests/"+messageID)
	s.wantTo(searchFor("  "+strings.ToUpper(messageID)+" "), "/requests/"+messageID)

	s.happen("Alone", "on its own", time.Hour)
	id := fmt.Sprintf("%032x", time.Hour)
	s.wantTo(searchFor(id), s.address("Alone")+"?error=2")

	// A trace of one thing, and then of three.
	job := failedRequest()
	job.ID, job.Trace, job.Errors = "c1", traceID, nil
	s.put(job)
	s.wantTo(searchFor(traceID), "/requests/c1")
	s.put(failedRequest())
	s.put(browserError())
	s.wantWords(searchFor(traceID), "With this id", "On the server App\\PaymentDeclined The card was declined", "In the browser TypeError total is undefined", "GET /orders/{id} 500 after 84 ms")

	// An id that nothing has can still be part of a text.
	none := strings.Repeat("ab", 16)
	s.wantWords(searchFor(none), "Nothing found")
	s.work("path", event.Request, "GET /files/{id}", time.Minute, func(e *event.Event) { e.Path = "/files/" + none })
	s.wantWords(searchFor(none), "/files/"+none)

	s.idTime = 1
	s.wantWords(searchFor(none), "Looking for this id took too long", "/files/"+none)
}

func TestSearchLeadsToAll(t *testing.T) {
	s := loggedIn(t)
	for n := range foundAtMost + 2 {
		ago := time.Duration(n+1) * time.Minute
		s.happen(fmt.Sprint("Card", n), "declined", ago)
		s.work(fmt.Sprint("r", n), event.Request, fmt.Sprintf("GET /card%d", n), ago, nil)
	}
	s.happen("Other", "", time.Second)
	s.work("other", event.Request, "GET /other", time.Second, nil)

	s.wantNo(searchFor("card"), "Card5 ", "Other", "Look further")
	s.wantWords(searchFor("card"), "2 more names have this")
	if got := s.shown(searchFor("card")); got != "r0 r1 r2 r3 r4" {
		t.Errorf("got %s", got)
	}
	if got := s.shown(s.follow(searchFor("card"), "All requests with this")); got != "r0 r1 r2 r3 r4 r5 r6" {
		t.Errorf("all requests: got %s", got)
	}
	all := s.follow(searchFor("card"), "All issues with this")
	s.wantWords(all, "With: card", "Card0", "Card6")
	s.wantNo(all, "Other", "Look further")

	// The filters of the list keep the text, and the text can be taken away.
	path := s.follow("/requests/latest?q=card1", "Failed")
	if path != "/requests/latest?only=failed&q=card1" || s.shown(path) != "" {
		t.Errorf("failed leads to %s", path)
	}
	if got := s.follow(path, "Show all"); got != "/requests/latest?only=failed" {
		t.Errorf("show all leads to %s", got)
	}
}

// Without any time each group looks at one row, and says so. None takes the others with it, and going on finds it all.
func TestSearchWithoutTime(t *testing.T) {
	s := loggedIn(t)
	s.happen("CardDeclined", "", 2*time.Hour)
	s.happen("Other", "", time.Hour)
	for _, kind := range []event.Kind{event.Request, event.Job} {
		s.work("old"+string(kind), kind, "card", 3*time.Hour, nil)
		s.work("new"+string(kind), kind, "other", time.Minute, nil)
	}
	s.searchTime = 0
	path := searchFor("card")
	s.wantWords(path, "Nothing found so far", "Not all that is kept was looked at", "Looked at 1 issues, back to those last seen", "and none has this",
		"Looked at 1 requests, from the newest back to", "Looked at 1 jobs", "Looked at the names of requests in the numbers since", "Looked at the names of jobs in")
	page := s.get(path).text
	var texts []string
	for _, link := range regexp.MustCompile(`href="([^"]*)">Look further back`).FindAllStringSubmatch(page, -1) {
		texts = append(texts, words(s.get(html.UnescapeString(link[1])).text))
	}
	if len(texts) != 3 || !strings.Contains(texts[0], "CardDeclined") {
		t.Errorf("going on: %q", texts)
	}
	for _, text := range texts { // it still looks for the same: without that, each would show everything
		if !strings.Contains(text, "With: card") {
			t.Errorf("going on forgot the text: %q", text)
		}
	}
	further := s.follow(path, "Look further back")
	s.wantWords(further, "Back to the newest")
	s.wantWords(s.follow(further, "Back to the newest"), "With: card")
}

func TestTurns(t *testing.T) {
	turn := turns{end: time.Now().Add(time.Hour), left: 4}
	if first := turn.next().Round(time.Minute); first != 15*time.Minute {
		t.Errorf("the first of four gets %v", first)
	}
	if second := turn.next().Round(time.Minute); second != 20*time.Minute { // the first needed nothing
		t.Errorf("the second gets %v", second)
	}
	turn.end = time.Now().Add(-time.Hour)
	if late := turn.next(); late != 1 {
		t.Errorf("too late: %v", late)
	}
}

func TestHostileSearch(t *testing.T) {
	s := loggedIn(t)
	s.happen("E", "<script>alert(1)</script>", time.Minute)
	for _, text := range []string{"</title><script>alert(1)</script>", `"><script>alert(1)</script>`, "<script>", "\x00", "\xff\xfe", "\u202e", "{{.}}", "' OR 1=1 --", "a&q=b#c",
		strings.Repeat("<script> ", 1000), strings.Repeat("é", 5000), strings.Repeat("x ", 5000)} {
		for _, path := range []string{searchPath, searchPath + "/issues", "/requests/latest"} {
			a := s.get(path + "?q=" + url.QueryEscape(text))
			if a.StatusCode != 200 || strings.Contains(a.text, "<script") || strings.Contains(a.text, "\x00") || strings.Count(a.text, "<title>") != 1 || len(a.text) > 20_000 {
				t.Errorf("%s %.40q: %d, %d bytes\n%.3000s", path, text, a.StatusCode, len(a.text), a.text)
			}
		}
	}
	s.wantWords(searchFor("<script>alert(1)"), "<script>alert(1)</script>")
	s.wantWords(searchFor(strings.Repeat("alert ", 1000)), "This text is too long", "<script>alert(1)</script>")
	s.wantTexts(searchFor(strings.Repeat("é", 5000)), `value="`+strings.Repeat("é", maxSearchText/2)+`"`)
	if a := s.get("/search/issues?q=a&after=x"); a.StatusCode != 404 {
		t.Errorf("a wrong place: %d", a.StatusCode)
	}
}

// Somebody can look for a password or a name.
func TestSearchTextIsNotInTheLog(t *testing.T) {
	s := loggedIn(t)
	s.work(messageID, event.Request, "GET /a", time.Minute, nil)
	for _, closed := range []bool{false, true} {
		if closed { // then each of these fails, and the log says so
			if _, err := s.store.Exec("ALTER TABLE events RENAME COLUMN data TO gone; ALTER TABLE issues RENAME COLUMN place TO gone2"); err != nil {
				t.Fatal(err)
			}
		}
		for _, path := range []string{searchPath, searchPath + "/issues", "/requests/latest"} {
			for _, text := range []string{"hunter2 secret", strings.Repeat("ab12", 8)} {
				s.get(path + "?q=" + url.QueryEscape(text))
			}
		}
	}
	s.wantLog("the dashboard cannot use the database")
	for _, text := range []string{"hunter2", "secret", "ab12"} {
		if strings.Contains(s.log.String(), text) {
			t.Errorf("%q is in the log:\n%s", text, s.log)
		}
	}
}

// More than one search looks at, in the list of the latest too. The numbers of each hour know nothing of a path, so there is
// no hint from them.
func TestTextInTheLatestGoesOn(t *testing.T) {
	s := loggedIn(t)
	s.work("rare", event.Request, "GET /a", 26*time.Hour, func(e *event.Event) { e.Path = "/files/rare" })
	if _, err := s.store.Exec(`WITH n (i) AS (VALUES (1) UNION ALL SELECT i + 1 FROM n WHERE i < 10200)
		INSERT INTO events (kind, message_id, time, data) SELECT 'request', i, ? - i, '{"name":"GET /often","outcome":"ok","status":200,"ms":1}' FROM n`, time.Now().UnixMilli()); err != nil {
		t.Fatal(err)
	}
	const path = "/requests/latest?q=RARE"
	s.wantWords(path, "and none is like this. There can be more before that", "With: RARE")
	s.wantNo(path, "By the numbers")
	if got := s.shown(s.follow(path, "Look further back")); got != "rare" {
		t.Errorf("going on leads to %q", got)
	}
	s.latestTime = 0
	s.wantWords(path, "Looked at 1 requests", "Look further back")
}
