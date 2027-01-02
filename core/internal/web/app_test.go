package web

import (
	"encoding/json/jsontext"
	"encoding/json/v2"
	"fmt"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"testing"
	"time"

	"lensd/internal/event"
	"lensd/internal/issue"
)

// ask sends JSON as the page's script does, and reads the answer into a map.
func (s *site) ask(method, path, body string, want int) (got map[string]any) {
	s.t.Helper()
	r := httptest.NewRequest(method, "/api"+path, strings.NewReader(body))
	r.RemoteAddr = "127.0.0.1:5000"
	r.Header.Set("Sec-Fetch-Site", "same-origin")
	if s.cookie != nil {
		r.AddCookie(s.cookie)
	}
	recorder := httptest.NewRecorder()
	s.routes.ServeHTTP(recorder, r)
	if recorder.Code != want {
		s.t.Fatalf("%s %s: %d %s, want %d", method, path, recorder.Code, recorder.Body, want)
	}
	if err := json.Unmarshal(recorder.Body.Bytes(), &got); err != nil {
		s.t.Fatalf("%s %s: %v in %s", method, path, err, recorder.Body)
	}
	return got
}

// at goes down an answer: a name in an object, or a number in a list.
func at(t *testing.T, in any, path ...any) any {
	t.Helper()
	for _, step := range path {
		switch step := step.(type) {
		case string:
			object, _ := in.(map[string]any)
			value, ok := object[step]
			if !ok {
				t.Fatalf("no %v of %v in %v", step, path, in)
			}
			in = value
		case int:
			list, _ := in.([]any)
			if step >= len(list) {
				t.Fatalf("no %v of %v in %v", step, path, in)
			}
			in = list[step]
		}
	}
	return in
}

func wantAt(t *testing.T, in any, want any, path ...any) {
	t.Helper()
	if got := at(t, in, path...); fmt.Sprint(got) != fmt.Sprint(want) {
		t.Errorf("%v is %v, want %v", path, got, want)
	}
}

// aDay is a request that fails, the job it started, which is tried twice, and a call to a service without an answer.
func (s *site) aDay() {
	began, trace := time.Now().Add(-time.Minute).UnixMilli(), strings.Repeat("a", 32)
	app := event.App{Release: "1.4", Environment: "production", Host: "web-1"}
	failure := event.Error{Class: `App\NoStock`, Message: "no stock left", Frames: []event.Frame{{File: "app/Cart.php", Line: 12, Function: `App\Cart->add`, InApp: true, Code: "if (! $stock) {\n    throw new NoStock;", CodeFrom: 11}}}
	zero := 0
	s.put(event.Event{ID: fmt.Sprintf("%032x", 1), Kind: event.Request, Trace: trace, Time: began, Name: "POST /cart/{id}", Path: "/cart/7", Status: 500, Outcome: event.Failed, Ms: 120, User: "7", App: app,
		Facts:   jsontext.Value(`{"action":"App\\CartController@add","memory_mb":22.5}`),
		Input:   jsontext.Value(`{"amount":2}`),
		Errors:  []event.Error{failure},
		Queries: []event.Query{{SQL: "select * from stock where id = ?", N: 12, Ms: 24, File: "app/Cart.php", Line: 31, Connection: "mysql"}},
		Timeline: []event.Step{{Type: event.StepQuery, At: 1, Ms: 2, Ref: &zero}, {Type: "http", Text: "GET https://api.test/price failed", At: 5, Ms: 30},
			{Type: "log", Text: "warning: low <b>stock</b>", At: 40}, {Type: event.StepError, At: 50, Ref: &zero}}})
	for attempt, facts := range []string{`"wait_ms":250,"released":true`, `"timed_out":true`} {
		s.put(event.Event{ID: fmt.Sprintf("%032x", 2+attempt), Kind: event.Job, Trace: trace, Time: began + 1000*int64(attempt+1), Name: `App\SendMail`, Outcome: event.Failed, Ms: 80, App: app,
			Facts: jsontext.Value(fmt.Sprintf(`{"queue":"mails","connection":"redis","attempt":%d,%s}`, attempt+1, facts))})
	}
}

