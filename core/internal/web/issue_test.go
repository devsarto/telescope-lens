package web

import (
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"testing"
	"time"

	"lensd/internal/event"
	"lensd/internal/issue"
)

const traceID = "4bf92f3577b34da6a3ce929d0e0e4736"

func ref(n int) *int { return &n }

// began is read once, so that the time between two messages is always the same.
var began = time.Now().Add(-time.Minute)

func failedRequest() event.Event {
	return event.Event{ID: "a1", Kind: event.Request, Time: began.UnixMilli(), Trace: traceID,
		App: event.App{Release: "1.4.0", Environment: "production", SDK: event.SDK{Name: "lens-laravel", Version: "2"}}, Name: "GET /orders/{id}", Path: "/orders/7",
		Outcome: event.Failed, Status: 500, Ms: 84.21, User: "42", Input: []byte(`{"coupon":"SPRING","card":"[redacted]"}`),
		Errors: []event.Error{
			{Class: `App\PaymentDeclined`, Message: "The card was declined", Frames: []event.Frame{
				{File: "app/Gateway.php", Line: 88, Function: "Gateway::charge", InApp: true},
				{File: "vendor/http/Client.php", Line: 310, Function: "Client::send"}, {File: "vendor/http/Pool.php", Line: 3, Function: "Pool::run"},
				{File: "app/Checkout.php", Line: 41, Function: "Checkout::pay", InApp: true}}},
			{Class: "TimeoutError", Message: "no answer", Cause: true, Frames: []event.Frame{{Function: "fsockopen"}}}},
		Queries: []event.Query{{SQL: "select * from orders where id = ?", N: 1, Ms: 0.42}, {SQL: "select * from items where order_id = ?", N: 15, Ms: 30}, {SQL: "select sleep(1)", N: 1, Ms: 1000}},
		Timeline: []event.Step{{Type: event.StepQuery, At: 3.1, Ms: 0.42, Ref: ref(0)}, {Type: "log", At: 7.5, Text: "warning: stock is low"},
			{Type: event.StepError, At: 70.2, Ref: ref(0)}, {Type: "http", At: 80, Text: "GET https://api.example.com/rates 200"}}}
}

func browserError() event.Event {
	return event.Event{ID: "b1", Kind: event.Failure, Time: began.Add(2 * time.Second).UnixMilli(), Trace: traceID, Path: "/checkout",
		App:      event.App{SDK: event.SDK{Name: "sentry.javascript.browser", Version: "11"}},
		Errors:   []event.Error{{Class: "TypeError", Message: "total is undefined", Frames: []event.Frame{{File: "https://shop.example.com/app.js", Line: 1, Column: 900, Function: "pay", InApp: true}}}},
		Timeline: []event.Step{{Type: "click", At: -1500, Text: "button#pay"}}}
}

// address finds the issue of a class.
func (s *site) address(class string) string {
	s.t.Helper()
	list, err := s.issues.List(s.t.Context(), issue.Open, issue.Position{}, 100)
	if err != nil {
		s.t.Fatal(err)
	}
	for _, one := range list {
		if one.Class == class {
			return fmt.Sprintf("/issues/%d", one.ID)
		}
	}
	s.t.Fatalf("no issue of %s", class)
	return ""
}

func TestIssueOfARequest(t *testing.T) {
	s := loggedIn(t)
	e := failedRequest()
	e.App.Commit = strings.Repeat("ab", 20)
	s.put(e)
	one := s.ask("GET", s.address(`App\PaymentDeclined`), "", 200)
	for _, want := range []struct {
		value any
		path  []any
	}{
		{"The card was declined", []any{"message"}}, {1, []any{"occurrences"}}, {"GET /orders/{id}", []any{"culprit"}}, {"1.4.0", []any{"last_release"}}, {e.App.Commit, []any{"sample", "commit"}}, {"production", []any{"environment"}},
		{"app/Gateway.php", []any{"sample", "frames", 0, "file"}}, {88, []any{"sample", "frames", 0, "line"}}, {"Gateway@charge", []any{"sample", "frames", 0, "symbol"}},
		{true, []any{"sample", "frames", 3, "in_app"}}, {false, []any{"sample", "frames", 1, "in_app"}}, {4, []any{"sample", "frames_total"}},
		{"TimeoutError", []any{"sample", "chain", 0, "class"}}, {"no answer", []any{"sample", "chain", 0, "message"}},
		{500, []any{"sample", "request", "status"}}, {"42", []any{"sample", "user_id"}},
		{"select * from orders where id = ?", []any{"sample", "breadcrumbs", 0, "message"}}, {0.4, []any{"sample", "breadcrumbs", 0, "data", "ms"}},
		{"warning: stock is low", []any{"sample", "breadcrumbs", 1, "message"}}, {"PaymentDeclined: The card was declined", []any{"sample", "breadcrumbs", 2, "message"}},
	} {
		wantAt(t, one, want.value, want.path...)
	}
	if crumbs := at(t, one, "sample", "breadcrumbs").([]any); len(crumbs) != 3 {
		t.Errorf("what came after the error is among what led to it: %v", crumbs)
	}
}

