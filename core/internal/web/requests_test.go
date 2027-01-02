package web

import (
	"fmt"
	"html"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"testing"
	"time"

	"lensd/internal/event"
	"lensd/internal/metric"
	"lensd/internal/trace"
)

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

func failed(e *event.Event) {
	e.Outcome, e.Ms = event.Failed, 3000
	if e.Kind == event.Request {
		e.Status = 503
	}
}

func (s *site) wantNo(path string, texts ...string) {
	s.t.Helper()
	page := words(s.get(path).text)
	for _, text := range texts {
		if strings.Contains(page, text) {
			s.t.Errorf("%s: %q is in\n%s", path, text, page)
		}
	}
}

var codes = regexp.MustCompile(`<td><a href="[^"]*"><bdi class="code" dir="ltr">([^<]*)</bdi>`)

func TestRoutes(t *testing.T) {
	s := loggedIn(t)
	for n := range 3 {
		s.work(fmt.Sprint("often", n), event.Request, "GET /often", time.Minute, nil)
	}
	s.work("slow", event.Request, "GET /slow", time.Minute, func(e *event.Event) { e.Ms = 2000 })
	s.work("broken", event.Request, "POST /broken/{id}", time.Minute, func(e *event.Event) { failed(e); e.Ms = 100 })
	s.work("old", event.Request, "GET /old", 5*24*time.Hour, nil)
	s.work("job", event.Job, "SendMail", time.Minute, nil)

	s.wantWords("/requests", "5 requests, 1 failed, since ", "so this begins with a full one", "GET /often 3 0 12 ms 12 ms 36 ms", "POST /broken/{id} 1 1 100 ms 100 ms 100 ms", "GET /slow 1 0 2 s 2 s 2 s")
	s.wantNo("/requests", "GET /old", "SendMail", "The first number there is", "Only the first")
	s.wantWords("/requests?last=week", "GET /old", "6 requests", "The first number there is came in the hour from")
	for by, want := range map[string]string{"": "GET /slow, POST /broken/{id}, GET /often", "total": "GET /slow, POST /broken/{id}, GET /often", "count": "GET /often, GET /slow, POST /broken/{id}",
		"failed": "POST /broken/{id}, GET /slow, GET /often", "slowest": "GET /slow, POST /broken/{id}, GET /often"} {
		var got []string
		page := s.get("/requests?by=" + by).text
		for _, found := range codes.FindAllStringSubmatch(page, -1) {
			got = append(got, found[1])
		}
		if strings.Join(got, ", ") != want {
			t.Errorf("by %q: %q, want %s", by, got, want)
		}
		if by != "" && strings.Count(page, `aria-sort="descending"`) != 1 {
			t.Errorf("by %q: the column is not marked", by)
		}
	}
	// A route leads to its latest requests, and a choice keeps the other one.
	s.wantTexts("/requests", `<a href="/requests/latest?name=POST`)
	s.wantTexts("/requests?last=week&by=failed", `href="/requests?by=failed&amp;last=hour"`, `href="/requests?by=count&amp;last=week"`)
}

func TestWhatTheNumbersCoverIsSaid(t *testing.T) {
	s := loggedIn(t)
	s.wantWords("/requests", "No request was counted yet", "/srv/shop/inbox")
	s.work("old", event.Request, "GET /old", 29*24*time.Hour, nil)
	s.wantWords("/requests", "0 requests, since", "None in this time")
	s.wantWords("/requests?last=month", "1 request, since", "GET /old")

	// As when the clock was wrong for some time: the hours of a day inside the range are added together already.
	from := time.Now().Add(-30 * 24 * time.Hour).UTC()
	if _, err := s.store.Exec("INSERT INTO state VALUES ('metric.days_until', ?)", from.Truncate(time.Hour).Add(time.Hour).UnixMilli()); err != nil {
		t.Fatal(err)
	}
	s.wantWords("/requests?last=month", "only a whole day (UTC) is kept", "since "+exact(from.Truncate(24*time.Hour).Local()))
	s.wantNo("/requests?last=week", "only a whole day")

	if _, err := s.store.Exec(`WITH n (i) AS (VALUES (1) UNION ALL SELECT i + 1 FROM n WHERE i < 230)
		INSERT INTO metrics (kind, hour, key, count, failed, total_ms, max_ms, extra, times) SELECT 'request', ?, 'GET /' || i, 1, 0, 1000 + i, 1, 0, x'' FROM n`, time.Now().Truncate(time.Hour).UnixMilli()); err != nil {
		t.Fatal(err)
	}
	if _, err := s.store.Exec("INSERT INTO metrics (kind, hour, key, count, failed, total_ms, max_ms, extra, times) VALUES ('request', ?, ?, 7, 0, 9999, 1, 0, x'')", time.Now().Truncate(time.Hour).UnixMilli(), metric.Rest); err != nil {
		t.Fatal(err)
	}
	s.wantWords("/requests", "237 requests", "Only the first 200 of 231 are here", "(other) There were too many different names")
	s.wantNo("/requests", "can have run more often")
	if _, err := s.store.Exec("UPDATE metrics SET total_ms = 1 WHERE key = ?", metric.Rest); err != nil {
		t.Fatal(err)
	}
	s.wantWords("/requests", "so one here can have run more often than it says")
	s.wantNo("/requests", "(other)")
}