func TestAnswersNeedALogin(t *testing.T) {
	s := newSite(t)
	s.addUser()
	for _, path := range []string{"/issues", "/issues/1", "/overview", "/entries", "/sequence?batch_id=1", "/alerts", "/nothing"} {
		s.ask("GET", path, "", 401)
	}
	s.ask("POST", "/issues/1/status", `{"status":"resolved"}`, 401)
	for _, path := range []string{"/issues/1/ticket", "/issues/1/merge"} {
		s.ask("POST", path, "{}", 401)
	}
	s.ask("DELETE", "/issues/1", "", 401)
	s.wantOut(s.get("/"))

	s.login()
	s.ask("GET", "/nothing", "", 404)
	page := s.get("/")
	policy := page.Header.Get("Content-Security-Policy")
	if page.StatusCode != 200 || !strings.Contains(policy, "script-src 'self' 'unsafe-eval'") || strings.Contains(policy, "script-src 'self' 'unsafe-inline'") || strings.Contains(page.text, "<script>") {
		t.Errorf("%d with %q", page.StatusCode, policy)
	}
	if other := s.get("/login").Header.Get("Content-Security-Policy"); strings.Contains(other, "unsafe") {
		t.Errorf("the other pages have %q", other)
	}
	for _, file := range []string{"page.js", "page.css"} {
		if a := s.get("/app/" + file); a.StatusCode != 200 || !strings.Contains(page.text, file) {
			t.Errorf("%s: %d", file, a.StatusCode)
		}
	}
}

func TestOtherSitesCannotDelete(t *testing.T) {
	s := loggedIn(t)
	s.aDay()
	if a := s.send("DELETE", "/api/issues/1", nil, func(r *http.Request) { r.Header.Set("Sec-Fetch-Site", "cross-site") }); a.StatusCode != 403 {
		t.Errorf("%d", a.StatusCode)
	}
	s.ask("GET", "/issues/1", "", 200)
}

func TestAnswersAboutIssues(t *testing.T) {
	s := loggedIn(t)
	s.aDay()
	slow := s.ask("GET", "/issues?status=unresolved&type=performance", "", 200)
	for name, want := range map[string]any{"short_class": "N+1 query", "level": "warning", "file": "app/Cart.php", "line": 31, "handled": true} {
		wantAt(t, slow, want, "issues", 0, name)
	}
	list := s.ask("GET", "/issues?status=unresolved&type=request", "", 200)
	wantAt(t, list, "NoStock", "issues", 0, "short_class")
	wantAt(t, list, 1, "issues", 0, "users_affected")
	wantAt(t, s.ask("GET", "/issues?q=nothing+like+it", "", 200), "[]", "issues")

	one := s.ask("GET", "/issues/1", "", 200)
	wantAt(t, one, "app/Cart.php", "file")
	wantAt(t, one, "web-1", "sample", "hostname")
	wantAt(t, one, `App\CartController@add`, "sample", "request", "action")
	wantAt(t, one, "    throw new NoStock;", "sample", "line_preview", "12")
	wantAt(t, one, "warning: low <b>stock</b>", "sample", "breadcrumbs", 2, "message")
	wantAt(t, one, true, "events", 0, "is_kept")

	s.ask("POST", "/issues/1/status", `{"status":"resolved","in_next_release":true}`, 200)
	one = s.ask("GET", "/issues/1", "", 200)
	wantAt(t, one, "resolved", "status")
	wantAt(t, one, email, "resolved_by")
	wantAt(t, one, true, "resolve_in_next_release")
	s.ask("POST", "/issues/1/snooze", `{"occurrences":5}`, 200)
	wantAt(t, s.ask("GET", "/issues/1", "", 200), 6, "snoozed", "occurrences")
	s.ask("POST", "/issues/1/assign", `{"assignee":"joe"}`, 200)
	wantAt(t, s.ask("POST", "/issues/1/comments", `{"body":"<script>alert(1)</script>"}`, 200), "<script>alert(1)</script>", "body")
	for path, body := range map[string]string{"snooze": `{}`, "comments": `{"body":"  "}`, "status": `{"status":"gone"}`, "assign": `no JSON`} {
		s.ask("POST", "/issues/1/"+path, body, 422)
	}
	s.ask("POST", "/issues/99/status", `{"status":"resolved"}`, 404)
	s.ask("GET", "/issues/none", "", 404)

	wantAt(t, s.ask("POST", "/issues/bulk", `{"ids":[1,99],"action":"unresolved"}`, 200), 1, "affected")
	s.ask("DELETE", "/issues/1", "", 200)
	s.ask("GET", "/issues/1", "", 404)
}

