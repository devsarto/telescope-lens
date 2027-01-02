package main

import (
	"encoding/json/v2"
	"fmt"
	"io"
	"math/rand/v2"
	"net"
	"net/http"
	"net/http/httptest"
	"net/url"
	"os"
	"os/exec"
	"regexp"
	"slices"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"lensd/internal/alert"
	"lensd/internal/db"
	"lensd/internal/issue"
)

// lensdConnection runs "lensd connection" with a text on its input.
func lensdConnection(p place, input, action string, words ...string) (out string, err error) {
	command := exec.Command(os.Args[0], append([]string{"connection", action, "-db", p.database}, words...)...)
	command.Env = append(os.Environ(), actAsLensd+"=1")
	command.Stdin = strings.NewReader(input)
	text, err := command.CombinedOutput()
	return string(text), err
}

var addedAs = regexp.MustCompile(`Added as ([a-z2-7]{8})\.`)

func (p place) connect(t *testing.T, kind, name, address string) (id string) {
	t.Helper()
	out, err := lensdConnection(p, address+"\n", "add", kind, name)
	found := addedAs.FindStringSubmatch(out)
	if err != nil || found == nil {
		t.Fatalf("%v: %s", err, out)
	}
	return found[1]
}

func (p place) disconnect(t *testing.T, id string) {
	t.Helper()
	if out, err := lensdConnection(p, "", "remove", id); err != nil {
		t.Fatalf("%v: %s", err, out)
	}
}

// startWithWebhook adds the connection while lensd runs.
func startWithWebhook(t *testing.T, p place, address string) *lensd {
	t.Helper()
	l := start(t, p)
	l.waitForLog(t, "lensd started")
	p.connect(t, "webhook", "hook", address)
	return l
}

// notice is what a webhook gets.
type notice struct {
	Text   string `json:"text"`
	Issues []struct {
		ID          int64  `json:"id"`
		Class       string `json:"class"`
		Environment string `json:"environment"`
		Release     string `json:"release"`
		CameBack    bool   `json:"came_back"`
		Reached     bool   `json:"reached"`
		Link        string `json:"link"`
		Count       int64  `json:"count"`
	} `json:"issues"`
	More    int           `json:"more"`
	Summary alert.Summary `json:"summary"`
	Message alert.Message `json:"message"`
}

// hook is a server that takes notices. answer comes after one was read, and can be nil.
type hook struct {
	answer func(w http.ResponseWriter, number int)
	mutex  sync.Mutex
	got    []notice
}

func (h *hook) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	var n notice
	if err := json.UnmarshalRead(r.Body, &n); err != nil {
		http.Error(w, err.Error(), http.StatusBadRequest)
		return
	}
	h.mutex.Lock()
	h.got = append(h.got, n)
	number := len(h.got)
	h.mutex.Unlock()
	if h.answer != nil {
		h.answer(w, number)
	}
}

func (h *hook) notices() []notice {
	h.mutex.Lock()
	defer h.mutex.Unlock()
	return append([]notice(nil), h.got...)
}

func (h *hook) serve(t *testing.T) (address string) {
	t.Helper()
	server := httptest.NewServer(h)
	t.Cleanup(server.Close)
	return server.URL + "/secret-path"
}

func (h *hook) waitForNotices(t *testing.T, l *lensd, n int) []notice {
	t.Helper()
	l.eventually(t, func() bool { return len(h.notices()) >= n }, func() string { return fmt.Sprintf("%d notices, want %d", len(h.notices()), n) })
	return h.notices()
}

// putError leaves a message with an error of its own class.
func (p place) putError(t *testing.T, id, class string) {
	t.Helper()
	if err := p.put(inboxFile, "\n"+strings.Replace(message(id), "RuntimeException", class, 1)+"\n"); err != nil {
		t.Fatal(err)
	}
}

func (l *lensd) checkNoSecret(t *testing.T) {
	t.Helper()
	if strings.Contains(l.log.String(), "secret-path") || strings.Contains(fmt.Sprint(l.page(t)), "secret-path") {
		t.Errorf("the address is in the log or on the status page:\n%s", l.log)
	}
}

