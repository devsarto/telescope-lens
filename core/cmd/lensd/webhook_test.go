package main

import (
	"encoding/json/v2"
	"fmt"
	"math/rand/v2"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"strings"
	"sync"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/issue"
)

// lensdWebhook runs "lensd webhook" with a text on its input.
func lensdWebhook(p place, input string, words ...string) (out string, err error) {
	command := exec.Command(os.Args[0], append([]string{"webhook", "-db", p.database}, words...)...)
	command.Env = append(os.Environ(), actAsLensd+"=1")
	command.Stdin = strings.NewReader(input)
	text, err := command.CombinedOutput()
	return string(text), err
}

func (p place) setWebhook(t *testing.T, address string) {
	t.Helper()
	if out, err := lensdWebhook(p, address+"\n"); err != nil {
		t.Fatalf("%v: %s", err, out)
	}
}

// startWithWebhook sets the address while lensd runs.
func startWithWebhook(t *testing.T, p place, address string) *lensd {
	t.Helper()
	l := start(t, p)
	l.waitForLog(t, "lensd started")
	p.setWebhook(t, address)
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
	} `json:"issues"`
	More int `json:"more"`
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
	l := start(t, p)
	p.putError(t, newID(0, 0), "BeforeItWasSet")
	l.waitFor(t, status{Stored: 1})
	p.setWebhook(t, h.serve(t))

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
	if err := issue.New(store, nil).Resolve(t.Context(), h.notices()[0].Issues[0].ID, time.Now()); err != nil {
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
	l.checkNoSecret(t)

	p.setWebhook(t, "")
	p.putError(t, newID(0, 4), "AfterItWasTurnedOff")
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
	}{
		"slow":     {func(http.ResponseWriter) { time.Sleep(11 * time.Second) }, "did not answer in 10s"},
		"500":      {func(w http.ResponseWriter) { w.WriteHeader(500) }, "answered 500"},
		"400":      {func(w http.ResponseWriter) { w.WriteHeader(400) }, "answered 400"},
		"redirect": {func(w http.ResponseWriter) { w.Header().Set("Location", away); w.WriteHeader(307) }, "answered 307"},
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
	l.stop(t)
	for round := range rounds {
		p.putError(t, newID(0, round), fmt.Sprint("Error", round))
		l := start(t, p)
		switch {
		case round%10 == 9:
			l.waitForPage(t, "alerts_waiting", 0.0)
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
	l.waitForPage(t, "alerts_waiting", 0.0)
	l.stop(t)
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
			t.Errorf("the notice of issue %d is lost", round)
		case n > 1:
			twice++
		}
	}
	t.Logf("%d kills, %d notices, %d of %d issues were sent more than once", rounds, len(h.notices()), twice, rounds)
}

func TestWebhookCommand(t *testing.T) {
	t.Parallel()
	p, h := newPlace(t), &hook{answer: func(w http.ResponseWriter, number int) {
		if number > 1 {
			w.WriteHeader(404)
		}
	}}
	address := h.serve(t)
	run := func(works bool, want, input string, words ...string) {
		t.Helper()
		out, err := lensdWebhook(p, input, words...)
		if (err == nil) != works || !strings.Contains(out, want) || strings.Contains(out, "secret-path") {
			t.Errorf("got %v %q, want %q", err, out, want)
		}
	}
	run(false, "start lensd once", address+"\n")
	l := start(t, p)
	l.waitForLog(t, "lensd started")
	run(false, "no address is set", "", "-test")
	run(false, "standard input", "", address)
	run(false, "begins with https://", "ftp://example.com/secret-path\n")
	run(false, "read standard input", "")
	run(true, "Alerts are on", "  "+address) // without an end of line
	run(true, "took the notice", "", "-test")
	if got := h.notices(); len(got) != 1 || !strings.Contains(got[0].Text, "This is a test") {
		t.Errorf("got %+v", got)
	}
	run(false, "answered 404 Not Found", "", "-test")
	run(true, "Alerts are off", "\n")
	run(false, "no address is set", "", "-test")
	l.stop(t)
}