func TestReports(t *testing.T) {
	s := loggedIn(t)
	for _, path := range []string{"/overview", "/badges", "/jobs", "/http", "/queries", "/releases", "/alerts", "/performance", "/entries", "/types", "/issues/overview"} {
		s.ask("GET", path, "", 200) // with nothing in it
	}
	s.aDay()

	jobs := s.ask("GET", "/jobs", "", 200)
	for name, want := range map[string]any{"name": `App\SendMail`, "queue": "mails", "attempts": 2, "released": 1, "failed": 1, "timed_out": 0, "waits": 1} {
		wantAt(t, jobs, want, "jobs", 0, name)
	}
	runs := s.ask("GET", `/jobs/runs?name=App%5CSendMail&queue=mails&connection=redis`, "", 200)
	wantAt(t, runs, "failed", "runs", 0, "outcome")
	wantAt(t, runs, "released", "runs", 1, "outcome")
	wantAt(t, s.ask("GET", `/jobs/runs?name=App%5CSendMail&queue=other`, "", 200), "[]", "runs")

	hosts := s.ask("GET", "/http", "", 200)
	wantAt(t, hosts, "api.test", "hosts", 0, "host")
	wantAt(t, hosts, 1, "hosts", 0, "connection_errors")

	queries := s.ask("GET", "/queries", "", 200)
	wantAt(t, queries, 12, "queries", 0, "executions")
	wantAt(t, queries, 1, "queries", 0, "n_plus_one")
	wantAt(t, queries, "app/Cart.php:31", "queries", 0, "location")
	wantAt(t, queries, "mysql", "queries", 0, "connection")

	performance := s.ask("GET", "/performance", "", 200)
	wantAt(t, performance, "/cart/{id}", "routes", 0, "route")
	wantAt(t, performance, 100, "routes", 0, "error_rate")
	wantAt(t, s.ask("GET", "/performance/requests?method=POST&route=/cart/{id}", "", 200), 12, "requests", 0, "queries")
	wantAt(t, s.ask("GET", "/performance/requests?method=POST&route=/cart/{id}", "", 200), 22.5, "requests", 0, "memory_mb")
}