func TestNewAndResolvedIssuesAreSent(t *testing.T) {
	t.Parallel()
	p, h := newPlace(t), &hook{}
	l := start(t, p, "-web-url", "https://lens.test/")
	p.putError(t, newID(0, 0), "BeforeItWasAdded")
	l.waitFor(t, status{Stored: 1})
	id := p.connect(t, "webhook", "hook", h.serve(t))

	p.putError(t, newID(0, 1), "First")
	h.waitForNotices(t, l, 1)
	p.putError(t, newID(0, 2), "First")
	l.waitFor(t, status{Stored: 3})
	l.waitForPage(t, "alerts_waiting", 0.0)

	store, err := db.Open(p.database)
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	if err := issue.New(store, nil).Resolve(t.Context(), h.notices()[0].Issues[0].ID, "", false, time.Now()); err != nil {
		t.Fatal(err)
	}
	time.Sleep(2 * time.Millisecond) // it counts as coming back only when it began later
	p.putError(t, newID(0, 3), "First")
	got := h.waitForNotices(t, l, 2)
	l.waitForPage(t, "alerts_sent", 2.0)
	if len(got) != 2 || got[0].Issues[0].Class != "First" || got[0].Issues[0].CameBack || len(got[1].Issues) != 1 || !got[1].Issues[0].CameBack {
		t.Errorf("got %+v", got)
	}
	if first := got[0].Issues[0]; first.Environment != "production" || first.Release != "1.4.2" {
		t.Errorf("got %+v", first)
	}
	if first := got[0].Issues[0]; first.Link != fmt.Sprint("https://lens.test/?view=issues&issue=", first.ID) {
		t.Errorf("got %+v", first)
	}
	l.checkNoSecret(t)

	p.disconnect(t, id)
	p.putError(t, newID(0, 4), "AfterItWasRemoved")
	l.waitFor(t, status{Stored: 5})
	l.waitForPage(t, "alerts_waiting", 0.0)
	l.stop(t)
}

func TestManyNewIssuesAreAFewNotices(t *testing.T) {
	t.Parallel()
	p, h := newPlace(t), &hook{}
	l := startWithWebhook(t, p, h.serve(t))
	began := time.Now()
	for n := range 500 {
		p.putError(t, newID(0, n), fmt.Sprint("Error", n))
	}
	l.waitForPage(t, "alerts_sent", 500.0)
	got, total := h.notices(), 0
	for _, n := range got {
		total += len(n.Issues) + n.More
	}
	if took := time.Since(began); total != 500 || len(got) > 1+int(took/(10*time.Second)) {
		t.Errorf("%d issues in %d notices, in %v", total, len(got), took)
	}
	l.stop(t)
}

func TestStoringGoesOnWhileTheWebhookFails(t *testing.T) {
	t.Parallel()
	elsewhere := &hook{}
	away := elsewhere.serve(t)
	for name, test := range map[string]struct {
		answer func(w http.ResponseWriter)
		reason string
		takes  time.Duration // until the reason is there: waitForLog gives up when nothing moves for 30 seconds
	}{
		"slow":     {func(http.ResponseWriter) { time.Sleep(31 * time.Second) }, "did not answer in time", 30 * time.Second},
		"500":      {func(w http.ResponseWriter) { w.WriteHeader(500) }, "answered 500", 0},
		"400":      {func(w http.ResponseWriter) { w.WriteHeader(400) }, "answered 400", 0},
		"redirect": {func(w http.ResponseWriter) { w.Header().Set("Location", away); w.WriteHeader(307) }, "answered 307", 0},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			p := newPlace(t)
			h := &hook{answer: func(w http.ResponseWriter, number int) {
				if number == 1 {
					test.answer(w)
				}
			}}
			l := startWithWebhook(t, p, h.serve(t))
			p.putError(t, newID(0, 0), "First")
			h.waitForNotices(t, l, 1)
			for n := range 100 {
				p.putError(t, newID(1, n), "Second")
			}
			l.waitFor(t, status{Stored: 101})
			time.Sleep(test.takes)
			l.waitForLog(t, test.reason)
			l.waitForPage(t, "alerts_sent", 2.0)
			if got := h.notices(); len(got) < 2 || got[1].Issues[0].Class != "First" {
				t.Errorf("got %+v", got)
			}
			l.checkNoSecret(t)
			l.stop(t)
		})
	}
	t.Cleanup(func() {
		if n := len(elsewhere.notices()); n != 0 {
			t.Errorf("%d redirects were followed", n)
		}
	})
}

// Such as a webhook that first passes the notice on. Giving up too early would have it do that again and again.
func TestASlowAnswerIsNoFailure(t *testing.T) {
	t.Parallel()
	p, h := newPlace(t), &hook{answer: func(http.ResponseWriter, int) { time.Sleep(11 * time.Second) }}
	l := startWithWebhook(t, p, h.serve(t))
	p.putError(t, newID(0, 0), "First")
	l.waitForPage(t, "alerts_sent", 1.0)
	if got := h.notices(); len(got) != 1 {
		t.Errorf("got %d notices: %+v\n%s", len(got), got, l.log)
	}
	l.stop(t)
}