// The page of an issue comes whatever was deleted or never sent.
func TestWhatIsMissingCostsNoPage(t *testing.T) {
	s := loggedIn(t)
	s.put(failedRequest())
	if _, err := s.store.Exec("DELETE FROM events WHERE kind = 'request'"); err != nil {
		t.Fatal(err)
	}
	one := s.ask("GET", s.address(`App\PaymentDeclined`), "", 200)
	wantAt(t, one, false, "events", 0, "in_telescope")
	wantAt(t, one, "app/Gateway.php", "sample", "frames", 0, "file")
	wantAt(t, one, "Nothing else that is kept has the same trace.", "related", "note")

	s.put(event.Event{ID: "c", Kind: event.Failure, Time: time.Now().UnixMilli(), Errors: []event.Error{{Class: "Bare"}}})
	bare := s.ask("GET", s.address("Bare"), "", 200)
	wantAt(t, bare, 0, "sample", "frames_total")
	wantAt(t, bare, "It came without a trace, so nothing else can be linked to it.", "related", "note")

	if _, err := s.store.Exec("DELETE FROM events"); err != nil {
		t.Fatal(err)
	}
	gone := s.ask("GET", s.address("Bare"), "", 200)
	wantAt(t, gone, nil, "sample")
	wantAt(t, gone, 1, "occurrences")
	for _, bad := range []string{"0", "x", "-1", "99999999999999999999"} {
		s.ask("GET", "/issues/"+bad, "", 404)
	}
}

// It should not be possible, but one bad row must not cost the page.
func TestAnOccurrenceWithoutErrors(t *testing.T) {
	s := loggedIn(t)
	s.put(failedRequest())
	s.put(browserError())
	if _, err := s.store.Exec("UPDATE events SET data = json_remove(data, '$.errors') WHERE kind = 'occurrence'"); err != nil {
		t.Fatal(err)
	}
	wantAt(t, s.ask("GET", s.address(`App\PaymentDeclined`), "", 200), 0, "sample", "frames_total")
	wantAt(t, s.ask("GET", s.address("TypeError"), "", 200), "(no name)", "related", "links", 0, "title")
}

// The examples of the message format are all that an SDK may send.
func TestEveryExampleHasItsPages(t *testing.T) {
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
		if typesOfKinds[e.Kind] != "" {
			wantAt(t, s.ask("GET", "/entries/"+e.ID, "", 200), typesOfKinds[e.Kind], "entry", "type")
			s.ask("GET", "/sequence?batch_id="+e.ID, "", 200)
		}
	}
	list, err := s.issues.List(t.Context(), issue.Open, issue.Position{}, 100)
	if err != nil || len(list) < 3 {
		t.Fatalf("%d issues %v", len(list), err)
	}
	for _, one := range list {
		s.ask("GET", fmt.Sprintf("/issues/%d", one.ID), "", 200)
	}
}

// What an application sends comes as it is, in an answer that no browser takes for a page.
func TestHostileText(t *testing.T) {
	s := loggedIn(t)
	hostile := "</pre></details><script>alert(1)</script>\"'\x00\u202e{{.}}"
	e := failedRequest()
	e.ID = fmt.Sprintf("%032x", 5)
	e.Name, e.Path, e.User, e.App.Release, e.App.Environment, e.App.SDK.Name = hostile, hostile, hostile, hostile, hostile, hostile
	e.Input = []byte(`{"</pre><script>alert(1)</script>":"\u202e"}`)
	e.Errors[0] = event.Error{Class: hostile, Message: hostile, Frames: []event.Frame{{File: hostile, Function: hostile, InApp: true}}}
	e.Queries[0].SQL = hostile
	e.Timeline[1] = event.Step{Type: event.StepType(hostile), Text: hostile}
	s.put(e)
	wantAt(t, s.ask("GET", s.address(hostile), "", 200), hostile, "message")
	wantAt(t, s.ask("GET", "/entries?type=request", "", 200), hostile, "entries", 0, "content", "uri")
	for _, path := range []string{s.address(hostile), "/issues", "/entries", "/entries/" + e.ID, "/overview", "/queries", "/performance", "/releases", "/sequence?batch_id=" + e.ID} {
		a := s.get(apiPath + path)
		if a.StatusCode != 200 || !strings.HasPrefix(a.Header.Get("Content-Type"), "application/json") || a.Header.Get("X-Content-Type-Options") != "nosniff" {
			t.Errorf("%s: %d as %q", path, a.StatusCode, a.Header.Get("Content-Type"))
		}
	}
}

