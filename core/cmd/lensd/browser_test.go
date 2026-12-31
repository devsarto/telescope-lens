package main

import (
	"bytes"
	"context"
	"database/sql"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"net/http/httputil"
	"net/url"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
	"testing"
	"time"

	"lensd/internal/event"
	"lensd/internal/intake/httpin"
	"lensd/internal/intake/sentry"
)

const browserKey = "0123456789abcdef0123456789abcdef"

// visitor is the user's name, also in the e-mail address. As a whole word, because an id can have these letters.
var visitor = regexp.MustCompile(`\bada\b`)

// memory is a Sink that keeps the events.
type memory struct {
	mutex  sync.Mutex
	events []event.Event
}

func (m *memory) Store(_ context.Context, batch []event.Event, _ func(*sql.Tx) error) error {
	m.mutex.Lock()
	defer m.mutex.Unlock()
	m.events = append(m.events, batch...)
	return nil
}

// byClass has the first event of each class of error.
func (m *memory) byClass() map[string]event.Event {
	m.mutex.Lock()
	defer m.mutex.Unlock()
	found := map[string]event.Event{}
	for _, e := range m.events {
		if _, ok := found[e.Errors[0].Class]; !ok {
			found[e.Errors[0].Class] = e
		}
	}
	return found
}

// TestRealBrowser opens a page with Sentry's own SDK in real browsers. It needs npm, and the browsers:
//
//	LENS_TEST_BROWSERS="chromium firefox" go test -count=1 -v -run TestRealBrowser ./cmd/lensd
//
// With LENS_TEST_RECORD=1 it also writes what the first one sent to the examples of the package sentry.
func TestRealBrowser(t *testing.T) {
	browsers := strings.Fields(os.Getenv("LENS_TEST_BROWSERS"))
	if len(browsers) == 0 {
		t.Skip("only when LENS_TEST_BROWSERS is set")
	}
	script := buildPage(t)
	for i, browser := range browsers {
		t.Run(filepath.Base(browser), func(t *testing.T) {
			visit(t, browser, script, i == 0 && os.Getenv("LENS_TEST_RECORD") != "")
		})
	}
}

func buildPage(t *testing.T) []byte {
	t.Helper()
	folder := t.TempDir()
	if err := os.CopyFS(folder, os.DirFS("testdata/browser")); err != nil {
		t.Fatal(err)
	}
	for _, arguments := range [][]string{{"ci", "--ignore-scripts", "--no-audit", "--no-fund"}, {"run", "build"}} {
		npm := exec.Command("npm", arguments...)
		npm.Dir = folder
		if said, err := npm.CombinedOutput(); err != nil {
			t.Fatalf("npm %v: %v\n%s", arguments, err, said)
		}
	}
	script, err := os.ReadFile(filepath.Join(folder, "out.js"))
	if err != nil {
		t.Fatal(err)
	}
	return script
}