func TestNoticesWaitWhileTheServerIsDown(t *testing.T) {
	t.Parallel()
	listener, err := net.Listen("tcp4", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	address := listener.Addr().String()
	listener.Close()

	p, h := newPlace(t), &hook{}
	l := startWithWebhook(t, p, "http://"+address+"/secret-path")
	p.putError(t, newID(0, 0), "First")
	l.waitForLog(t, "connection refused")
	l.checkNoSecret(t)
	l.stop(t)

	l = start(t, p)
	p.putError(t, newID(0, 1), "Second")
	l.waitFor(t, status{Stored: 2})
	l.waitForPage(t, "alerts_waiting", 2.0)
	if listener, err = net.Listen("tcp4", address); err != nil {
		t.Skip("another program took the port: ", err)
	}
	server := &http.Server{Handler: h}
	defer server.Close()
	go server.Serve(listener)
	l.waitForPage(t, "alerts_sent", 2.0)
	l.stop(t)
}

// Every second kill comes just after a notice arrived, when it is not deleted yet. The others come at any time, except
// some that let it finish: a notice does not list more than 20 issues, and this has to see each.
func TestKilledWhileSending(t *testing.T) {
	t.Parallel()
	const rounds = 40
	arrived := make(chan struct{}, 1000)
	p, h := newPlace(t), &hook{answer: func(http.ResponseWriter, int) { arrived <- struct{}{} }}
	l := startWithWebhook(t, p, h.serve(t))
	second := &hook{}
	p.connect(t, "webhook", "second", second.serve(t))
	p.connect(t, "slack", "dead", "http://127.0.0.1:1/secret-path")
	l.stop(t)
	for round := range rounds {
		p.putError(t, newID(0, round), fmt.Sprint("Error", round))
		l := start(t, p)
		switch {
		case round%10 == 9:
			l.waitForPage(t, "alerts_waiting", float64(round+1)) // those of the dead one
		case round%2 == 0:
			select {
			case <-arrived:
			case <-time.After(5 * time.Second): // nothing was stored before it looked
			}
			time.Sleep(time.Duration(rand.IntN(2_000)) * time.Microsecond)
		default:
			time.Sleep(time.Duration(rand.IntN(100_000)) * time.Microsecond)
		}
		l.kill(t)
		for len(arrived) > 0 {
			<-arrived
		}
	}
	l = start(t, p)
	l.waitFor(t, status{Stored: rounds})
	l.waitForPage(t, "alerts_waiting", float64(rounds))
	l.checkNoSecret(t)
	l.stop(t)
	for name, h := range map[string]*hook{"first": h, "second": second} {
		h.checkAllArrived(t, name, rounds)
	}
}

// checkAllArrived wants each issue once or more.
func (h *hook) checkAllArrived(t *testing.T, name string, rounds int) {
	t.Helper()
	times := map[string]int{}
	for _, n := range h.notices() {
		for _, issue := range n.Issues {
			times[issue.Class]++
		}
		if n.More > 0 {
			t.Errorf("%d issues were not listed, so this cannot tell which", n.More)
		}
	}
	twice := 0
	for round := range rounds {
		switch n := times[fmt.Sprint("Error", round)]; {
		case n == 0:
			t.Errorf("%s: the notice of issue %d is lost", name, round)
		case n > 1:
			twice++
		}
	}
	t.Logf("%s: %d kills, %d notices, %d of %d issues were sent more than once", name, rounds, len(h.notices()), twice, rounds)
}

func TestConnectionCommand(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	slack := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/secret-path/gone" {
			http.Error(w, "no_service", http.StatusNotFound)
			return
		}
		io.WriteString(w, "ok")
	}))
	defer slack.Close()
	address := slack.URL + "/secret-path"
	run := func(works bool, want, input, action string, words ...string) {
		t.Helper()
		out, err := lensdConnection(p, input, action, words...)
		if (err == nil) != works || !strings.Contains(out, want) || strings.Contains(out, "secret-path") {
			t.Errorf("%s %v: got %v %q, want %q", action, words, err, out, want)
		}
	}
	run(false, "start lensd once", address+"\n", "add", "slack", "Team")
	l := start(t, p)
	l.waitForLog(t, "lensd started")

	run(false, "say what to do", "", "secret-path")
	run(false, "standard input", "", "add", "slack", "Team", address)
	run(false, "text of a secret", address, "add", "slack", address)
	run(false, "one of: slack, webhook", address, "add", "secret-path", "Team")
	run(false, "begins with https://", "ftp://example.com/secret-path\n", "add", "slack", "Team")
	run(false, "read standard input", "", "add", "slack", "Team")
	team := p.connect(t, "slack", "Team", "  "+address)
	gone := p.connect(t, "slack", "Gone", address+"/gone")
	run(true, team+"  slack  Team", "", "list")
	run(true, "It took", "", "try", team)
	run(false, "make a new one in Slack", "", "try", gone)
	run(false, "no such connection", "", "try", "abc")
	run(true, "Removed", "", "remove", gone)
	run(false, "no such connection", "", "remove", gone)

	if err := os.Remove(p.database + ".key"); err != nil {
		t.Fatal(err)
	}
	run(true, "have to be entered again", "", "list")
	run(false, "have to be entered again", "", "try", team)
	h := &hook{}
	p.connect(t, "webhook", "hook", h.serve(t))
	p.putError(t, newID(0, 0), "First")
	h.waitForNotices(t, l, 1)
	l.waitForLog(t, "have to be entered again")
	l.checkNoSecret(t)
	l.stop(t)
}