func TestNumbersThatTakeTooLong(t *testing.T) {
	s := loggedIn(t)
	s.work("a", event.Request, "GET /a", 0, nil)
	s.namesTimeout = time.Nanosecond
	s.wantWords("/requests?last=month", "This took too long", "Choose a shorter time", "Last hour")
	s.wantNo("/requests?last=month", "0 requests", "None in this time")
	s.reader.Close()
	if a := s.get("/requests"); a.StatusCode != 500 {
		t.Errorf("without a database: %d", a.StatusCode)
	}
}

// Each range has what is in it, and the average is not the slowest.
func TestRangesAndAverages(t *testing.T) {
	s := loggedIn(t)
	for n, ms := range []float64{10, 20, 60} {
		s.work(fmt.Sprint(n), event.Request, "GET /now", 0, func(e *event.Event) { e.Ms = ms })
	}
	s.work("3h", event.Request, "GET /hours", 3*time.Hour, nil)
	s.work("3d", event.Request, "GET /days", 3*24*time.Hour, nil)
	s.work("20d", event.Request, "GET /weeks", 20*24*time.Hour, nil)
	s.wantWords("/requests", "GET /now 3 0 30 ms 60 ms 90 ms")
	for last, want := range map[string]int{"hour": 1, "day": 2, "week": 3, "month": 4} {
		if got := len(codes.FindAllString(s.get("/requests?last="+last).text, -1)); got != want {
			t.Errorf("last %s: %d routes, want %d", last, got, want)
		}
	}
}

var rows = regexp.MustCompile(`<a class="run" href="/\w+/([^"]*)">`)

// shown are the ids of a list.
func (s *site) shown(path string) string {
	s.t.Helper()
	a := s.get(path)
	if a.StatusCode != 200 {
		s.t.Errorf("%s: %d", path, a.StatusCode)
	}
	var ids []string
	for _, found := range rows.FindAllStringSubmatch(a.text, -1) {
		ids = append(ids, found[1])
	}
	return strings.Join(ids, " ")
}