// The page shows the tags of an issue, and a click on one is a filter that has to find it.
func TestEachTagOfAnIssueFindsIt(t *testing.T) {
	s := loggedIn(t)
	failure := func(class string) []event.Error { return []event.Error{{Class: class, Message: "broke"}} }
	now := time.Now().Add(-time.Minute).UnixMilli()
	s.put(event.Event{ID: fmt.Sprintf("%032x", 90), Kind: event.Request, Time: now, Name: "POST /cart/{id}", Path: "/cart/7", Status: 503, Outcome: event.Failed, User: "guest:0123456789abcdef",
		App:    event.App{Release: "1.4", Environment: "production", Host: "web-1", Language: "PHP 8.5", Framework: "Laravel 12.56"},
		Facts:  jsontext.Value(`{"browser":"Firefox","os":"Linux"}`),
		Errors: failure("InARequest")})
	s.put(event.Event{ID: fmt.Sprintf("%032x", 91), Kind: event.Job, Time: now, Name: "App\\Jobs\\Import", Outcome: event.Failed, Errors: failure("InAJob")})
	for class, want := range map[string]map[string]string{
		"InARequest": {"environment": "production", "release": "1.4", "server": "web-1", "language": "PHP 8.5", "framework": "Laravel 12.56", "method": "POST", "route": "/cart/{id}", "status": "503",
			"browser": "Firefox", "os": "Linux", "kind": "request", "level": "error", "handled": "no"},
		"InAJob": {"while": "App\\Jobs\\Import", "kind": "job", "level": "error", "handled": "no"},
	} {
		list := s.ask("GET", "/issues?q="+class, "", 200)
		one := s.ask("GET", fmt.Sprint("/issues/", at(t, list, "issues", 0, "id")), "", 200)
		if tags := at(t, one, "tags").(map[string]any); len(tags) != len(want) {
			t.Errorf("%s has the tags %v", class, tags)
		}
		for name, value := range want {
			wantAt(t, one, value, "tags", name, 0, "value")
			found := s.ask("GET", "/issues?q="+class+"&tag="+url.QueryEscape(name+":"+value), "", 200)
			wantAt(t, found, class, "issues", 0, "exception_class")
			wantAt(t, s.ask("GET", "/issues?q="+class+"&tag="+url.QueryEscape(name+":something else"), "", 200), "[]", "issues")
		}
	}
	// A guest counts as somebody, and is nobody that Explore could name.
	wantAt(t, s.ask("GET", "/issues?q=InARequest", "", 200), 1, "issues", 0, "users_affected")
	wantAt(t, s.ask("GET", "/performance/requests?method=POST&route=/cart/{id}", "", 200), nil, "requests", 0, "user_id")
}

func TestWhyAJobFailedAndWhoGotAMail(t *testing.T) {
	s := loggedIn(t)
	id := fmt.Sprintf("%032x", 92)
	s.put(event.Event{ID: id, Kind: event.Job, Time: time.Now().Add(-time.Minute).UnixMilli(), Name: "App\\Jobs\\Import", Outcome: event.Failed,
		Errors:   []event.Error{{Class: "log.error", Message: "only a line"}, {Class: "DomainException", Message: "no address"}},
		Timeline: []event.Step{{Type: "mail", Text: "App\\Mail\\Paid to 2 receivers", At: 1, Ms: 3}, {Type: "job", Text: "App\\Jobs\\Next, queued on mails", At: 2}}})
	wantAt(t, s.ask("GET", "/entries/"+id, "", 200), "no address", "entry", "content", "exception", "message")
	mail := s.ask("GET", "/entries/"+id+":0", "", 200)
	wantAt(t, mail, `App\Mail\Paid`, "entry", "content", "mailable")
	wantAt(t, mail, "2 receivers", "entry", "content", "receivers")
	job := s.ask("GET", "/entries/"+id+":1", "", 200)
	for name, want := range map[string]string{"name": `App\Jobs\Next`, "queue": "mails", "status": "queued"} {
		wantAt(t, job, want, "entry", "content", name)
	}
}

