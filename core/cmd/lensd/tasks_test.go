package main

import (
	"encoding/json/jsontext"
	"encoding/json/v2"
	"encoding/pem"
	"io"
	"log"
	"net/http"
	"net/http/cookiejar"
	"net/http/httptest"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
	"testing"
)

// serveJira has what connect/jira asks for, on this machine, with HTTPS and HTTP/2. The first task is made, and its
// answer gets lost. What can go wrong otherwise is tested in connect/jira.
func serveJira(t *testing.T) (address, certificate string, tasks func() []string) {
	t.Helper()
	var mutex sync.Mutex
	var texts []string
	server := httptest.NewUnstartedServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		mutex.Lock()
		defer mutex.Unlock()
		if _, token, _ := r.BasicAuth(); token != "secret-path" {
			w.WriteHeader(http.StatusUnauthorized)
			return
		}
		switch r.Method + " " + r.URL.Path {
		case "GET /rest/api/3/myself":
			io.WriteString(w, `{}`)
		case "GET /rest/api/3/issue/createmeta/SHOP/issuetypes":
			io.WriteString(w, `{"issueTypes":[{"id":"1","name":"Task","subtask":false}]}`)
		case "POST /rest/api/3/issue":
			var task struct {
				Fields struct {
					Description jsontext.Value `json:"description"`
				} `json:"fields"`
			}
			if err := json.UnmarshalRead(r.Body, &task); err != nil {
				t.Error(err)
			}
			texts = append(texts, string(task.Fields.Description))
			panic(http.ErrAbortHandler)
		case "GET /rest/api/3/search/jql":
			if len(texts) > 0 {
				io.WriteString(w, `{"issues":[{"key":"SHOP-1","fields":{"description":`+texts[0]+`}}]}`)
			}
		default:
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	server.EnableHTTP2 = true
	server.Config.ErrorLog = log.New(io.Discard, "", 0)
	server.StartTLS()
	t.Cleanup(server.Close)
	certificate = filepath.Join(t.TempDir(), "jira.pem")
	if err := os.WriteFile(certificate, pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: server.Certificate().Raw}), 0o600); err != nil {
		t.Fatal(err)
	}
	return server.URL, certificate, func() []string { mutex.Lock(); defer mutex.Unlock(); return append([]string(nil), texts...) }
}

func TestATaskInJira(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	site, certificate, tasks := serveJira(t)
	begin := func() (l *lensd, address string, browser *http.Client) {
		l = prepare(p, "-web-address", "127.0.0.1:0", "-web-url", "https://lens.test")
		l.Env = append(l.Env, "SSL_CERT_FILE="+certificate)
		l.begin(t)
		l.waitForLog(t, "msg=dashboard")
		_, rest, _ := strings.Cut(l.log.String(), "msg=dashboard url=")
		cookies, err := cookiejar.New(nil)
		if err != nil {
			t.Fatal(err)
		}
		address, browser = strings.Fields(rest)[0], &http.Client{Jar: cookies}
		answer, err := browser.PostForm(address+"/login", url.Values{"email": {"jane@example.com"}, "password": {password}})
		read(t, answer, err)
		return l, address, browser
	}
	first := start(t, p)
	first.waitForLog(t, "lensd started")
	if out, err := lensdUser(password, "-db", p.database, "jane@example.com"); err != nil {
		t.Fatalf("%v %s", err, out)
	}
	first.stop(t)

	l, address, browser := begin()
	id := p.connect(t, "jira", "Team", strings.Join([]string{site, "jane@example.com", "secret-path", "SHOP", "Task"}, "\n"))
	p.putError(t, newID(0, 0), "First")
	l.waitFor(t, status{Stored: 1})

	list, err := lensdConnection(p, "", "list")
	if err != nil || !strings.Contains(list, "Nothing, it is for tasks.") || strings.Contains(list, "It hears of") {
		t.Errorf("got %v %s", err, list)
	}
	answer, err := browser.PostForm(address+"/connections/"+id+"/test", nil)
	if page := read(t, answer, err); !strings.Contains(page, "no task was created") {
		t.Errorf("the check:\n%s", page)
	}
	answer, err = browser.Get(address + "/issues")
	issue := regexp.MustCompile(`/issues/\d+`).FindString(read(t, answer, err))
	press := func(form url.Values, want string) {
		t.Helper()
		answer, err := browser.PostForm(address+issue+"/tasks/"+id, form)
		if page := read(t, answer, err); !strings.Contains(page, want) || strings.Contains(page, "secret-path") {
			t.Errorf("%q is not on the page, or a secret is:\n%s", want, page)
		}
	}
	press(nil, "It is not known whether a task was created")
	press(nil, "It is not known whether a task was created")
	press(url.Values{"again": {"yes"}}, site+"/browse/SHOP-1")
	if got := tasks(); len(got) != 1 || !strings.Contains(got[0], "https://lens.test/?view=issues&issue="+strings.TrimPrefix(issue, "/issues/")) || !strings.Contains(got[0], "First") {
		t.Errorf("got %q", got)
	}
	l.waitForPage(t, "alerts_waiting", 0.0)
	l.checkNoSecret(t)
	l.stop(t)

	l, address, browser = begin()
	answer, err = browser.Get(address + issue)
	if page := read(t, answer, err); !strings.Contains(page, site+"/browse/SHOP-1") || strings.Contains(page, "Create a task") {
		t.Errorf("after a restart:\n%s", page)
	}
	l.stop(t)
}
