package web

import (
	"fmt"
	"html"
	"net/url"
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

var (
	tags   = regexp.MustCompile(`<[^>]*>`)
	spaces = regexp.MustCompile(`\s+`)
)

// words is the text of a page as somebody reads it.
func words(page string) string {
	return spaces.ReplaceAllString(html.UnescapeString(tags.ReplaceAllString(page, " ")), " ")
}

func (s *site) wantWords(path string, want ...string) {
	s.t.Helper()
	a := s.get(path)
	page := words(a.text)
	if a.StatusCode != 200 {
		s.t.Errorf("%s: %d", path, a.StatusCode)
	}
	for _, text := range want {
		if !strings.Contains(page, text) {
			s.t.Errorf("%s: no %q in\n%s", path, text, page)
		}
	}
}

func TestIssueOfARequest(t *testing.T) {
	s := loggedIn(t)
	s.put(failedRequest())
	s.put(browserError())
	s.wantWords(s.address(`App\PaymentDeclined`),
		"The card was declined", "1 time", "The only error that is kept",
		"Gateway::charge app/Gateway.php:88", "2 calls outside your code", "Checkout::pay", "Caused by TimeoutError", "no answer", "fsockopen part of the language",
		"Request GET /orders/{id}", "Path /orders/7", "Status 500", "Took 84 ms", "User 42", "Release 1.4.0", "Environment production", `"card": "[redacted]"`,
		"3.1 ms query select * from orders where id = ? 0.42 ms", "log warning: stock is low", `70 ms error App\PaymentDeclined: The card was declined`, "GET https://api.example.com/rates 200",
		"17 in 1.03 s", "select * from items where order_id = ? repeated 15 2 ms 30 ms", "select sleep(1) slow 1 1 s",
		"In the browser TypeError total is undefined 2 s after")
}

func TestIssueOfABrowser(t *testing.T) {
	s := loggedIn(t)
	s.put(failedRequest())
	s.put(browserError())
	path := s.address("TypeError")
	s.wantWords(path, "total is undefined", "Calls in the browser", "pay https://shop.example.com/app.js:1:900", "Path /checkout", "In a visitor's browser",
		"-1.5 s click button#pay", `On the server App\PaymentDeclined The card was declined 2 s before`,
		"On the server: GET /orders/{id}", "500 after 84 ms", "warning: stock is low", "select sleep(1)")
	// The two issues lead to each other.
	for _, class := range []string{"TypeError", `App\PaymentDeclined`} {
		found := regexp.MustCompile(`<span class="what"><a href="([^"]*)"`).FindStringSubmatch(s.get(s.address(class)).text)
		if found == nil {
			t.Fatalf("%s has no link", class)
		}
		if a := s.get(html.UnescapeString(found[1])); a.StatusCode != 200 || strings.HasPrefix(found[1], s.address(class)+"?") {
			t.Errorf("%s leads to %s: %d", class, found[1], a.StatusCode)
		}
	}
}

// The request went well: there is no error to link, but its timeline helps.
func TestBrowserErrorAfterAGoodRequest(t *testing.T) {
	s := loggedIn(t)
	request := failedRequest()
	request.Errors, request.Outcome, request.Status = nil, event.OK, 200
	request.Timeline = request.Timeline[:2]
	s.put(request)
	s.put(browserError())
	s.wantWords(s.address("TypeError"), "On the server GET /orders/{id} 200 after 84 ms", "On the server: GET /orders/{id}", "warning: stock is low")
}

func TestWhatIsMissingIsSaid(t *testing.T) {
	s := loggedIn(t)
	s.put(failedRequest())
	if _, err := s.store.Exec("DELETE FROM events WHERE kind = 'request'"); err != nil {
		t.Fatal(err)
	}
	s.wantWords(s.address(`App\PaymentDeclined`), "The request itself was deleted", "Request GET /orders/{id}", "deleted with the message", "Nothing else that is kept has the same trace")

	bare := event.Event{ID: "c", Kind: event.Failure, Time: time.Now().UnixMilli(), Errors: []event.Error{{Class: "Bare"}}}
	s.put(bare)
	s.wantWords(s.address("Bare"), "It has no message", "It came without its calls", "Outside a request", "came without a trace", "Nothing was recorded")

	dropped := failedRequest()
	dropped.ID, dropped.Errors[0].Class, dropped.DetailsDropped = "d", "Dropped", true
	dropped.Timeline, dropped.Queries, dropped.Input = nil, nil, nil
	s.put(dropped)
	s.wantWords(s.address("Dropped"), "left out, because the message was too large", "It can have been too large")

	if _, err := s.store.Exec("DELETE FROM events"); err != nil {
		t.Fatal(err)
	}
	s.wantWords(s.address("Bare"), "No single error of this issue is kept")
}

func TestOlderAndNewer(t *testing.T) {
	s := loggedIn(t)
	for n := range 3 {
		s.happen("Failure", fmt.Sprintf("try %d", n), time.Duration(10-n)*time.Minute)
	}
	path := s.address("Failure")
	beside := func(rel string) string {
		found := regexp.MustCompile(`href="([^"]*)" rel="` + rel + `"`).FindStringSubmatch(s.get(path).text)
		if found == nil {
			return ""
		}
		return html.UnescapeString(found[1])
	}
	for _, text := range []string{"try 2", "try 1", "try 0"} {
		s.wantWords(path, text)
		if older := beside("next"); older != "" {
			path = older
		} else if text != "try 0" {
			t.Fatalf("nothing older than %q", text)
		}
	}
	if newer := beside("prev"); newer == "" {
		t.Error("nothing newer than the oldest")
	} else {
		s.wantWords(newer, "try 1", "Number 2 of the 3 errors")
	}
	for _, bad := range []string{"/issues/0", "/issues/x", "/issues/99999999999999999999", s.address("Failure") + "?error=9999", s.address("Failure") + "?error=x"} {
		if a := s.get(bad); a.StatusCode != 404 {
			t.Errorf("%s: %d", bad, a.StatusCode)
		}
	}
}

func TestResolveAndOpenAgain(t *testing.T) {
	s := loggedIn(t)
	s.happen("Failure", "", time.Minute)
	path := s.address("Failure")
	press := func(what string) {
		t.Helper()
		if a := s.send("POST", path+what, url.Values{}); a.StatusCode != 303 || a.Header.Get("Location") != path {
			t.Errorf("%s: %d to %q", what, a.StatusCode, a.Header.Get("Location"))
		}
	}
	press("/resolve")
	s.wantWords(path, "Status Resolved", "Open again")
	press("/reopen")
	s.wantWords(path, "Status Open", "Resolve")
	if a := s.send("POST", "/issues/999/resolve", url.Values{}); a.StatusCode != 404 {
		t.Errorf("another issue: %d", a.StatusCode)
	}
	if a := s.get(path + "/resolve"); a.StatusCode != 404 {
		t.Errorf("a link can resolve: %d", a.StatusCode)
	}
	s.cookie = nil
	s.wantOut(s.send("POST", path+"/resolve", url.Values{}))
	s.login()
	s.wantWords(path, "Status Open")
}

func TestHostileIssue(t *testing.T) {
	s := loggedIn(t)
	hostile := "</pre></details><script>alert(1)</script>\"'\x00\u202e{{.}}"
	e := failedRequest()
	e.Name, e.Path, e.User, e.App.Release, e.App.Environment, e.App.SDK.Name = hostile, hostile, hostile, hostile, hostile, hostile
	e.Input = []byte(`{"</pre><script>alert(1)</script>":"\u202e"}`)
	e.Errors[0] = event.Error{Class: hostile, Message: hostile, Frames: []event.Frame{{File: hostile, Function: hostile, InApp: true}}}
	e.Queries[0].SQL = hostile
	e.Timeline[1] = event.Step{Type: event.StepType(hostile), Text: hostile}
	s.put(e)
	b := browserError()
	b.Errors[0].Message = hostile
	s.put(b)
	for _, class := range []string{hostile, "TypeError"} {
		page := s.get(s.address(class)).text
		if strings.Contains(page, "<script") || strings.Contains(page, "\x00") || strings.Count(page, "<details") != strings.Count(page, "</details>") || strings.Count(page, "<pre") != strings.Count(page, "</pre>") {
			t.Errorf("not escaped:\n%s", page)
		}
	}
}

// The examples of the message format are all that an SDK may send.
func TestEveryExampleHasAPage(t *testing.T) {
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
	}
	list, err := s.issues.List(t.Context(), issue.Open, issue.Position{}, 100)
	if err != nil || len(list) < 3 {
		t.Fatalf("%d issues %v", len(list), err)
	}
	for _, one := range list {
		s.wantWords(fmt.Sprintf("/issues/%d", one.ID), "Calls", "What happened")
	}
}

