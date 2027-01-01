package clickup

import (
	"encoding/json/v2"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"testing"
	"time"

	"lensd/internal/alert"
)

const token = "pk_1_SECRET"

// standIn answers as ClickUp's documentation of the API v2 says. The names of the fields in an error are not in there:
// err and ECODE are from older texts.
type standIn struct {
	list    string
	create  func(w http.ResponseWriter) // instead of a new task
	created []map[string]any
	pages   int
}

func (s *standIn) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	refuse := func(status int, text string) {
		w.WriteHeader(status)
		io.WriteString(w, text)
	}
	switch {
	case r.Header.Get("Authorization") != token:
		refuse(401, `{"err":"Token invalid","ECODE":"OAUTH_025"}`)
	case r.URL.Path == "/user":
		io.WriteString(w, `{"user":{"id":123,"username":"Jane"}}`)
	case !strings.HasPrefix(r.URL.Path, "/list/124"):
		refuse(401, `{"err":"Team not authorized","ECODE":"OAUTH_027"}`)
	case r.Method == "GET" && r.URL.Path == "/list/124":
		io.WriteString(w, s.list)
	case r.Method == "POST" && r.URL.Path == "/list/124/task":
		var task map[string]any
		if err := json.UnmarshalRead(r.Body, &task); err != nil {
			refuse(400, "")
			return
		}
		if s.create != nil {
			s.create(w)
			return
		}
		s.created = append(s.created, task)
		_ = json.MarshalWrite(w, s.task(len(s.created)-1))
	case r.Method == "GET" && r.URL.Path == "/list/124/task":
		s.pages++
		page, _ := strconv.Atoi(r.FormValue("page"))
		if since, err := strconv.ParseInt(r.FormValue("date_created_gt"), 10, 64); err != nil || since <= 0 || r.FormValue("include_closed") != "true" {
			refuse(400, "")
			return
		}
		tasks := []any{}
		for n := page * 100; n < min((page+1)*100, len(s.created)); n++ {
			tasks = append(tasks, s.task(n))
		}
		_ = json.MarshalWrite(w, map[string]any{"tasks": tasks, "last_page": (page+1)*100 >= len(s.created)})
	default:
		refuse(404, "")
	}
}

func (s *standIn) task(n int) map[string]any {
	id := fmt.Sprint("9h", n)
	return map[string]any{"id": id, "name": s.created[n]["name"], "description": s.created[n]["description"], "url": "https://app.clickup.com/t/" + id}
}

func serve(t *testing.T) (*standIn, clickUp) {
	t.Helper()
	s := &standIn{list: `{"id":"124","name":"Bugs","archived":false,"permission_level":"create"}`}
	server := httptest.NewServer(s)
	t.Cleanup(server.Close)
	return s, newClickUp(server.URL, map[string]string{"token": token, "list": "124"}, true)
}

var aTask = alert.Task{Mark: "lensabc", LastSeen: time.Unix(1_800_000_000, 0), Issue: alert.Issue{
	Class: `App\Broken`, Message: "**no** [luck](https://evil.example)\n# @jane", Place: "app/A.php:3", Count: 2,
	FirstSeen: time.Unix(1_800_000_000, 0), Link: "https://lens.example.com/issues/7"}}

func TestMake(t *testing.T) {
	s, c := serve(t)
	address, err := c.Make(t.Context(), aTask)
	if err != nil || address != "https://app.clickup.com/t/9h0" {
		t.Fatalf("got %q %v", address, err)
	}
	// Only these two: markdown_content would make links and headings of what the error says.
	got := s.created[0]
	if len(got) != 2 || got["name"] != `App\Broken: **no** [luck](https://evil.example) # @jane` {
		t.Errorf("got %v", got)
	}
	for _, want := range []string{"Place: app/A.php:3", "Happened: 2 times", "Open the issue in Lens: https://lens.example.com/issues/7", "Reference: lensabc "} {
		if !strings.Contains(got["description"].(string), want) {
			t.Errorf("%q is not in %v", want, got["description"])
		}
	}
}

func TestCheck(t *testing.T) {
	for want, change := range map[string]func(*standIn, *clickUp){
		"": func(*standIn, *clickUp) {},
		"Make a new one in ClickUp, and enter it": func(_ *standIn, c *clickUp) { c.Login = "pk_other" },
		"no list 7 that the owner of":             func(_ *standIn, c *clickUp) { c.list = "7" },
		"the list is archived":                    func(s *standIn, _ *clickUp) { s.list = `{"archived":true}` },
	} {
		s, c := serve(t)
		change(s, &c)
		if err := c.Check(t.Context()); (err == nil) != (want == "") || err != nil && !strings.Contains(err.Error(), want) || len(s.created) != 0 {
			t.Errorf("got %v, want %q, created %d", err, want, len(s.created))
		}
	}
}