func visit(t *testing.T, browser string, script []byte, record bool) {
	seen := &output{} // what the browser asked for
	t.Cleanup(func() {
		if t.Failed() {
			t.Logf("the browser asked for:\n%s", seen)
		}
	})

	// The page, the application's server and Lens are three origins, as they are for real users.
	var traceHeaders sync.Map
	api := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Access-Control-Allow-Origin", "*")
		w.Header().Set("Access-Control-Allow-Headers", "sentry-trace, baggage")
		fmt.Fprintln(seen, "the application:", r.Method, r.URL.Path)
		if r.Method == http.MethodGet {
			traceHeaders.Store(r.URL.Path, r.Header.Get("sentry-trace"))
		}
	}))
	defer api.Close()

	pages := http.NewServeMux()
	page := httptest.NewServer(pages)
	defer page.Close()

	var recorded recorder
	out := &memory{}
	lens := throughProxy(t, listen(t, page.URL, recorded.read, out), seen)
	pages.HandleFunc("/out.js", func(w http.ResponseWriter, _ *http.Request) {
		fmt.Fprintln(seen, "the script")
		_, _ = w.Write(script)
	})
	opened := make(chan struct{})
	markOpened := sync.OnceFunc(func() { close(opened) })
	pages.HandleFunc("/shop", func(w http.ResponseWriter, _ *http.Request) {
		fmt.Fprintln(seen, "the page")
		markOpened()
		fmt.Fprintf(w, `<!doctype html><title>Shop</title><button id="pay">Pay</button>
			<script>window.shop = {dsn: "http://%s@%s/1", api: %q}</script><script src="/out.js"></script>`, browserKey, lens, api.URL)
	})
	open(t, browser, page.URL+"/shop?session=made-up-secret")
	select {
	case <-opened:
	case <-time.After(90 * time.Second): // a browser's first start is slow on a busy machine
		t.Fatal("the browser never asked for the page")
	}

	eventually(t, func() bool { return len(out.byClass()) == 5 },
		func() string { return fmt.Sprintf("only these came: %+v", out.byClass()) })
	if record {
		recorded.save(t)
	}

	found := out.byClass()
	thrown, rejected, chained, said := found["TypeError"], found["RangeError"], found["Error"], found["Message"]
	header, _ := traceHeaders.Load("/orders/7")
	trace, _, _ := strings.Cut(fmt.Sprint(header), "-")
	for class, e := range found {
		if len(trace) != 32 || e.Trace != trace {
			t.Errorf("%s has the trace %q, the request to the application had %q", class, e.Trace, header)
		}
		if e.Path != "/checkout" || e.User != "42" || e.App.Release != "1.4.0" || e.App.SDK.Name != "sentry.javascript.browser" {
			t.Errorf("%s: %+v", class, e)
		}
		if ago := time.Since(time.UnixMilli(e.Time)); ago < 0 || ago > time.Minute {
			t.Errorf("%s happened %v ago", class, ago)
		}
		if text := fmt.Sprintf("%+v", e); strings.Contains(text, "made-up-secret") || visitor.MatchString(text) || strings.Contains(text, "203.0.113.7") {
			t.Errorf("not masked: %s", text)
		}
	}
	if frames := thrown.Errors[0].Frames; len(frames) < 2 || !strings.HasSuffix(frames[0].File, "/out.js") || frames[0].Column == 0 || !frames[0].InApp {
		t.Errorf("frames of the thrown error: %+v", frames)
	}
	if got := rejected.Errors[0].Message; got != "no stock left for [email]" {
		t.Errorf("rejected with %q", got)
	}
	if len(chained.Errors) != 2 || chained.Errors[0].Cause || !chained.Errors[1].Cause || chained.Errors[1].Class != "TypeError" {
		t.Errorf("chained: %+v", chained.Errors)
	}
	if e := found["AggregateError"]; len(e.Errors) != 5 || !e.Errors[1].Cause || !e.Errors[3].Cause || len(e.Errors[0].Frames) == 0 {
		t.Errorf("Promise.any: %+v", e.Errors)
	}
	if said.Errors[0].Message != "the visitor left the checkout" {
		t.Errorf("message: %+v", said.Errors)
	}
	steps := fmt.Sprintf("%+v", thrown.Timeline)
	for _, want := range []string{"warning: signed in as [email]", "GET " + api.URL + "/orders/7 200", "/shop to /checkout"} {
		if !strings.Contains(steps, want) {
			t.Errorf("%q is not in the timeline: %s", want, steps)
		}
	}
}

// throughProxy puts a proxy in front of Lens that notes each request and its answer, and returns its address.
func throughProxy(t *testing.T, lens string, seen io.Writer) string {
	proxy := httputil.NewSingleHostReverseProxy(&url.URL{Scheme: "http", Host: lens})
	proxy.ModifyResponse = func(r *http.Response) error {
		fmt.Fprintln(seen, "Lens:", r.Request.Method, r.Request.URL.Path, r.Status)
		return nil
	}
	proxy.ErrorHandler = func(w http.ResponseWriter, r *http.Request, err error) {
		fmt.Fprintln(seen, "Lens:", r.Method, r.URL.Path, "no answer:", err)
		w.WriteHeader(http.StatusBadGateway)
	}
	server := httptest.NewServer(proxy)
	t.Cleanup(server.Close)
	return server.Listener.Addr().String()
}