func TestLongListsAreFolded(t *testing.T) {
	s := loggedIn(t)
	e := failedRequest()
	e.Errors[0].Frames, e.Queries, e.Timeline = nil, nil, nil
	for n := range 100 {
		e.Errors[0].Frames = append(e.Errors[0].Frames, event.Frame{File: fmt.Sprint("f", n), InApp: true})
		e.Queries = append(e.Queries, event.Query{SQL: strings.Repeat("é", 200), N: 1})
		e.Timeline = append(e.Timeline, event.Step{Type: event.StepQuery, At: float64(n), Ref: ref(n)})
	}
	e.Timeline = append(e.Timeline, event.Step{Type: event.StepError, At: 100, Ref: ref(0)})
	for n := range 30 {
		e.Timeline = append(e.Timeline, event.Step{Type: "log", At: float64(101 + n), Text: "after"})
	}
	s.put(e)
	s.wantWords(s.address(`App\PaymentDeclined`), "Show 70 more", "Show 60 earlier", "Show 21 later", "Show 85 more")
}

// A page that stays open has one trace for all it does: the request just before the error is the one that matters.
func TestTheNearestRequestIsShown(t *testing.T) {
	s := loggedIn(t)
	b := browserError()
	for n := range 40 {
		e := failedRequest()
		e.ID, e.Name, e.Time = fmt.Sprint(n), fmt.Sprintf("GET /page%d", n), b.Time+int64(n-30)*1000-500
		s.put(e)
	}
	s.put(b)
	s.wantWords(s.address("TypeError"), "On the server: GET /page30")
	if page := s.get(s.address("TypeError")).text; strings.Count(page, `class="where"`) != linkedAtMost {
		t.Errorf("%d links", strings.Count(page, `class="where"`))
	}
}

