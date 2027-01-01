package jira

import (
	"encoding/json/v2"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"

	"lensd/internal/alert"
)

const token = "t0ken-secret"

// standIn answers as Atlassian's documentation of the REST API v3 says. It is not Jira: what the documentation leaves
// out is not here either.
type standIn struct {
	types    string
	create   func(w http.ResponseWriter) // instead of a new task
	projects int                         // the status for the project
	created  []map[string]any            // the fields of each
	search   string                      // the last query
}

func (s *standIn) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	email, password, _ := r.BasicAuth()
	switch {
	case email != "jane@example.com" || password != token:
		w.WriteHeader(401)
		io.WriteString(w, "Client must be authenticated to access this resource.")
	case r.Method == "GET" && r.URL.Path == "/rest/api/3/myself":
		io.WriteString(w, `{"accountId":"5b10","active":true}`)
	case r.Method == "GET" && r.URL.Path == "/rest/api/3/issue/createmeta/SHOP/issuetypes" && s.projects == 0:
		fmt.Fprintf(w, `{"issueTypes":[%s],"maxResults":200,"startAt":0,"total":3}`, s.types)
	case r.Method == "GET" && strings.HasPrefix(r.URL.Path, "/rest/api/3/issue/createmeta/"):
		w.WriteHeader(max(s.projects, 404))
		io.WriteString(w, `{"errorMessages":["No project could be found with key 'X'."],"errors":{}}`)
	case r.Method == "POST" && r.URL.Path == "/rest/api/3/issue" && r.Header.Get("Content-Type") == "application/json":
		var task struct {
			Fields map[string]any `json:"fields"`
		}
		if err := json.UnmarshalRead(r.Body, &task); err != nil {
			w.WriteHeader(400)
			return
		}
		if s.create != nil {
			s.create(w)
			return
		}
		s.created = append(s.created, task.Fields)
		w.WriteHeader(201)
		fmt.Fprintf(w, `{"id":"10000","key":"SHOP-%d","self":"https://evil.example/rest/api/3/issue/10000"}`, len(s.created))
	case r.Method == "GET" && r.URL.Path == "/rest/api/3/search/jql" && r.FormValue("fields") == "description":
		s.search = r.FormValue("jql")
		var found []map[string]any
		for n, fields := range s.created { // a search finds too much rather than too little
			found = append(found, map[string]any{"id": "1", "key": fmt.Sprint("SHOP-", n+1), "fields": map[string]any{"description": fields["description"]}})
		}
		_ = json.MarshalWrite(w, map[string]any{"isLast": true, "issues": append(found, map[string]any{"key": "SHOP-99", "fields": map[string]any{"description": nil}})})
	default:
		w.WriteHeader(404)
	}
}

func serve(t *testing.T) (*standIn, jira) {
	t.Helper()
	s := &standIn{types: `{"id":"5","name":"Sub-task","subtask":true},{"id":"10001","name":"Task","subtask":false},{"id":"10002","name":"Bug","subtask":false}`}
	server := httptest.NewServer(s)
	t.Cleanup(server.Close)
	return s, newJira(map[string]string{"site": server.URL + "/", "email": "jane@example.com", "token": token, "project": "shop", "type": "task"}, true)
}

var task = alert.Task{Mark: "lensabc", LastSeen: time.Unix(1_800_000_000, 0), Issue: alert.Issue{
	Class: `App\Broken`, Message: "<b>*no*</b> [luck|https://evil.example] @jane\n{code}", Place: "app/A.php:3", Count: 2,
	FirstSeen: time.Unix(1_800_000_000, 0), Link: "https://lens.example.com/issues/7"}}