func TestLatest(t *testing.T) {
	s := loggedIn(t)
	s.work("good", event.Request, "GET /a", time.Minute, func(e *event.Event) {
		e.Path, e.User, e.Queries = "/a", "42", []event.Query{{SQL: "a", N: 15}, {SQL: "b", N: 2}}
	})
	s.work("lost", event.Request, "GET /b/{id}", 2*time.Minute, func(e *event.Event) { e.Path, e.Status = "/b/7", 404 })
	s.work("broken", event.Request, "GET /b/{id}", 3*time.Minute, func(e *event.Event) { failed(e); e.DetailsDropped = true })
	s.work("job", event.Job, "SendMail", time.Minute, nil)
	s.work("reported", event.Request, "GET /c", 4*time.Minute, func(e *event.Event) {
		e.Errors, e.Queries, e.DetailsDropped = []event.Error{{Class: "E"}}, []event.Query{{SQL: "a", N: 1}}, true
	})

	for query, want := range map[string]string{"": "good lost broken reported", "?only=failed": "broken", "?only=slow": "broken", "?name=GET+%2Fb%2F%7Bid%7D": "lost broken",
		"?name=GET+%2Fb%2F%7Bid%7D&only=failed": "broken", "?name=GET+%2Fa&only=failed": "", "?name=GET+%2Fb": ""} {
		if got := s.shown("/requests/latest" + query); got != want {
			t.Errorf("%q: %q, want %q", query, got, want)
		}
	}
	s.wantWords("/requests/latest", "GET /a /a 200 12 ms 17 queries user 42", "GET /b/{id} /b/7 404 12 ms 0 queries", "503 3 s ? queries", "200 error 12 ms 1 + query", "The oldest request that is kept began")
	s.wantTexts("/requests/latest", `class="result loud">404`, `class="result wrong">503`, `class="took loud">3 s`)
	s.wantNo("/requests/latest", "Looked at", "Older requests", "Back to the newest", "SendMail")
	s.wantWords("/requests/latest?name=GET+%2Fa&only=failed", "None is like this", "Route: GET /a Show all")
	s.wantTexts("/requests/latest?name=GET+%2Fa&only=failed", `href="/requests/latest?only=failed">Show all`, `href="/requests/latest?name=GET&#43;%2Fa&amp;only=slow"`)
}

func TestLatestPagesHaveNoGaps(t *testing.T) {
	s := loggedIn(t)
	var want []string
	at := time.Now()
	for n := range 120 {
		id := fmt.Sprintf("r%03d", n)
		want = append([]string{id}, want...)
		s.work(id, event.Request, "GET /a", 0, func(e *event.Event) { e.Time = at.UnixMilli() - 1000 + int64(n/40) }) // many of the same millisecond
	}
	var got []string
	pages := 0
	for path := "/requests/latest"; path != ""; pages++ {
		got = append(got, strings.Fields(s.shown(path))...)
		page := s.get(path).text
		path = ""
		if found := regexp.MustCompile(`href="([^"]*)" rel="next"`).FindStringSubmatch(page); found != nil {
			path = html.UnescapeString(found[1])
		}
	}
	if !slices.Equal(got, want) || pages != 3 {
		t.Errorf("%d pages: %v", pages, got)
	}
	s.wantWords("/requests/latest?after=1-1", "No older ones", "Back to the newest")
}

func TestOlderKeepsTheFilters(t *testing.T) {
	s := loggedIn(t)
	for n := range latestOnPage + 1 {
		s.work(fmt.Sprint("bad", n), event.Request, "GET /a", time.Duration(n+1)*time.Minute, failed)
	}
	s.work("good", event.Request, "GET /a", 2*time.Hour, nil)
	s.work("other", event.Request, "GET /b", 2*time.Hour, failed)
	for _, only := range []string{onlyFailed, onlySlow} {
		found := regexp.MustCompile(`href="([^"]*)" rel="next"`).FindStringSubmatch(s.get("/requests/latest?name=GET+%2Fa&only=" + only).text)
		if found == nil {
			t.Fatalf("%s: no older ones", only)
		}
		if got, want := s.shown(html.UnescapeString(found[1])), fmt.Sprint("bad", latestOnPage); got != want {
			t.Errorf("%s: the next page has %q, want %s", only, got, want)
		}
	}
}

func TestEachDayHasItsTitle(t *testing.T) {
	at := time.Date(2027, 1, 2, 0, 0, 5, 0, time.UTC)
	list := []trace.Summary{{Position: trace.Position{Time: at}}, {Position: trace.Position{Time: at.Add(-time.Second)}}, {Position: trace.Position{Time: at.Add(-time.Minute)}}}
	days := byDay(list, sections[0])
	if len(days) != 2 || days[0].Title != "2 January 2027 (UTC)" || len(days[0].Rows) != 2 || days[1].Title != "1 January 2027 (UTC)" || len(days[1].Rows) != 1 {
		t.Errorf("got %+v", days)
	}
}