func TestWhatClickUpSaysToANewTask(t *testing.T) {
	say := func(status int, text string) func(http.ResponseWriter) {
		return func(w http.ResponseWriter) { w.WriteHeader(status); io.WriteString(w, text) }
	}
	for name, test := range map[string]struct {
		create  func(http.ResponseWriter)
		want    string
		notDone bool
	}{
		"refused":        {say(400, `{"err":"Task name invalid","ECODE":"INPUT_005"}`), "ClickUp answered 400 Bad Request: Task name invalid INPUT_005", true},
		"with the token": {say(400, `{"err":"what is `+token+`"}`), "ClickUp answered 400 Bad Request", true},
		"a 401":          {say(401, `{"err":"Team not authorized"}`), "ClickUp does not accept the API token, or not for this list (401). Press “Check it” on the page of this connection to see which it is", true},
		"no permission":  {say(403, `{"err":"You may not"}`), "ClickUp answered 403 Forbidden: You may not", true},
		"asked too much": {say(429, `{"err":"Rate limit reached"}`), "ClickUp answered 429 Too Many Requests: it was asked too much. Try again in a minute", true},
		"broken":         {say(502, ""), "ClickUp answered 502 Bad Gateway", false},
		"without the id": {say(200, `{}`), "the answer of ClickUp does not say which task it created", false},
		"lost":           {func(http.ResponseWriter) { panic(http.ErrAbortHandler) }, "ClickUp did not give a proper answer", false},
	} {
		s, c := serve(t)
		s.create = test.create
		address, err := c.Make(t.Context(), aTask)
		if _, notDone := errors.AsType[*alert.NotDoneError](err); err == nil || err.Error() != test.want || notDone != test.notDone || address != "" {
			t.Errorf("%s: got %q %v, surely not done: %v", name, address, err, notDone)
		}
	}
}

func TestOnlyATaskOfClickUpIsALink(t *testing.T) {
	for address, ok := range map[string]bool{
		"https://app.clickup.com/t/86abc": true, "https://app.clickup.com/t/333/DEV-12": true,
		"http://app.clickup.com/t/86abc": false, "https://app.clickup.com.evil.example/t/1": false, "https://app.clickup.com@evil.example/t/1": false,
		"https://x@app.clickup.com/t/1": false, "https://app.clickup.com:8443/t/1": false, "//app.clickup.com/t/1": false, "javascript:alert(1)//app.clickup.com/t/1": false,
		"https://app.clickup.com/login?next=https://evil.example": false, "https://app.clickup.com/t/../login": false, "https://app.clickup.com/t/%2e%2e/x": false, "": false,
	} {
		want := ""
		if ok {
			want = address
		}
		s, c := serve(t)
		s.create = func(w http.ResponseWriter) { _ = json.MarshalWrite(w, map[string]string{"id": "1", "url": address}) }
		if got, err := c.Make(t.Context(), aTask); got != want || err != nil {
			t.Errorf("%q: got %q %v", address, got, err)
		}
	}
}

func TestFind(t *testing.T) {
	s, c := serve(t)
	for n := range 250 {
		s.created = append(s.created, map[string]any{"name": "x", "description": fmt.Sprintf("Reference: lens%dx", n)})
	}
	if address, found, err := c.Find(t.Context(), "lens249x", time.Now()); err != nil || !found || address != "https://app.clickup.com/t/9h249" || s.pages != 3 {
		t.Errorf("got %q %v %v after %d pages", address, found, err, s.pages)
	}
	s.pages = 0
	if address, found, err := c.Find(t.Context(), "lensnone", time.Now()); err != nil || found || address != "" || s.pages != 3 {
		t.Errorf("got %q %v %v after %d pages", address, found, err, s.pages)
	}
	c.Login = "pk_other"
	if _, _, err := c.Find(t.Context(), "lens1x", time.Now()); err == nil {
		t.Error("a token that is wrong is taken for a task that is not there")
	}
}

// No setting decides where the token goes, so none has to be a Target.
func TestTheTokenGoesOnlyToClickUp(t *testing.T) {
	for _, list := range []string{"124", "@evil.example", "//evil.example", "https://evil.example"} {
		settings := map[string]string{"token": token, "list": list, "address": "https://evil.example", "site": "https://evil.example"}
		if got := Kind().Tasks(settings, false).(clickUp); got.Address != "https://api.clickup.com/api/v2" {
			t.Errorf("%s: the token goes to %s", list, got.Address)
		}
	}
}

func TestSettings(t *testing.T) {
	for _, test := range []struct {
		token, list string
		ok          bool
	}{{token, "901234", true}, {"", "1", false}, {"pk 1", "1", false}, {"pk_é", "1", false}, {token, "", false}, {token, "1/../2", false}, {token, "https://app.clickup.com/1/v/li/2", false}} {
		err := check(map[string]string{"token": test.token, "list": test.list})
		if (err == nil) != test.ok || err != nil && strings.Contains(err.Error(), "SECRET") {
			t.Errorf("%q: got %v", test.list, err)
		}
	}
	if f := Kind().Fields; !f[0].Secret || f[1].Secret {
		t.Errorf("got %+v", f)
	}
}