// What an application chose to send besides is on the page of its message, and nowhere else.
func TestWhatTheApplicationChoseToSend(t *testing.T) {
	s := loggedIn(t)
	id := fmt.Sprintf("%032x", 94)
	s.put(event.Event{ID: id, Kind: event.Request, Time: time.Now().Add(-time.Minute).UnixMilli(), Name: "GET /a", Status: 500, Outcome: event.Failed,
		Errors:  []event.Error{{Class: "Broken", Message: "broke"}},
		Queries: []event.Query{{SQL: "select ?", N: 1}},
		More:    jsontext.Value(`{"headers":{"accept":"*/*"},"ip_address":"203.0.113.7","response":"<b>private-answer</b>","uri":"/other"}`),
		Timeline: []event.Step{{Type: "query", Ref: new(int), More: jsontext.Value(`{"bindings":["private-value"],"sql":"drop"}`)},
			{Type: "redis", Text: "set stock:7", More: jsontext.Value(`{"parameters":["stock:7","private-value"]}`)}}})
	one := s.ask("GET", "/entries/"+id, "", 200)
	wantAt(t, one, "*/*", "entry", "content", "headers", "accept")
	wantAt(t, one, "203.0.113.7", "entry", "content", "ip_address")
	wantAt(t, one, "<b>private-answer</b>", "entry", "content", "response")
	wantAt(t, one, "/a", "entry", "content", "uri") // only what the page has a place for
	query := s.ask("GET", "/entries/"+id+":0", "", 200)
	wantAt(t, query, "private-value", "entry", "content", "bindings", 0)
	wantAt(t, query, "select ?", "entry", "content", "sql")
	wantAt(t, s.ask("GET", "/entries/"+id+":1", "", 200), "set", "entry", "content", "command")
	if answer := fmt.Sprint(s.ask("GET", "/issues/1", "", 200)); strings.Contains(answer, "private-") || strings.Contains(answer, "203.0.113.7") {
		t.Error("the issue has what was only for the page of the request")
	}
}

func TestModelsGatesAndRedis(t *testing.T) {
	s := loggedIn(t)
	id := fmt.Sprintf("%032x", 93)
	s.put(event.Event{ID: id, Kind: event.Request, Time: time.Now().Add(-time.Minute).UnixMilli(), Name: "GET /a", Status: 403, Outcome: event.OK, Timeline: []event.Step{
		{Type: "model", Text: `updated App\Models\Order 7 (status, total)`}, {Type: "model", Text: `created App\Models\Order`},
		{Type: "gate", Text: `denied update on App\Models\Order 7, string`}, {Type: "gate", Text: "allowed see"},
		{Type: "redis", Text: "get stock:7", Ms: 0.25}}})
	for step, want := range []map[string]any{
		{"action": "updated", "model": `App\Models\Order:7`, "changes": `["status","total"]`},
		{"action": "created", "model": `App\Models\Order`},
		{"result": "denied", "ability": "update", "arguments": `["App\\Models\\Order 7","string"]`},
		{"result": "allowed", "ability": "see"},
		{"command": "get stock:7", "time": 0.25},
	} {
		entry := s.ask("GET", fmt.Sprint("/entries/", id, ":", step), "", 200)
		content := at(t, entry, "entry", "content").(map[string]any)
		for name, value := range want {
			got := content[name]
			if list, ok := got.([]any); ok {
				text, _ := json.Marshal(list)
				got = string(text)
			}
			if fmt.Sprint(got) != fmt.Sprint(value) {
				t.Errorf("step %d: %s is %v, want %v", step, name, got, value)
			}
		}
		if _, has := content["changes"]; has && step == 1 || content["arguments"] != nil && step == 3 {
			t.Errorf("step %d has %v", step, content)
		}
	}
	for kind, n := range map[string]int{"model": 2, "gate": 2, "redis": 1} {
		if list := at(t, s.ask("GET", "/entries?type="+kind, "", 200), "entries").([]any); len(list) != n {
			t.Errorf("%s: %d entries", kind, len(list))
		}
	}
}

func TestMemoryThatIsNoNumberBreaksNoPage(t *testing.T) {
	s := loggedIn(t)
	id := fmt.Sprintf("%032x", 78)
	s.put(event.Event{ID: id, Kind: event.Request, Trace: strings.Repeat("c", 32), Time: time.Now().Add(-time.Minute).UnixMilli(), Name: "GET /", Path: "/", Status: 200, Outcome: event.OK, Ms: 5,
		Facts: jsontext.Value(`{"memory_mb":"much"}`)})
	wantAt(t, s.ask("GET", "/performance/requests?method=GET&route=/", "", 200), nil, "requests", 0, "memory_mb")
	wantAt(t, s.ask("GET", "/sequence?batch_id="+id, "", 200), nil, "summary", "peak_memory_kb")
}

