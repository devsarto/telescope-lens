package main

import (
	"encoding/json/v2"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"net/url"
	"regexp"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"lensd/internal/explain"
	"lensd/internal/intake/sentry"
)

var signField = regexp.MustCompile(`name="(sign|error)" value="([^"]+)"`)

// A person sets up a model on the server with the command, presses the button on the page of an issue, and reads the
// answer. lensd is stopped while the next one is asked, and the page says that it is lost.
func TestExplainFromTheCommandToThePage(t *testing.T) {
	t.Parallel()
	const key = "made-up-KEY-4f9a8b7c6d5e"
	p, asked := newPlace(t), atomic.Int64{}
	begun := make(chan struct{}, 10)
	model := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		asked.Add(1)
		body, _ := io.ReadAll(r.Body)
		if strings.Contains(string(body), "Slow") {
			begun <- struct{}{}
			<-r.Context().Done()
			return
		}
		text, _ := json.Marshal("An <b>answer</b>.")
		io.WriteString(w, `{"choices":[{"message":{"content":`+string(text)+`},"finish_reason":"stop"}],"usage":{"prompt_tokens":5,"completion_tokens":6}}`)
	}))
	defer model.Close()
	ai := func(works bool, want, input, action string, words ...string) {
		t.Helper()
		cmd, out := command(input, append([]string{"ai", action, "-db", p.database}, words...)...)
		if err := cmd.Run(); (err == nil) != works || !strings.Contains(out.String(), want) || strings.Contains(out.String(), key) {
			t.Errorf("%s: %v, and not %q:\n%s", action, err, want, out)
		}
	}
	lines := func(address, key, model string) string {
		return "openai\n" + address + "\n" + key + "\n" + model + "\n"
	}
	ai(false, "start lensd once", lines(model.URL, key, "m"), "set")

	l, address, browser := startWithDashboard(t, p)
	ai(false, "say what to do", "", "tell")
	ai(false, "takes no words", "", "set", "openai")
	ai(false, "no provider is set up", "", "try")
	ai(true, "It is off", "", "show")
	ai(false, "a field of its own", lines(model.URL, key, key), "set")
	ai(false, "read standard input", "openai\n", "set")
	ai(true, "nothing was sent", lines(model.URL, key, "model-1"), "set")
	ai(true, "a key that is never shown. The model is model-1", "", "show")
	if asked.Load() != 0 {
		t.Error("something was sent before anybody asked")
	}
	ai(true, "It used 5 tokens for the question and 6 for the answer.\nIt said: An <b>answer</b>.", "", "try")

	if out, err := lensdUser(password, "-db", p.database, "jane@example.com"); err != nil {
		t.Fatalf("%v %s", err, out)
	}
	post := func(path string, form url.Values) string {
		t.Helper()
		answer, err := browser.PostForm(address+path, form)
		return read(t, answer, err)
	}
	get := func(path string) string {
		t.Helper()
		answer, err := browser.Get(address + path)
		return read(t, answer, err)
	}
	post("/login", url.Values{"email": {"jane@example.com"}, "password": {password}})
	press := func(issue string) {
		t.Helper()
		form := url.Values{}
		for _, field := range signField.FindAllStringSubmatch(get(issue), -1) {
			form.Set(field[1], field[2])
		}
		post(issue+"/explain", form)
	}
	p.putError(t, newID(0, 0), "First")
	waitFor(t, func() bool { return strings.Contains(get("/issues/1"), "<button>Explain</button>") })
	press("/issues/1")
	waitFor(t, func() bool { return strings.Contains(get("/issues/1"), "An &lt;b&gt;answer&lt;/b&gt;.</blockquote>") })

	p.putError(t, newID(0, 1), "Slow")
	waitFor(t, func() bool { return strings.Contains(get("/issues/2"), "<button>Explain</button>") })
	press("/issues/2")
	<-begun
	if !strings.Contains(get("/issues/2"), "This page does not wait") {
		t.Error("the page does not say that it was asked")
	}
	before := asked.Load()
	l.stop(t) // it does not wait for the provider: stop has a time limit
	if strings.Contains(l.log.String(), key) {
		t.Errorf("the key is in the log:\n%s", l.log)
	}

	l, address, browser = startWithDashboard(t, p)
	post("/login", url.Values{"email": {"jane@example.com"}, "password": {password}})
	if page := get("/issues/2"); !strings.Contains(page, "Lens was stopped before the answer came.") || !strings.Contains(page, "<button>Explain</button>") {
		t.Errorf("after the restart:\n%s", page)
	}
	if page := get("/issues/1"); !strings.Contains(page, "answer&lt;/b&gt;.</blockquote>") || asked.Load() != before {
		t.Errorf("asked %d times, not %d:\n%s", asked.Load(), before, page)
	}
	ai(true, "the key is deleted", "", "remove")
	ai(true, "It is off", "", "show")
	l.stop(t)
}

func waitFor(t *testing.T, is func() bool) {
	t.Helper()
	for end := time.Now().Add(time.Minute); !is(); time.Sleep(20 * time.Millisecond) {
		if time.Now().After(end) {
			t.Fatal("it never came")
		}
	}
}

// The path of a visitor comes in through one package, which cuts and masks it, and must not go out through the other.
func TestThePathFromABrowserIsNotSent(t *testing.T) {
	for _, path := range []string{"/Kunden/Jane", "/Kunden/" + url.PathEscape(strings.Repeat("جين", 12)) + "/Jane", "/Kunden/jane@example.com/Jane", "/Kunden/" + strings.Repeat("x", 1200)} {
		address := "https://shop.example.com" + path
		envelope := fmt.Sprintf("{}\n{\"type\":\"event\"}\n"+`{"event_id":"%032x","transaction":%q,"request":{"url":%q},"sdk":{"name":"sentry.javascript.browser","version":"10"},`+
			`"exception":{"values":[{"type":"TypeError","value":%q,"stacktrace":{"frames":[{"filename":%q,"function":"pay","lineno":3,"colno":1}]}}]}}`+"\n", 7, path, address, "cannot load "+address, address)
		e, _, err := sentry.Read(strings.NewReader(envelope), time.Now())
		if err != nil || e == nil {
			t.Fatalf("%v", err)
		}
		got := explain.NewQuestion(explain.About{Kind: e.Kind, InBrowser: true, Name: e.Name, Path: e.Path, User: e.User, Errors: e.Errors}).Text
		if strings.Contains(got, "Kunden") || !strings.Contains(got, "1. (a script in the page itself):3 in pay") {
			t.Errorf("of %s\n%s", path, got)
		}
	}
}