// The page's own markup comes from two places, and both take the markup out of what they get. Alpine would run what it
// finds in an attribute, whatever the Content-Security-Policy says.
func TestThePageInsertsNoMarkupOfOthers(t *testing.T) {
	page, err := appFiles.ReadFile("app/page.html")
	if err != nil {
		t.Fatal(err)
	}
	for _, found := range regexp.MustCompile(`x-html="([^"]*)"`).FindAllSubmatch(page, -1) {
		if text := string(found[1]); text != "row.main" && !strings.HasPrefix(text, "renderMarkdown(") {
			t.Errorf("x-html has %s", text)
		}
	}
	script, err := appFiles.ReadFile("app/page.js")
	if err != nil {
		t.Fatal(err)
	}
	rows := regexp.MustCompile("main: `([^`]*)`").FindAllSubmatch(script, -1)
	if len(rows) == 0 {
		t.Error("no row.main: this test looks in the wrong place")
	}
	for _, row := range rows {
		if strings.Count(string(row[1]), "${") != strings.Count(string(row[1]), "${this.escapeHtml(") {
			t.Errorf("not escaped: %s", row[1])
		}
	}
	for _, function := range []string{"renderMarkdown(src)", "inlineMd(s)"} {
		_, body, _ := strings.Cut(string(script), "        "+function+" {")
		body, _, _ = strings.Cut(body, "\n        },")
		if !strings.Contains(body, "replace(/</g, '&lt;')") {
			t.Errorf("%s does not escape", function)
		}
		for _, put := range regexp.MustCompile(`\$\{([^}]*)\}`).FindAllStringSubmatch(body, -1) {
			if !strings.HasPrefix(put[1], "esc(") && !strings.HasPrefix(put[1], "this.inlineMd(") && put[1] != "lvl + 3" {
				t.Errorf("%s puts in %s", function, put[1])
			}
		}
	}
}

// request is one of the trace that began some time from the browser's error.
func request(id, name string, from time.Duration, outcome event.Outcome) event.Event {
	e := failedRequest()
	e.ID, e.Name, e.Time, e.Outcome = id, name, began.Add(2*time.Second+from).UnixMilli(), outcome
	if outcome == event.OK {
		e.Status, e.Errors, e.Timeline = 200, nil, nil
	}
	return e
}

// A page that stays open has one trace for all it does: the request just before the error is the one that matters.
func TestTheRequestBehindABrowserError(t *testing.T) {
	another := browserError()
	another.ID, another.Time, another.Errors[0].Class = "b2", another.Time-500, "RangeError"
	var later, many []event.Event // later ones are nearer than any before it
	for n := range linkedAtMost + 1 {
		later = append(later, request(fmt.Sprint("later", n), "GET /later", time.Duration(n+1)*time.Millisecond, event.Failed))
	}
	for n := range 40 {
		many = append(many, request(fmt.Sprint("many", n), "GET /page", time.Duration(n-30)*time.Second-500*time.Millisecond, event.Failed))
	}
	for name, test := range map[string]struct {
		others []event.Event
		want   string // empty: no request at all
	}{
		"a good one is nearer than one that failed long ago": {[]event.Event{request("a", "GET /old", -8*time.Hour, event.Failed), request("b", "POST /pay", -2*time.Second, event.OK)}, "b"},
		"one that failed shortly before":                     {[]event.Event{request("a", "GET /failed", -50*time.Second, event.Failed), request("b", "GET /good", -time.Second, event.OK)}, "a"},
		"one that failed over a minute before":               {[]event.Event{request("a", "GET /failed", -61*time.Second, event.Failed), request("b", "GET /good", -time.Second, event.OK)}, "b"},
		"only an old one":                                    {[]event.Event{request("a", "GET /old", -8*time.Hour, event.OK)}, "a"},
		"later ones, however many and near":                  {append(later, request("a", "GET /before", -5*time.Second, event.OK)), "a"},
		"only later ones":                                    {later, ""},
		"many, before and after":                             {many, "many30"},
		"another error in the browser":                       {[]event.Event{another}, ""},
	} {
		t.Run(name, func(t *testing.T) {
			s := loggedIn(t)
			for _, e := range test.others {
				s.put(e)
			}
			s.put(browserError())
			links := at(t, s.ask("GET", s.address("TypeError"), "", 200), "related", "links").([]any)
			if len(links) > 2*linkedAtMost+2 {
				t.Errorf("%d links", len(links))
			}
			got := ""
			for _, l := range links {
				if at(t, l, "is_behind") == true {
					got += fmt.Sprint(at(t, l, "batch_id"))
				}
			}
			if got != test.want {
				t.Errorf("%q is behind it, want %q, of %v", got, test.want, links)
			}
		})
	}
}