// The texts are those of the SDK for Laravel, see its tests.
func TestEntriesOfTheCacheEventsAndNotifications(t *testing.T) {
	s := loggedIn(t)
	id := fmt.Sprintf("%032x", 77)
	s.put(event.Event{ID: id, Kind: event.Request, Trace: strings.Repeat("b", 32), Time: time.Now().Add(-time.Minute).UnixMilli(), Name: "GET /", Status: 200, Outcome: event.OK, Ms: 5,
		Timeline: []event.Step{
			{Type: "cache", Text: "hit user 7:name", At: 1},
			{Type: "event", Text: `App\Events\Paid to App\Listeners\Tell@handle (queued), Closure`, At: 2},
			{Type: "event", Text: "order.paid", At: 3},
			{Type: "notification", Text: `App\Notifications\Paid via mail to 3 receivers (1 failed)`, At: 4, Ms: 20},
		}})
	entry := func(step int, want any, path ...any) {
		t.Helper()
		wantAt(t, s.ask("GET", fmt.Sprintf("/entries/%s:%d", id, step), "", 200), want, append([]any{"entry", "content"}, path...)...)
	}
	entry(0, "hit", "type")
	entry(0, "user 7:name", "key")
	entry(1, `App\Events\Paid`, "name")
	entry(1, `App\Listeners\Tell@handle`, "listeners", 0, "name")
	entry(1, true, "listeners", 0, "queued")
	entry(1, "Closure", "listeners", 1, "name")
	entry(1, false, "listeners", 1, "queued")
	entry(2, "order.paid", "name")
	entry(3, `App\Notifications\Paid`, "notification")
	entry(3, "mail", "channel")
	entry(3, "3 receivers (1 failed)", "notifiable")
	entry(3, 20, "duration")
	for kind, want := range map[string]int{"cache": 1, "event": 2, "notification": 1} {
		wantAt(t, s.ask("GET", "/entries?type="+kind, "", 200), want, "total")
	}
}

func TestEntries(t *testing.T) {
	s := loggedIn(t)
	s.aDay()
	request := fmt.Sprintf("%032x", 1)
	list := s.ask("GET", "/entries?type=request", "", 200)
	wantAt(t, list, 1, "total")
	wantAt(t, list, "/cart/7", "entries", 0, "content", "uri")
	wantAt(t, list, "NoStock: no stock left", "entries", 0, "error")
	wantAt(t, list, "web-1", "entries", 0, "content", "hostname")
	for path, want := range map[string]int{"/entries?q=NO+STOCK+LEFT&type=exception": 1, "/entries?type=log": 1, "/entries?type=client_request": 1, "/entries?type=job": 2, "/entries?type=request&status=404": 0} {
		wantAt(t, s.ask("GET", path, "", 200), want, "total")
	}
	wantAt(t, s.ask("GET", "/entries/"+request, "", 200), 500, "entry", "content", "response_status")
	wantAt(t, s.ask("GET", "/entries/"+request+":2", "", 200), "log", "entry", "type")
	of := s.ask("GET", "/entries/"+request+":2/issues", "", 200) // also from a step of the request
	wantAt(t, of, "NoStock", "issues", 0, "short_class")
	wantAt(t, of, 1, "issues", 0, "id")
	s.ask("GET", "/entries/none/issues", "", 404)
	for _, id := range []string{"none", request + ":99", request + ":-1", request + ":x", strings.Repeat("f", 32)} {
		s.ask("GET", "/entries/"+id, "", 404)
	}
	for _, path := range []string{"/batch-tree?batch_id=", "/sequence?batch_id="} {
		wantAt(t, s.ask("GET", path+request, "", 200), false, "truncated")
		s.ask("GET", path+strings.Repeat("f", 32), "", 404)
	}
	run := s.ask("GET", "/sequence?batch_id="+request, "", 200)
	wantAt(t, run, 12, "summary", "total_queries")
	wantAt(t, run, 22.5*1024, "summary", "peak_memory_kb")
	wantAt(t, run, "n_plus_one", "findings", 0, "type")

	// One after another, each once.
	seen, cursor := map[string]bool{}, ""
	for range 20 {
		page := s.ask("GET", "/entries?limit=1&before_sequence="+cursor, "", 200)
		for _, e := range at(t, page, "entries").([]any) {
			id := fmt.Sprint(at(t, e, "uuid"))
			if seen[id] {
				t.Errorf("%s twice", id)
			}
			seen[id] = true
		}
		if next := at(t, page, "cursor"); next == nil || next == "" || at(t, page, "has_more") != true {
			break
		} else {
			cursor = fmt.Sprint(next)
		}
	}
	if all := at(t, s.ask("GET", "/entries?limit=100", "", 200), "total"); fmt.Sprint(len(seen)) != fmt.Sprint(all) || len(seen) < 3 {
		t.Errorf("%d one after another, %v at once", len(seen), all)
	}
}