// listen starts the package httpin alone and returns its address.
func listen(t *testing.T, origin string, read func(io.Reader, time.Time) (*event.Event, int, error), out *memory) string {
	t.Helper()
	log := &output{}
	settings := httpin.Settings{Address: "127.0.0.1:0", Keys: []string{browserKey}, Origins: []string{origin}, KeyLimit: 600, AddressLimit: 600}
	format := httpin.Format{Path: sentry.Path, Key: sentry.Key, KeyHeader: sentry.KeyHeader, Read: read, WhenSkipped: sentry.StopSending}
	source := httpin.New(settings, format, nil, slog.New(slog.NewTextHandler(log, nil)))
	ctx, stop := context.WithCancel(t.Context())
	done := make(chan error, 1)
	go func() { done <- source.Run(ctx, out) }()
	t.Cleanup(func() {
		stop()
		if err := <-done; err != nil {
			t.Error(err)
		}
		if t.Failed() {
			t.Logf("httpin said:\n%s", log)
		}
	})
	eventually(t, func() bool { return strings.Contains(log.String(), "address=") }, log.String)
	_, address, _ := strings.Cut(log.String(), "address=")
	return strings.Fields(address)[0]
}

func open(t *testing.T, browser, address string) {
	t.Helper()
	profile := t.TempDir()
	arguments := []string{"--headless", "--no-sandbox", "--no-first-run", "--disable-gpu", "--user-data-dir=" + profile, "--remote-debugging-port=0", "--enable-logging=stderr", address}
	if strings.Contains(filepath.Base(browser), "firefox") {
		arguments = []string{"--headless", "--no-remote", "--profile", profile, address}
		console := []byte(`user_pref("devtools.console.stdout.content", true);` + "\n") // Chromium has --enable-logging for this
		if err := os.WriteFile(filepath.Join(profile, "user.js"), console, 0o600); err != nil {
			t.Fatal(err)
		}
	}
	said := &output{}
	running := exec.Command(browser, arguments...)
	running.Stdout, running.Stderr = said, said
	running.Env = append(os.Environ(), "TZ=UTC") // the SDK sends it, and the examples are public
	running.WaitDelay = 5 * time.Second
	if err := running.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		_ = running.Process.Signal(os.Interrupt)
		late := time.AfterFunc(5*time.Second, func() { _ = running.Process.Kill() })
		_ = running.Wait()
		late.Stop()
		if t.Failed() {
			t.Logf("the browser said:\n%s", said)
		}
	})
}

// recorder keeps each envelope by the class of its error, or by the type of its first item.
type recorder struct {
	mutex     sync.Mutex
	envelopes map[string][]byte
}

func (r *recorder) read(body io.Reader, now time.Time) (*event.Event, int, error) {
	data, err := io.ReadAll(body)
	if err != nil {
		return nil, 0, err
	}
	e, skipped, err := sentry.Read(bytes.NewReader(data), now)
	name := "skipped"
	if e != nil {
		name = strings.ToLower(e.Errors[0].Class)
	}
	r.mutex.Lock()
	defer r.mutex.Unlock()
	if r.envelopes == nil {
		r.envelopes = map[string][]byte{}
	}
	if r.envelopes[name] == nil {
		r.envelopes[name] = data
	}
	return e, skipped, err
}

func (r *recorder) save(t *testing.T) {
	t.Helper()
	r.mutex.Lock()
	defer r.mutex.Unlock()
	for name, data := range r.envelopes {
		if err := os.WriteFile("../../internal/intake/sentry/testdata/browser-"+name+".envelope", data, 0o600); err != nil {
			t.Fatal(err)
		}
	}
}