func TestLinksThatAreLeftOutAreCounted(t *testing.T) {
	s := loggedIn(t)
	note := func() string { return fmt.Sprint(at(t, s.ask("GET", s.address("Error0"), "", 200), "related", "note")) }
	for n := range linkedAtMost + 4 {
		e := failedRequest()
		e.ID, e.Time = fmt.Sprint(n), e.Time-int64(n)
		e.Errors[0].Class = fmt.Sprint("Error", n)
		e.Queries, e.Timeline = nil, nil
		s.put(e)
		if n == linkedAtMost-2 && note() != "" {
			t.Errorf("nothing is left out yet: %s", note())
		}
	}
	if got := note(); got != "Errors of this trace that are not shown: 3. Of its requests and jobs, only the 10 nearest in time are looked at." {
		t.Errorf("got %s", got)
	}
}

func TestIsBrowserSDK(t *testing.T) {
	for name, want := range map[string]bool{
		"sentry.javascript.browser": true, "sentry.javascript.react": true, "sentry.javascript.vue": true, "sentry.javascript.nextjs": true,
		"sentry.javascript.node": false, "sentry.javascript.node-core": false, "sentry.javascript.nestjs": false, "sentry.javascript.bun": false,
		"sentry.javascript.deno": false, "sentry.javascript.cloudflare": false, "sentry.javascript.vercel-edge": false, "sentry.javascript.aws-serverless": false,
		"sentry.php.laravel": false, "sentry.python": false, "lens-laravel": false, "unknown": false, "": false,
	} {
		if got := isBrowserSDK(name); got != want {
			t.Errorf("%q: %v", name, got)
		}
	}
}

// Two functions threw the same class with the same message: what led to each ends at its own.
func TestWhatLedToTheRightError(t *testing.T) {
	s := loggedIn(t)
	e := failedRequest()
	e.Errors = []event.Error{
		{Class: "Same", Message: "same", Frames: []event.Frame{{File: "app/A.php", Line: 1, Function: "A::run", InApp: true}}},
		{Class: "Same", Message: "same", Frames: []event.Frame{{File: "app/B.php", Line: 2, Function: "B::run", InApp: true}}}}
	e.Timeline = []event.Step{{Type: event.StepError, At: 1, Ref: ref(0)}, {Type: event.StepError, At: 2, Ref: ref(1)}}
	e.Queries = nil // one of them runs so often that it would be an issue too
	s.put(e)
	list, err := s.issues.List(t.Context(), issue.Open, issue.Position{}, 10)
	if err != nil || len(list) != 2 {
		t.Fatalf("%d issues %v", len(list), err)
	}
	for _, one := range list {
		want := map[string]int{"app/A.php:1": 1, "app/B.php:2": 2}[one.Place]
		if crumbs := at(t, s.ask("GET", fmt.Sprintf("/issues/%d", one.ID), "", 200), "sample", "breadcrumbs").([]any); len(crumbs) != want {
			t.Errorf("%s: %d steps, want %d", one.Place, len(crumbs), want)
		}
	}
}