func TestAStatementInALoopIsOneStep(t *testing.T) {
	queries := []event.Query{{SQL: "a", N: 7, Ms: 7}, {SQL: "b", N: 2, Ms: 2}}
	var steps []event.Step
	for _, which := range []int{0, 1, 0, 0, 0, 0, 0, 0, 1} {
		steps = append(steps, event.Step{Type: event.StepQuery, Ms: 1, Ref: ref(which)})
	}
	var got string
	for _, s := range newActivity("", nil, queries, steps, false, event.Error{}).Steps {
		got += fmt.Sprintf("%s %d %s %v, ", s.Text, s.Times, s.Took, s.InLoop)
	}
	if want := "a 1 1 ms false, b 1 1 ms false, a 6 6 ms true, b 1 1 ms false, "; got != want {
		t.Errorf("got %s", got)
	}
}

func TestTook(t *testing.T) {
	for ms, want := range map[float64]string{0: "0 ms", 0.426: "0.43 ms", 84.21: "84 ms", 1030: "1.03 s", 59_990: "59.99 s", 3_723_000: "1h2m3s"} {
		if got := took(ms); got != want {
			t.Errorf("%v: %s, want %s", ms, got, want)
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

func TestTheRequestBehindABrowserError(t *testing.T) {
	another := browserError()
	another.ID, another.Time, another.Errors[0].Class = "b2", another.Time-500, "RangeError"
	var later []event.Event // nearer than any before it
	for n := range linkedAtMost + 1 {
		later = append(later, request(fmt.Sprint("later", n), "GET /later", time.Duration(n+1)*time.Millisecond, event.Failed))
	}
	for name, test := range map[string]struct {
		others []event.Event
		want   string // empty: no request at all
	}{
		"a good one is nearer than one that failed long ago": {[]event.Event{request("a", "GET /old", -8*time.Hour, event.Failed), request("b", "POST /pay", -2*time.Second, event.OK)}, "POST /pay The request with the same trace, started 2 s before: 200 after"},
		"one that failed shortly before":                     {[]event.Event{request("a", "GET /failed", -50*time.Second, event.Failed), request("b", "GET /good", -time.Second, event.OK)}, "GET /failed The request with the same trace, started 50 s before: 500 after"},
		"one that failed over a minute before":               {[]event.Event{request("a", "GET /failed", -61*time.Second, event.Failed), request("b", "GET /good", -time.Second, event.OK)}, "GET /good The request with the same trace, started 1 s before"},
		"only an old one":                                    {[]event.Event{request("a", "GET /old", -8*time.Hour, event.OK)}, "GET /old The request with the same trace, started 8h0m0s before"},
		"later ones, however many and near":                  {append(later, request("a", "GET /before", -5*time.Second, event.OK)), "GET /before The request with the same trace, started 5 s before"},
		"only later ones":                                    {later, ""},
		"another error in the browser":                       {[]event.Event{another}, ""},
	} {
		t.Run(name, func(t *testing.T) {
			s := loggedIn(t)
			for _, e := range test.others {
				s.put(e)
			}
			s.put(browserError())
			path := s.address("TypeError")
			if test.want != "" {
				s.wantWords(path, "On the server: "+test.want)
			} else if page := words(s.get(path).text); strings.Contains(page, "On the server: ") {
				t.Errorf("a request:\n%s", page)
			}
		})
	}
}

func TestACutListIsSaid(t *testing.T) {
	s := loggedIn(t)
	const steps, queries = "so steps can be missing here", "the application can have run more, and these numbers are only of what is here"
	e := failedRequest()
	s.put(e)
	path := s.address(`App\PaymentDeclined`)
	if page := words(s.get(path).text); strings.Contains(page, steps) || strings.Contains(page, queries) {
		t.Errorf("a whole message is called cut:\n%s", page)
	}
	e.ID, e.DetailsDropped, e.Time = "cut", true, e.Time+1
	s.put(e)
	s.wantWords(path, steps, queries)
	e.ID, e.Time, e.Timeline, e.Queries = "nothing left", e.Time+1, nil, nil
	s.put(e)
	s.wantWords(path, "This was left out", "Queries None is stored")
}

func TestLinksThatAreLeftOutAreCounted(t *testing.T) {
	s := loggedIn(t)
	for n := range linkedAtMost + 4 {
		e := failedRequest()
		e.ID, e.Time = fmt.Sprint(n), e.Time+int64(n)
		e.Errors[0].Class = fmt.Sprint("Error", n)
		s.put(e)
		if n == linkedAtMost-2 {
			if page := words(s.get(s.address("Error0")).text); strings.Contains(page, "not shown") || strings.Contains(page, "looked at") {
				t.Errorf("nothing is left out yet:\n%s", page)
			}
		}
	}
	s.wantWords(s.address("Error0"), "Errors of this trace that are not shown: 3.", "only the 10 nearest in time are looked at")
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
	s := loggedIn(t)
	e := browserError()
	e.App.SDK.Name, e.Errors[0].Frames = "sentry.javascript.react", nil
	s.put(e)
	s.wantWords(s.address("TypeError"), "Calls in the browser It came without its calls", "In a visitor's browser")
}

// Two functions threw the same class with the same message: each issue marks its own.
func TestTheRightErrorIsMarked(t *testing.T) {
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
	marked := regexp.MustCompile(`aria-current="true">\s*<span class="at">([^<]*)<`)
	for _, one := range list {
		want := map[string]string{"app/A.php:1": "1 ms", "app/B.php:2": "2 ms"}[one.Place]
		if got := marked.FindAllStringSubmatch(s.get(fmt.Sprintf("/issues/%d", one.ID)).text, -1); len(got) != 1 || got[0][1] != want {
			t.Errorf("%s: marked %q, want the one at %s", one.Place, got, want)
		}
	}
}

func TestQueriesOfAnActivity(t *testing.T) {
	queries := []event.Query{{SQL: "quick", N: 1, Ms: 1}, {SQL: "slow", N: 1, Ms: slowFrom}, {SQL: "often", N: repeatedFrom, Ms: slowFrom * repeatedFrom * 0.99}, {SQL: "nearly", N: repeatedFrom - 1, Ms: 2}}
	var steps []event.Step
	for n := range queries {
		steps = append(steps, event.Step{Type: event.StepQuery, Ref: ref(n)})
	}
	a := newActivity("q-", nil, queries, steps, false, event.Error{})
	var got []string
	ids := map[string]string{}
	for _, q := range a.Queries {
		got = append(got, fmt.Sprintf("%s slow=%v repeated=%v", q.SQL, q.Slow, q.Repeated))
		ids["#"+q.ID] = q.SQL
	}
	want := "often slow=false repeated=true, slow slow=true repeated=false, nearly slow=false repeated=false, quick slow=false repeated=false"
	if strings.Join(got, ", ") != want {
		t.Errorf("got  %s\nwant %s", strings.Join(got, ", "), want)
	}
	for _, s := range a.Steps {
		if ids[s.Query] != s.Text {
			t.Errorf("the step %q leads to %q", s.Text, ids[s.Query])
		}
	}
	s := loggedIn(t)
	s.put(failedRequest())
	s.wantTexts(s.address(`App\PaymentDeclined`), `<a href="#query-0"><bdi>select * from orders`, `<tr id="query-0">`)
}

// An error that happened before its issue was resolved, and arrives after that, does not open it again.
func TestResolvedNow(t *testing.T) {
	s := loggedIn(t)
	s.happen("Failure", "", 2*time.Minute)
	path := s.address("Failure")
	s.send("POST", path+"/resolve", url.Values{})
	s.happen("Failure", "", time.Minute)
	s.wantWords(path, "Status Resolved", "2 times")
}

// It should not be possible, but one bad row must not cost the page.
func TestAnOccurrenceWithoutErrors(t *testing.T) {
	s := loggedIn(t)
	s.put(failedRequest())
	s.put(browserError())
	request, browser := s.address(`App\PaymentDeclined`), s.address("TypeError")
	if _, err := s.store.Exec("UPDATE events SET data = json_remove(data, '$.errors') WHERE kind = 'occurrence'"); err != nil {
		t.Fatal(err)
	}
	s.wantWords(request, "It came without its calls", "(no name)")
	s.wantWords(browser, "It came without its calls", "(no name)", "On the server: GET /orders/{id}")
}

// With a source map the page shows the lines around the place, and nothing is said about maps.
func TestPlaceFromASourceMap(t *testing.T) {
	s := loggedIn(t)
	e := browserError()
	e.Errors[0].Frames = []event.Frame{{File: "node_modules/table/index.js", Line: 3, Column: 1, Function: "sort"},
		{File: "resources/js/checkout.ts", Line: 9, Column: 12, Function: "pay", InApp: true, CodeFrom: 8, Code: "\tpay(order) {\n\t\treturn \"</pre><script>\" + order.total;\n\t}"}}
	s.put(e)
	s.wantWords(s.address("TypeError"), "1 call outside your code", `pay resources/js/checkout.ts:9:12 8 pay(order) { 9 return "</pre><script>" + order.total; 10 }`)
	page := s.get(s.address("TypeError")).text
	if strings.Contains(page, "<script>") || !strings.Contains(page, `<span class="this"><span class="number">9</span>`) || strings.Contains(page, "source map") {
		t.Errorf("the page:\n%s", page)
	}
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
		s.wantWords(s.address("TypeError"), "pay https://shop.example.com/app.js:1:900", want)
		if page := s.get(s.address("TypeError")).text; strings.Contains(page, "This is the place in the script") != (reason != "") {
			t.Errorf("%q: the page:\n%s", reason, page)
		}
	}
}