// More than a search looks at, and the one that is looked for is behind all of them.
func TestASearchThatStopsSaysSo(t *testing.T) {
	s := loggedIn(t)
	s.work("rare", event.Request, "GET /rare", 26*time.Hour, nil)
	if _, err := s.store.Exec(`WITH n (i) AS (VALUES (1) UNION ALL SELECT i + 1 FROM n WHERE i < 10200)
		INSERT INTO events (kind, message_id, time, data) SELECT 'request', i, ? - i, '{"name":"GET /often","outcome":"ok","status":200,"ms":1}' FROM n`, time.Now().UnixMilli()); err != nil {
		t.Fatal(err)
	}
	const path = "/requests/latest?name=GET+%2Frare"
	// How many is not checked here: a slow machine stops at the time limit.
	s.wantWords(path, "Looked at", "requests, from the newest back to", "and none is like this. There can be more before that", "By the numbers of each hour, look at the one from", "Look further back")
	s.wantNo("/requests/latest", "Looked at")
	follow := func(page, link string) string {
		found := regexp.MustCompile(link).FindStringSubmatch(s.get(page).text)
		if found == nil {
			t.Fatalf("no %s in %s", link, page)
		}
		return html.UnescapeString(found[1])
	}
	if got := s.shown(follow(path, `href="([^"]*)">Go there`)); got != "rare" {
		t.Errorf("the hint leads to %q", got)
	}
	further, pages := path, 0
	for s.shown(further) == "" && pages < 100 {
		further, pages = follow(further, `href="([^"]*)" rel="next"`), pages+1
	}
	if got := s.shown(further); got != "rare" {
		t.Errorf("going on %d times leads to %q", pages, got)
	}
	s.hintTimeout = time.Nanosecond
	s.wantWords(path, "Looked at", "Look further back")
	s.wantNo(path, "By the numbers")
	s.hintTimeout = hintTimeout
	// The numbers stay when the request is deleted. They must not send anybody to nothing.
	if _, err := s.store.Exec("DELETE FROM events WHERE message_id = 'rare'"); err != nil {
		t.Fatal(err)
	}
	s.wantNo(path, "By the numbers")
}

func TestPageOfARequest(t *testing.T) {
	s := loggedIn(t)
	s.put(failedRequest())
	s.put(browserError())
	s.work("job", event.Job, "SendMail", 0, func(e *event.Event) { e.Trace = traceID })
	s.wantWords("/requests/a1", "GET /orders/{id}", "/orders/7", "Result 500", "Took 84 ms", "Queries 17 in 1.03 s", "Error "+`App\PaymentDeclined The card was declined`, "Gateway::charge app/Gateway.php:88",
		"Caused by TimeoutError", "User 42", "Release 1.4.0", `"card": "[redacted]"`, "log warning: stock is low", "select * from items where order_id = ? repeated 15 2 ms 30 ms",
		"In the browser TypeError total is undefined 2 s after", "On the server SendMail ok after 12 ms")
	s.wantNo("/requests/a1", "can be missing", "no issue", "keeps only its newest")

	// To its issue and back, to its job, and to the others of its route.
	page := s.get("/requests/a1").text
	issue := regexp.MustCompile(`<h3><a href="([^"]*)"><bdi class="code" dir="ltr">App\\PaymentDeclined`).FindStringSubmatch(page)
	if issue == nil {
		t.Fatalf("no link to the issue:\n%s", page)
	}
	s.wantTexts(issue[1], `<dd class="code"><a href="/requests/a1"><bdi>GET /orders/{id}`)
	s.wantTexts("/requests/a1", `<a href="/jobs/job"><bdi class="code">SendMail`, `href="/requests/latest?name=GET`)
	s.wantTexts(s.address("TypeError"), `On the server: <a href="/requests/a1">`, `<a href="/jobs/job">`)
	s.wantTexts("/jobs/job", "App\\PaymentDeclined")

	for _, path := range []string{"/requests/x", "/jobs/a1", "/requests/job", "/requests/b1"} {
		if a := s.get(path); a.StatusCode != 404 {
			t.Errorf("%s: %d", path, a.StatusCode)
		}
	}
	s.wantTexts("/requests/x", "Not here any more")
}