// A person adds a connection on the dashboard. This machine is out of reach for that one, and not for one that was added
// with the command.
func TestConnectionsOnTheDashboard(t *testing.T) {
	t.Parallel()
	p, asked := newPlace(t), atomic.Int64{}
	slack := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		asked.Add(1)
		io.WriteString(w, "ok")
	}))
	defer slack.Close()
	l, address, browser := startWithDashboard(t, p)
	if out, err := lensdUser(password, "-db", p.database, "jane@example.com"); err != nil {
		t.Fatalf("%v %s", err, out)
	}
	post := func(path string, form url.Values) (page, at string) {
		t.Helper()
		answer, err := browser.PostForm(address+path, form)
		page = read(t, answer, err)
		return page, answer.Request.URL.Path
	}
	post("/login", url.Values{"email": {"jane@example.com"}, "password": {password}})

	page, at := post("/connections/add?kind=slack", url.Values{"name": {"Team"}, "field.address": {slack.URL + "/secret-path"}})
	if !strings.Contains(page, "It is saved") || strings.Contains(page, "secret-path") {
		t.Errorf("after adding, at %s:\n%s", at, page)
	}
	page, _ = post(at+"/test", url.Values{})
	if !strings.Contains(page, "The test did not work.") || !strings.Contains(page, "lensd connection add") || strings.Contains(page, "secret-path") || asked.Load() != 0 {
		t.Errorf("a test of this machine, asked %d times:\n%s", asked.Load(), page)
	}
	p.putError(t, newID(0, 0), "First")
	l.waitForLog(t, "cannot send alerts")
	if asked.Load() != 0 {
		t.Error("an alert went to this machine")
	}

	id := p.connect(t, "slack", "On the server", slack.URL+"/secret-path")
	page, _ = post("/connections/"+id+"/test", url.Values{})
	if !strings.Contains(page, "The test worked.") || asked.Load() != 1 {
		t.Errorf("a test of what the command added, asked %d times:\n%s", asked.Load(), page)
	}
	l.checkNoSecret(t)
	l.stop(t)
}

// A kind that forgets this would send a stored password to any server that somebody enters on the dashboard.
// ClickUp has no field for it: its address is fixed, which TestTheTokenGoesOnlyToClickUp checks.
func TestEveryKindSaysWhereItsSecretsGo(t *testing.T) {
	for _, kind := range kinds() {
		hasSecret := slices.ContainsFunc(kind.Fields, func(f alert.Field) bool { return f.Secret })
		hasTarget := slices.ContainsFunc(kind.Fields, func(f alert.Field) bool { return f.Target })
		if hasSecret && !hasTarget && kind.Name != "clickup" || kind.Title == "" || kind.Help == "" {
			t.Errorf("%s: a field needs Target, or Title or Help is empty", kind.Name)
		}
	}
}

// What can be chosen is shown before it is asked for, and with the kinds.
func TestTheCommandShowsTheChoices(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	if out, _ := lensdConnection(p, "", "add", "mail"); !strings.Contains(out, "Encryption, one of: tls, starttls, none") {
		t.Errorf("got %s", out)
	}
	l := start(t, p)
	l.waitForLog(t, "lensd started")
	for encryption, want := range map[string]string{"StartTLS": "Added as", "ssl": "one of: tls, starttls, none"} {
		lines := []string{"smtp.example.com", "587", encryption, "", "", "lens@example.com", "team@example.com"}
		if out, _ := lensdConnection(p, strings.Join(lines, "\n"), "add", "mail", "Team"); !strings.Contains(out, want) {
			t.Errorf("%s: got %s", encryption, out)
		}
	}
	l.stop(t)
}