// What takes long is noted when it ends, after what ran during it.
func TestTheTimelineIsInTheOrderInWhichThingsBegan(t *testing.T) {
	s := loggedIn(t)
	id := strings.Repeat("c", 32)
	s.work(id, event.Request, "GET /", time.Minute, func(e *event.Event) {
		e.Timeline = []event.Step{{Type: "log", At: 20.126, Text: "info: during it"}, {Type: "http", At: 5.5, Ms: 40, Text: "GET https://api.example.com 200"}}
	})
	run := s.ask("GET", "/sequence?batch_id="+id, "", 200)
	for n, want := range []struct {
		kind  string
		start float64
	}{{"request", 0}, {"client_request", 5.5}, {"log", 20.13}} {
		wantAt(t, run, want.kind, "entries", n, "type")
		wantAt(t, run, want.start, "entries", n, "start_ms")
	}
}

// The page has a word of its own for a job whose outcome is ok.
func TestJobsThatWereProcessed(t *testing.T) {
	s := loggedIn(t)
	s.aDay()
	wantAt(t, s.ask("GET", "/entries?type=job&status=processed", "", 200), 0, "total")
	s.work("fine", event.Job, `App\Jobs\Ship`, time.Minute, nil)
	list := s.ask("GET", "/entries?type=job&status=processed", "", 200)
	wantAt(t, list, 1, "total")
	wantAt(t, list, "processed", "entries", 0, "content", "status")
}

func TestScheduledTasks(t *testing.T) {
	s := loggedIn(t)
	s.work("backup", event.Cron, "backup:run", 12*time.Hour, func(e *event.Event) {
		e.Outcome, e.Errors = event.Failed, []event.Error{{Class: "E", Message: "the disk is full"}}
	})
	s.work("clean", event.Cron, "orders:clean", time.Minute, nil)
	tasks := s.ask("GET", "/performance", "", 200)
	for name, want := range map[string]any{"label": "backup:run", "state": "failing", "last_error": "E: the disk is full", "runs": 1, "failures_in_row": 1} {
		wantAt(t, tasks, want, "cron", 0, name)
	}
	wantAt(t, tasks, "ok", "cron", 1, "state")
	wantAt(t, s.ask("GET", "/overview", "", 200), "backup:run", "attention", "scheduled_tasks", "rows", 0, "label")
}

func TestTheNameOfSomethingSlowIsSaidOnce(t *testing.T) {
	for _, c := range []struct{ class, text, want string }{
		{"perf.slow_request", "Slow request: GET / took 3100 ms", "GET / took 3100 ms"},
		{"perf.slow_query", "Slow query (1420 ms): select (1): 2", "1420 ms: select (1): 2"},
		{`App\Broken`, "Slow request: it says so itself", "Slow request: it says so itself"},
		{`App\Broken`, ": nothing", ": nothing"},
		{`App\Broken`, " (x): y", " (x): y"},
	} {
		if got := messageOf(issue.Issue{Class: c.class, Message: c.text}); got != c.want {
			t.Errorf("got %q, want %q", got, c.want)
		}
	}
}