func TestErrorsOfARequestThatTheirIssueDoesNotKeep(t *testing.T) {
	s := loggedIn(t)
	e := failedRequest()
	e.DetailsDropped = true
	s.put(e)
	if _, err := s.store.Exec("DELETE FROM events WHERE kind = 'occurrence'"); err != nil {
		t.Fatal(err)
	}
	s.wantWords("/requests/a1", "this one is not among them any more", "so more errors can be missing here", "Queries 17 or more in 1.03 s")
	s.wantTexts("/requests/a1", `<h3><a href="`+s.address(`App\PaymentDeclined`)+`">`)
	s.work("silent", event.Request, "GET /a", 0, failed)
	s.wantWords("/requests/silent", "It failed, and no error was recorded", "Queries None", "It came without a trace", "Nothing was sent")
	s.work("good", event.Request, "GET /a", 0, nil)
	s.wantNo("/requests/good", "Error")
}

func TestEveryKindHasItsPages(t *testing.T) {
	s := loggedIn(t)
	s.wantTexts(connectionsPath, `class="logo" href="/"`, `href="/?view=overview">Overview`, `href="/?view=issues">Issues`, `href="/?view=explore">Explore`,
		`href="/?view=performance">Performance`, `href="/?view=jobs">Jobs`, `href="/backup">Backup`, `href="/ai">AI`, `href="/connections" aria-current="page">`)
	s.work("job", event.Job, "App\\Jobs\\SendMail", time.Minute, failed)
	s.work("command", event.Command, "orders:clean", time.Minute, nil)
	s.work("cron", event.Cron, "orders:clean", time.Minute, func(e *event.Event) { e.Outcome, e.Ms = event.Skipped, 0 }) // it has no numbers

	s.wantWords("/jobs", "1 job, 1 failed", "By job", `App\Jobs\SendMail 1 1 3 s 3 s 3 s`)
	s.wantWords("/jobs/latest", `App\Jobs\SendMail failed 3 s`)
	s.wantWords("/jobs/job", "Result failed", "About this job", "Latest like this")
	s.wantWords("/commands/latest", "orders:clean ok 12 ms")
	s.wantWords("/cron", "No cron run was counted yet", "did not run is not counted: Latest has those")
	s.wantWords("/cron/latest", "orders:clean did not run")
	s.wantWords("/cron/cron", "Result did not run", "Cron run orders:clean")
}

func TestEveryExampleHasAWorkPage(t *testing.T) {
	s := loggedIn(t)
	paths, err := filepath.Glob("../../../protocol/valid/*.json")
	if err != nil || len(paths) == 0 {
		t.Fatalf("no examples: %v", err)
	}
	for _, path := range paths {
		line, err := os.ReadFile(path)
		if err != nil {
			t.Fatal(err)
		}
		e, err := event.Parse(line)
		if err != nil {
			t.Fatal(err)
		}
		s.put(e)
		if address := pageOf(e); address != "" {
			s.wantWords(address, "What happened", "Same trace")
		}
	}
	for _, one := range sections {
		if s.shown(one.Path+"/latest") == "" {
			t.Errorf("no %s", one.Title)
		}
	}
}

func TestHostileRequest(t *testing.T) {
	s := loggedIn(t)
	hostile := "</pre></details></a><script>alert(1)</script>\"'\x00\u202e{{.}}&only=failed#?"
	e := failedRequest()
	e.Time = time.Now().UnixMilli()
	e.Name, e.Path, e.User = hostile, "javascript:alert(1)"+hostile, hostile
	e.Errors[0].Class, e.Errors[0].Message = hostile, hostile
	s.put(e)
	latest := "/requests/latest?name=" + url.QueryEscape(hostile)
	for _, path := range []string{"/requests", "/requests/latest", latest, "/requests/a1", s.address(hostile)} {
		page := s.get(path).text
		if strings.Contains(page, "<script") || strings.Contains(page, "\x00") || strings.Contains(page, `href="javascript`) || strings.Count(page, "<a ") != strings.Count(page, "</a>") || strings.Count(page, "<pre") != strings.Count(page, "</pre>") {
			t.Errorf("%s is not escaped:\n%s", path, page)
		}
	}
	// The whole name comes back from the address.
	found := regexp.MustCompile(`<td><a href="([^"]*)"`).FindStringSubmatch(s.get("/requests").text)
	if found == nil || s.shown(html.UnescapeString(found[1])) != "a1" {
		t.Errorf("the route leads to %q", found)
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
	s.wantWords(path, "Looked at 1 request,", "Look further back")
}