func TestMake(t *testing.T) {
	s, j := serve(t)
	address, err := j.Make(t.Context(), task)
	if err != nil || address != j.Address+"/browse/SHOP-1" {
		t.Fatalf("got %q %v", address, err)
	}
	fields := s.created[0]
	if fields["summary"] != `App\Broken: <b>*no*</b> [luck|https://evil.example] @jane {code}` || fmt.Sprint(fields["project"], fields["issuetype"]) != "map[key:SHOP] map[id:10001]" || len(fields) != 4 {
		t.Errorf("got %v", fields)
	}
	// Every node but one is a paragraph with text that has no marks, so what the error says stays text.
	description := fields["description"].(map[string]any)
	var texts, links []string
	for _, p := range description["content"].([]any) {
		inside := p.(map[string]any)["content"].([]any)
		text := inside[0].(map[string]any)
		if p.(map[string]any)["type"] != "paragraph" || len(inside) != 1 || text["type"] != "text" || text["text"] == "" {
			t.Errorf("got %v", p)
		}
		texts = append(texts, text["text"].(string))
		if text["marks"] != nil {
			links = append(links, fmt.Sprint(text))
		}
	}
	if description["type"] != "doc" || description["version"] != 1.0 || texts[0] != `App\Broken: <b>*no*</b> [luck|https://evil.example] @jane {code}` || !strings.Contains(strings.Join(texts, "|"), "|Place: app/A.php:3|Happened: 2 times") || !strings.Contains(texts[len(texts)-1], "lensabc") {
		t.Errorf("got %v", description)
	}
	if want := "map[marks:[map[attrs:map[href:https://lens.example.com/issues/7] type:link]] text:Open the issue in Lens type:text]"; len(links) != 1 || links[0] != want {
		t.Errorf("links: %q", links)
	}
}

func TestWithoutTheAddressOfTheDashboard(t *testing.T) {
	s, j := serve(t)
	without := task
	without.Issue.Link = ""
	if _, err := j.Make(t.Context(), without); err != nil || strings.Contains(fmt.Sprint(s.created), "Open the issue") {
		t.Errorf("got %v %v", s.created, err)
	}
}

// What is wrong is said the same way by a check and by the button, and nothing was made.
func TestWhatCanBeWrong(t *testing.T) {
	for want, change := range map[string]func(*standIn, *jira){
		"after 90 days without use. Look at the e-mail, or make":         func(_ *standIn, j *jira) { j.Login = "Basic eA==" },
		"not accepted by Jira (401)":                                     func(_ *standIn, j *jira) { j.Login = "Basic eA==" },
		"no project NONE in Jira in which this account may create tasks": func(_ *standIn, j *jira) { j.project = "NONE" },
		"no project SHOP in Jira":                                        func(s *standIn, _ *jira) { s.projects = 403 },
		"no project SHOP in Jira in which this account may":              func(s *standIn, _ *jira) { s.types = "" },
		"has no such type of task. It has: Task, Bug":                    func(_ *standIn, j *jira) { j.kind = "Sub-task" },
		"answered 500 Internal Server Error: No project cou":             func(s *standIn, _ *jira) { s.projects = 500 },
	} {
		s, j := serve(t)
		change(s, &j)
		if err := j.Check(t.Context()); err == nil || !strings.Contains(err.Error(), want) {
			t.Errorf("check: got %v, want %s", err, want)
		}
		_, err := j.Make(t.Context(), task)
		if _, notDone := errors.AsType[*alert.NotDoneError](err); err == nil || !strings.Contains(err.Error(), want) || !notDone || len(s.created) != 0 {
			t.Errorf("make: got %v (surely not done: %v), want %s", err, notDone, want)
		}
	}
	s, j := serve(t)
	if err := j.Check(t.Context()); err != nil || len(s.created) != 0 {
		t.Errorf("got %v, created %d", err, len(s.created))
	}
}