// A line in the log is an issue by its wording, with its own level, and what came after it did not lead to it.
func TestALineInTheLog(t *testing.T) {
	s := loggedIn(t)
	for n, order := range []string{"4812", "77"} {
		s.work(fmt.Sprintf("%032x", n+1), event.Request, "POST /pay", time.Duration(2-n)*time.Minute, func(e *event.Event) {
			e.Outcome, e.Status, e.App.SDK.Name = event.Failed, 500, "lens-laravel"
			e.Errors = []event.Error{{Class: "log.critical", Message: "Order " + order + " failed", Frames: []event.Frame{{File: "app/Pay.php", Line: 7, InApp: true}}}}
			e.Timeline = []event.Step{{Type: "log", Text: "info: begins"}, {Type: "log", Text: "critical: Order " + order + " failed"}, {Type: "log", Text: "info: goes on"}}
		})
	}
	list := s.ask("GET", "/issues?status=unresolved&type=log", "", 200)
	wantAt(t, list, 1, "total")
	for name, want := range map[string]any{"type": "log", "level": "critical", "handled": true, "occurrences": 2, "short_class": "log.critical", "exception_class": "log.critical", "file": "app/Pay.php", "message": "Order 77 failed"} {
		wantAt(t, list, want, "issues", 0, name)
	}
	one := s.ask("GET", s.address("log.critical"), "", 200)
	if crumbs := at(t, one, "sample", "breadcrumbs").([]any); len(crumbs) != 2 {
		t.Errorf("%v", crumbs)
	}
	if source := fmt.Sprint(at(t, s.ask("GET", s.address("log.critical")+"/test", "", 200), "source")); !strings.Contains(source, "nothing throws") || strings.Contains(source, "assertNotReported") {
		t.Error(source)
	}
}

// An error that happened before its issue was resolved, and arrives after that, does not open it again.
func TestResolvedNow(t *testing.T) {
	s := loggedIn(t)
	s.happen("Failure", "", 2*time.Minute)
	path := s.address("Failure")
	s.ask("POST", path+"/status", `{"status":"resolved"}`, 200)
	s.happen("Failure", "", time.Minute)
	one := s.ask("GET", path, "", 200)
	wantAt(t, one, "resolved", "status")
	wantAt(t, one, 2, "occurrences")
}

// With a source map the page shows the lines around the place, and nothing is said about maps.
func TestPlaceFromASourceMap(t *testing.T) {
	s := loggedIn(t)
	e := browserError()
	e.Errors[0].Frames = []event.Frame{{File: "node_modules/table/index.js", Line: 3, Column: 1, Function: "sort"},
		{File: "resources/js/checkout.ts", Line: 9, Column: 12, Function: "pay", InApp: true, CodeFrom: 8, Code: "\tpay(order) {\n\t\treturn order.total;\n\t}"}}
	s.put(e)
	one := s.ask("GET", s.address("TypeError"), "", 200)
	wantAt(t, one, "resources/js/checkout.ts", "sample", "frames", 1, "file")
	wantAt(t, one, "pay", "sample", "frames", 1, "symbol")
	wantAt(t, one, "\t\treturn order.total;", "sample", "line_preview", "9")
	wantAt(t, one, "", "sample", "frames_hint")
}

func TestWhyAPlaceIsNotFromASourceMap(t *testing.T) {
	for reason, want := range map[event.NoMap]string{
		event.NoMapThere:      `had no source map for it when the error came: run "lensd maps" after each build`,
		event.NoMapSurelyFits: `cannot be sure that its source map for this name is from the same build: the scripts need a hash in their names that Lens knows, or a page on the same host`,
		event.MapEndsBefore:   "it is not in the script that Lens has the source map for, or the browser gave no exact place: make sure that nothing changes the scripts",
		event.MapHasNoPlace:   "its source map says nothing about it",
		event.MapNotReadable:  "could not read its source map: the log of lensd says why",
		"":                    "",
	} {
		s := loggedIn(t)
		e := browserError()
		e.Errors[0].Frames[0].NoMap = reason
		s.put(e)
		hint := fmt.Sprint(at(t, s.ask("GET", s.address("TypeError"), "", 200), "sample", "frames_hint"))
		if !strings.Contains(hint, want) || strings.Contains(hint, "This is the place in the script") != (reason != "") {
			t.Errorf("%q: %s", reason, hint)
		}
	}
}

func TestTook(t *testing.T) {
	for ms, want := range map[float64]string{0: "0 ms", 0.426: "0.43 ms", 84.21: "84 ms", 1030: "1.03 s", 59_990: "59.99 s", 3_723_000: "1h2m3s"} {
		if got := took(ms); got != want {
			t.Errorf("%v: %s, want %s", ms, got, want)
		}
	}
}