func TestWhatJiraSaysToANewTask(t *testing.T) {
	say := func(status int, text string) func(http.ResponseWriter) {
		return func(w http.ResponseWriter) { w.WriteHeader(status); io.WriteString(w, text) }
	}
	for name, test := range map[string]struct {
		create  func(http.ResponseWriter)
		want    string
		notDone bool
	}{
		"a required field": {say(400, `{"errorMessages":["Look again."],"errors":{"customfield_10042":"Severity is required.","customfield_10001":"Team is required."}}`),
			"Jira answered 400 Bad Request: Look again. customfield_10001: Team is required. customfield_10042: Severity is required.", true},
		"with the token":  {say(400, `{"errorMessages":["`+token+` is no good"]}`), "Jira answered 400 Bad Request", true},
		"no permission":   {say(403, `{"errorMessages":["You may not."],"errors":{}}`), "Jira answered 403 Forbidden: You may not.", true},
		"asked too much":  {say(429, ""), "Jira answered 429 Too Many Requests: it was asked too much. Try again in a minute", true},
		"broken":          {say(503, "<html>"), "Jira answered 503 Service Unavailable", false},
		"without the key": {say(201, `{}`), "the answer of Jira does not say which task it created", false},
		"lost":            {func(http.ResponseWriter) { panic(http.ErrAbortHandler) }, "Jira did not give a proper answer", false},
	} {
		s, j := serve(t)
		s.create = test.create
		address, err := j.Make(t.Context(), task)
		if _, notDone := errors.AsType[*alert.NotDoneError](err); err == nil || err.Error() != test.want || notDone != test.notDone || address != "" {
			t.Errorf("%s: got %q %v, surely not done: %v", name, address, err, notDone)
		}
	}
}

func TestAHostileKeyIsNoLink(t *testing.T) {
	for _, key := range []string{"../../evil", "@evil.example/A-1", "A-1?x=", "A-1\n", "javascript:alert(1)", "a-1", "SHOP-", `A-1\"><script>`} {
		s, j := serve(t)
		s.create = func(w http.ResponseWriter) {
			w.WriteHeader(201)
			_ = json.MarshalWrite(w, map[string]string{"key": key})
		}
		if address, err := j.Make(t.Context(), task); address != "" || err != nil {
			t.Errorf("%q: got %q %v", key, address, err)
		}
	}
}

func TestFind(t *testing.T) {
	s, j := serve(t)
	for _, mark := range []string{"lensabcd", "lensabc", "lensxyz"} {
		task := task
		task.Mark = mark
		if _, err := j.Make(t.Context(), task); err != nil {
			t.Fatal(err)
		}
	}
	if address, found, err := j.Find(t.Context(), "lensxyz", time.Time{}); err != nil || !found || address != j.Address+"/browse/SHOP-3" || s.search != `description ~ "lensxyz"` {
		t.Errorf("got %q %v %v for %s", address, found, err, s.search)
	}
	if address, found, err := j.Find(t.Context(), "lensnone", time.Time{}); err != nil || found || address != "" {
		t.Errorf("got %q %v %v", address, found, err)
	}
	j.Login = "Basic eA=="
	if _, _, err := j.Find(t.Context(), "lensxyz", time.Time{}); err == nil {
		t.Error("a login that is wrong is taken for a task that is not there")
	}
}

func TestSettings(t *testing.T) {
	good := map[string]string{"site": "https://example.atlassian.net/", "email": "jane@example.com", "token": token, "project": "SHOP", "type": "Bug"}
	if err := check(good); err != nil {
		t.Error(err)
	}
	for field, values := range map[string][]string{
		"site":  {"", "example.atlassian.net", "http://example.atlassian.net", "https://example.atlassian.net/jira/projects", "https://a@example.atlassian.net", "https://example.atlassian.net?x", "https://", "https://a b"},
		"email": {"", "jane"}, "token": {"", "a b"}, "project": {"", "SHOP-12", "My shop", "../x"}, "type": {""},
	} {
		for _, value := range values {
			settings := map[string]string{}
			for name := range good {
				settings[name] = good[name]
			}
			settings[field] = value
			if err := check(settings); err == nil || strings.Contains(err.Error(), token) {
				t.Errorf("%s %q: got %v", field, value, err)
			}
		}
	}
	for _, f := range Kind().Fields {
		if f.Secret != (f.Name == "token") || f.Target != (f.Name == "site") {
			t.Errorf("got %+v", f)
		}
	}
}
