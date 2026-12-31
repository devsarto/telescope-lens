package httpin

import (
	"bytes"
	"cmp"
	"compress/gzip"
	"context"
	"database/sql"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/http/httptest"
	"path/filepath"
	"runtime"
	"strings"
	"sync"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
)

const (
	key    = "public1"
	origin = "https://shop.example.com"
)

// sink writes like the pipeline does: the message and what the source adds, or neither.
type sink struct {
	db     *sql.DB
	hold   chan struct{} // when it is there, storing a message waits for it
	mutex  sync.Mutex
	stored []string
	fail   error
}

func (s *sink) Store(ctx context.Context, batch []event.Event, also func(*sql.Tx) error) error {
	if s.hold != nil && len(batch) > 0 {
		<-s.hold
	}
	s.mutex.Lock()
	defer s.mutex.Unlock()
	if s.fail != nil {
		return s.fail
	}
	tx, err := s.db.BeginTx(ctx, nil)
	if err != nil {
		return err
	}
	defer tx.Rollback()
	if err := also(tx); err != nil {
		return err
	}
	for _, e := range batch {
		s.stored = append(s.stored, e.ID)
	}
	return tx.Commit()
}

func (s *sink) count() int {
	s.mutex.Lock()
	defer s.mutex.Unlock()
	return len(s.stored)
}

func (s *sink) failWith(err error) {
	s.mutex.Lock()
	defer s.mutex.Unlock()
	s.fail = err
}

// plain is a format for these tests: the body is the id of a message, or a word.
var plain = Format{
	Path: "/in/{project}/",
	Key: func(r *http.Request) string {
		return cmp.Or(r.URL.Query().Get("key"), r.Header.Get("X-Key"))
	},
	KeyHeader: "X-Key",
	Read: func(body io.Reader, _ time.Time) (*event.Event, int, error) {
		data, err := io.ReadAll(body)
		switch {
		case err != nil:
			return nil, 0, err
		case string(data) == "bad":
			return nil, 0, errors.New("bad")
		case string(data) == "skip":
			return nil, 2, nil
		}
		return &event.Event{ID: string(data[:min(len(data), 32)])}, 0, nil
	},
	WhenSkipped: [2]string{"X-Skipped", "yes"},
}

type safeBuffer struct {
	mutex sync.Mutex
	text  bytes.Buffer
}

func (b *safeBuffer) Write(p []byte) (int, error) {
	b.mutex.Lock()
	defer b.mutex.Unlock()
	return b.text.Write(p)
}

func (b *safeBuffer) String() string {
	b.mutex.Lock()
	defer b.mutex.Unlock()
	return b.text.String()
}

type place struct {
	*HTTP
	out  *sink
	log  *safeBuffer
	url  string
	stop func() error
}

func start(t *testing.T, change func(*HTTP, *sink)) place {
	t.Helper()
	store, err := db.Open(filepath.Join(t.TempDir(), "lens.sqlite"))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { store.Close() })
	settings := Settings{Address: "127.0.0.1:0", Keys: []string{key, "public2"}, Origins: []string{origin}, KeyLimit: 10_000, AddressLimit: 1000}
	if err := settings.Check(); err != nil {
		t.Fatal(err)
	}
	log := &safeBuffer{}
	p := place{HTTP: New(settings, plain, store, slog.New(slog.NewTextHandler(log, nil))), out: &sink{db: store}, log: log}
	p.retryFor = 50 * time.Millisecond
	if change != nil {
		change(p.HTTP, p.out)
	}
	ctx, cancel := context.WithCancel(t.Context())
	done := make(chan error, 1)
	go func() { done <- p.Run(ctx, p.out) }()
	p.stop = sync.OnceValue(func() error { cancel(); return <-done })
	t.Cleanup(func() {
		if err := p.stop(); err != nil {
			t.Error(err)
		}
	})
	until(t, func() bool { return strings.Contains(log.String(), "address=") })
	_, address, _ := strings.Cut(log.String(), "address=")
	p.url = "http://" + strings.Fields(address)[0]
	return p
}

func until(t *testing.T, ok func() bool) {
	t.Helper()
	for end := time.Now().Add(20 * time.Second); !ok(); time.Sleep(5 * time.Millisecond) {
		if time.Now().After(end) {
			t.Fatal("it did not happen")
		}
	}
}

func (p place) open() int {
	p.room.mutex.Lock()
	defer p.room.mutex.Unlock()
	return p.room.all
}

// post sends a message; more are pairs of header names and values.
func (p place) post(t *testing.T, body string, more ...string) *http.Response {
	t.Helper()
	return p.do(t, "POST", key, body, more...)
}

// do can run beside the test, so it never ends it. A request that fails has the status 0.
func (p place) do(t *testing.T, method, key, body string, more ...string) *http.Response {
	t.Helper()
	r, err := http.NewRequest(method, p.url+"/in/1/?key="+key, strings.NewReader(body))
	if err != nil {
		t.Error(err)
		return &http.Response{}
	}
	r.Header.Set("Origin", origin)
	for i := 0; i < len(more); i += 2 {
		r.Header.Set(more[i], more[i+1])
	}
	answer, err := http.DefaultClient.Do(r)
	if err != nil {
		t.Error(err)
		return &http.Response{}
	}
	_, _ = io.Copy(io.Discard, answer.Body)
	answer.Body.Close()
	return answer
}

func want(t *testing.T, answer *http.Response, status int) {
	t.Helper()
	if answer.StatusCode != status {
		t.Errorf("got %s, want %d", answer.Status, status)
	}
}

func (p place) wantCount(t *testing.T, name string, n int64) {
	t.Helper()
	counts, err := p.Counts(t.Context())
	if err != nil || counts[name] != n {
		t.Errorf("counts %v %v, want %s %d", counts, err, name, n)
	}
}

func id(n int) string { return fmt.Sprintf("%032x", n) }

func pack(t *testing.T, data []byte) string {
	t.Helper()
	var packed bytes.Buffer
	w := gzip.NewWriter(&packed)
	if _, err := w.Write(data); err != nil {
		t.Fatal(err)
	}
	if err := w.Close(); err != nil {
		t.Fatal(err)
	}
	return packed.String()
}

func TestStoresPlainAndPacked(t *testing.T) {
	p := start(t, nil)
	answer := p.post(t, id(1))
	want(t, answer, 200)
	if answer.Header.Get("Access-Control-Allow-Origin") != origin || answer.Header.Get("X-Skipped") != "" {
		t.Errorf("headers %v", answer.Header)
	}
	want(t, p.post(t, pack(t, []byte(id(2))), "Content-Encoding", "gzip"), 200)
	if got := fmt.Sprint(p.out.stored); got != fmt.Sprint([]string{id(1), id(2)}) {
		t.Errorf("stored %s", got)
	}
}

func TestPreflight(t *testing.T) {
	p := start(t, nil)
	answer := p.do(t, "OPTIONS", "", "")
	want(t, answer, 204)
	if answer.Header.Get("Access-Control-Allow-Origin") != origin || answer.Header.Get("Access-Control-Allow-Methods") != "POST" ||
		answer.Header.Get("Access-Control-Allow-Headers") != "Content-Type, Content-Encoding, X-Key" ||
		answer.Header.Get("Access-Control-Expose-Headers") != "Retry-After, X-Skipped" {
		t.Errorf("headers %v", answer.Header)
	}
	want(t, p.do(t, "POST", "", id(1), "X-Key", key), 200)
	want(t, p.do(t, "GET", key, ""), 405)
}

func TestWhoMayNotSend(t *testing.T) {
	p := start(t, nil)
	want(t, p.do(t, "POST", "wrong", id(1)), 403)
	want(t, p.do(t, "POST", "", id(1)), 403)
	for _, foreign := range []string{"https://evil.example", "null", "", origin + ".evil.example", "http://shop.example.com"} {
		answer := p.post(t, id(1), "Origin", foreign)
		want(t, answer, 403)
		if answer.Header.Get("Access-Control-Allow-Origin") != "" {
			t.Errorf("%s may read the answer", foreign)
		}
	}
	want(t, p.do(t, "OPTIONS", "", "", "Origin", "https://evil.example"), 403)
	if p.out.count() != 0 {
		t.Error("something was stored")
	}
	p.wantCount(t, countDenied, 8)
}

func TestBadMessages(t *testing.T) {
	p := start(t, nil)
	want(t, p.post(t, "bad"), 400)
	want(t, p.post(t, "not gzip", "Content-Encoding", "gzip"), 400)
	want(t, p.post(t, pack(t, []byte(id(1)))[:20], "Content-Encoding", "gzip"), 400)
	want(t, p.post(t, id(1), "Content-Encoding", "br"), 415)
	want(t, p.post(t, strings.Repeat("x", maxBody+1)), 413)
	want(t, p.post(t, strings.Repeat("x", maxBody)), 200)
	want(t, p.post(t, pack(t, make([]byte, maxUnpacked)), "Content-Encoding", "gzip"), 200)
	want(t, p.post(t, pack(t, make([]byte, maxUnpacked+1)), "Content-Encoding", "gzip"), 413)
	p.wantCount(t, countRefused, 6)
}

// 40 MB in 40 KB, 10 times.
func TestGzipBombs(t *testing.T) {
	bomb := pack(t, make([]byte, 40<<20))
	p := start(t, nil)
	var before, after runtime.MemStats
	runtime.ReadMemStats(&before)
	var all sync.WaitGroup
	for range 10 {
		all.Go(func() { want(t, p.post(t, bomb, "Content-Encoding", "gzip"), 413) })
	}
	all.Wait()
	runtime.ReadMemStats(&after)
	// All that was ever allocated, also what was freed: 4 MB each, in a buffer that grows step by step.
	if used := (after.TotalAlloc - before.TotalAlloc) >> 20; used > 350 {
		t.Errorf("%d MB for 10 bombs of %d bytes", used, len(bomb))
	}
}

func TestSkippedIsCountedAndSaid(t *testing.T) {
	p := start(t, nil)
	answer := p.post(t, "skip")
	want(t, answer, 200)
	if answer.Header.Get("X-Skipped") != "yes" {
		t.Errorf("headers %v", answer.Header)
	}
	p.wantCount(t, countSkipped, 2)

	// The count stays when it goes from memory to the database, and when that fails.
	p.save(t.Context(), p.out)
	if len(p.counts.copy()) != 0 {
		t.Error("not saved")
	}
	p.wantCount(t, countSkipped, 2)
	p.out.failWith(errors.New("full"))
	want(t, p.post(t, "skip"), 200)
	p.save(t.Context(), p.out)
	p.wantCount(t, countSkipped, 4)
}

func TestTheSameMessageIsStoredOnce(t *testing.T) {
	p := start(t, nil)
	var all sync.WaitGroup
	for range 8 {
		all.Go(func() { want(t, p.post(t, id(1)), 200) })
	}
	all.Wait()
	if p.out.count() != 1 {
		t.Errorf("stored %d times", p.out.count())
	}
	p.wantCount(t, countRepeated, 7)
}

func TestMessagesAreForgottenAfterAWhile(t *testing.T) {
	p := start(t, nil)
	if _, err := p.db.Exec("INSERT INTO state VALUES ('http.seen', 1), ('http.sef', 1)"); err != nil {
		t.Fatal(err)
	}
	for _, step := range []struct {
		before time.Duration
		stored int
	}{{-time.Hour, 1}, {time.Hour, 2}} {
		want(t, p.post(t, id(1)), 200)
		if err := p.out.Store(t.Context(), nil, forget(time.Now().Add(step.before))); err != nil {
			t.Fatal(err)
		}
		want(t, p.post(t, id(1)), 200)
		if p.out.count() != step.stored {
			t.Errorf("forgot what is older than %v: stored %d times", step.before, p.out.count())
		}
	}
	var others int
	if err := p.db.QueryRow("SELECT count(*) FROM state WHERE key IN ('http.seen', 'http.sef')").Scan(&others); err != nil || others != 2 {
		t.Errorf("other keys were deleted: %d left, %v", others, err)
	}
}

func TestFailingStore(t *testing.T) {
	p := start(t, nil)
	p.out.failWith(errors.New("the disk is full"))
	answer := p.post(t, id(1))
	want(t, answer, 503)
	if answer.Header.Get("Retry-After") != "" { // the SDK would drop every error until then
		t.Errorf("headers %v", answer.Header)
	}
	p.wantCount(t, countBusy, 1)

	// It was not stored, so the next try is not taken for a repeat.
	p.out.failWith(nil)
	want(t, p.post(t, id(1)), 200)
	if p.out.count() != 1 {
		t.Errorf("stored %d", p.out.count())
	}
}

func TestStoringIsTriedAgain(t *testing.T) {
	p := start(t, func(h *HTTP, s *sink) { h.retryFor, s.fail = 20*time.Second, errors.New("busy") })
	time.AfterFunc(400*time.Millisecond, func() { p.out.failWith(nil) })
	want(t, p.post(t, id(1)), 200)
	if p.out.count() != 1 {
		t.Errorf("stored %d", p.out.count())
	}
	p.wantCount(t, countRepeated, 0)
}

// A page that is closed sends its last error and does not wait for the answer.
func TestStoredAlthoughTheClientLeft(t *testing.T) {
	hold := make(chan struct{})
	p := start(t, func(_ *HTTP, s *sink) { s.hold = hold })
	ctx, leave := context.WithCancel(t.Context())
	r, err := http.NewRequestWithContext(ctx, "POST", p.url+"/in/1/?key="+key, strings.NewReader(id(1)))
	if err != nil {
		t.Fatal(err)
	}
	r.Header.Set("Origin", origin)
	left := make(chan struct{})
	go func() {
		defer close(left)
		if answer, err := http.DefaultClient.Do(r); err == nil {
			answer.Body.Close()
			t.Error("it was answered")
		}
	}()
	until(t, func() bool { return p.open() == 1 })
	leave()
	<-left
	time.Sleep(50 * time.Millisecond) // for the server to notice
	close(hold)
	until(t, func() bool { return p.out.count() == 1 })
}

func TestLimitForAnAddress(t *testing.T) {
	p := start(t, func(h *HTTP, _ *sink) { h.requests.limit = 5 })
	from := func(address string) *http.Response { return p.post(t, "skip", "X-Forwarded-For", "6.6.6.6, "+address) }
	for range 5 {
		want(t, from("203.0.113.1"), 200)
	}
	answer := from("203.0.113.1")
	want(t, answer, 429)
	var seconds int
	if _, err := fmt.Sscan(answer.Header.Get("Retry-After"), &seconds); err != nil || seconds < 1 || seconds > 60 {
		t.Errorf("Retry-After %q", answer.Header.Get("Retry-After"))
	}
	want(t, from("203.0.113.2"), 200)
	p.wantCount(t, countLimited, 1)
}

// Requests without an error, such as sessions, do not use up what a key has for errors.
func TestLimitForAKey(t *testing.T) {
	p := start(t, func(h *HTTP, _ *sink) { h.errors.limit = 3 })
	for n := range 3 {
		want(t, p.post(t, "skip"), 200)
		want(t, p.post(t, id(n)), 200)
	}
	want(t, p.post(t, id(4)), 429)
	want(t, p.post(t, "bad"), 429) // refused before it is read
	want(t, p.do(t, "POST", "public2", id(5)), 200)
	if p.out.count() != 4 {
		t.Errorf("stored %d", p.out.count())
	}
}

func TestHintWhenAllShareOneLimit(t *testing.T) {
	const hint = "all visitors probably share"
	for name, test := range map[string]struct {
		change func(*HTTP, *sink)
		header []string
		want   int
	}{
		"requests":          {func(h *HTTP, _ *sink) { h.requests.limit = 1 }, nil, 1},
		"errors":            {func(h *HTTP, _ *sink) { h.addressErrors.limit = 1 }, nil, 1},
		"the key":           {func(h *HTTP, _ *sink) { h.errors.limit = 1 }, nil, 0},
		"the proxy says it": {func(h *HTTP, _ *sink) { h.requests.limit = 1 }, []string{"X-Forwarded-For", "203.0.113.1"}, 0},
	} {
		p := start(t, test.change)
		want(t, p.post(t, id(0), test.header...), 200)
		for n := range 5 {
			want(t, p.post(t, id(n+1), test.header...), 429)
		}
		if got := strings.Count(p.log.String(), hint); got != test.want {
			t.Errorf("%s: said %d times\n%s", name, got, p.log)
		}
	}
}

// One address cannot use up what a key has.
func TestErrorLimitForAnAddress(t *testing.T) {
	p := start(t, func(h *HTTP, _ *sink) { h.addressErrors.limit = 2 })
	from := func(address string, n int) *http.Response { return p.post(t, id(n), "X-Forwarded-For", address) }
	want(t, from("203.0.113.1", 1), 200)
	want(t, from("203.0.113.1", 2), 200)
	answer := from("203.0.113.1", 3)
	want(t, answer, 429)
	if answer.Header.Get("Retry-After") == "" {
		t.Errorf("headers %v", answer.Header)
	}
	want(t, from("203.0.113.2", 4), 200)
	if used := p.errors.names[key]; used != 3 {
		t.Errorf("the key was charged %d times", used)
	}
	if h := New(Settings{KeyLimit: 600}, plain, nil, nil); h.addressErrors.limit != 60 {
		t.Errorf("limit %d", h.addressErrors.limit)
	}
}

// Many at once, more than there is room for: only a few are in memory, and what was answered with 200 is
// stored.
func TestFlood(t *testing.T) {
	p := start(t, func(h *HTTP, _ *sink) { h.errors.limit = 400 })
	const senders, each = 60, 20
	var mutex sync.Mutex
	statuses := map[int]int{}
	most := 0
	var all sync.WaitGroup
	for s := range senders {
		all.Go(func() {
			for n := range each {
				status := p.post(t, id(s*each+n), "X-Forwarded-For", fmt.Sprintf("203.0.113.%d", s)).StatusCode
				open := p.open()
				mutex.Lock()
				statuses[status]++
				most = max(most, open)
				mutex.Unlock()
			}
		})
	}
	all.Wait()
	if statuses[200] != 400 || statuses[429] != senders*each-400 || p.out.count() != 400 || most > maxOpen {
		t.Errorf("answers %v, %d stored, %d open", statuses, p.out.count(), most)
	}
}

func TestNoRoom(t *testing.T) {
	hold := make(chan struct{})
	p := start(t, func(h *HTTP, s *sink) { h.room.wait, s.hold = 50*time.Millisecond, hold })
	var all sync.WaitGroup
	for n := range maxOpenByAddress {
		all.Go(func() { want(t, p.post(t, id(n)), 200) })
	}
	until(t, func() bool { return p.open() == maxOpenByAddress })
	answer := p.post(t, id(100))
	want(t, answer, 503)
	if answer.Header.Get("Retry-After") != "" {
		t.Errorf("headers %v", answer.Header)
	}
	close(hold)
	all.Wait()
	want(t, p.post(t, id(100)), 200)
	if p.out.count() != maxOpenByAddress+1 {
		t.Errorf("stored %d", p.out.count())
	}
}

// Slow clients from one address take their part of the room and no more, and are cut off in the end.
func TestSlowClients(t *testing.T) {
	p := start(t, func(h *HTTP, _ *sink) { h.readTimeout = 2 * time.Second })
	dial := func(text string) net.Conn {
		conn, err := net.Dial("tcp", strings.TrimPrefix(p.url, "http://"))
		if err != nil {
			t.Fatal(err)
		}
		t.Cleanup(func() { conn.Close() })
		fmt.Fprint(conn, text)
		return conn
	}
	slow := []net.Conn{dial("POST /in/1/ HTTP/1.1\r\nHost: ")}
	for range maxOpenByAddress {
		slow = append(slow, dial("POST /in/1/?key="+key+" HTTP/1.1\r\nHost: x\r\nOrigin: "+origin+
			"\r\nX-Forwarded-For: 203.0.113.9\r\nContent-Length: 1000\r\n\r\nslow"))
	}
	until(t, func() bool { return p.open() == maxOpenByAddress })
	began := time.Now()
	want(t, p.post(t, id(1)), 200)
	if took := time.Since(began); took > time.Second {
		t.Errorf("another client waited %v", took)
	}
	for _, conn := range slow {
		_ = conn.SetReadDeadline(time.Now().Add(10 * time.Second))
		if _, err := io.ReadAll(conn); err != nil {
			t.Errorf("not cut off: %v", err)
		}
	}
	until(t, func() bool { return p.open() == 0 })
}

func TestTooManyConnections(t *testing.T) {
	p := start(t, nil)
	p.connections.Store(maxConnections)
	if answer, err := http.Get(p.url); err == nil {
		answer.Body.Close()
		t.Error("it was let in")
	}
	p.connections.Store(0)
	want(t, p.post(t, id(1)), 200)
}

// Without this, everybody would be refused after the first 1,000 connections.
func TestConnectionsAreCountedDown(t *testing.T) {
	p := start(t, nil)
	var open []net.Conn
	for range 20 {
		conn, err := net.Dial("tcp", strings.TrimPrefix(p.url, "http://"))
		if err != nil {
			t.Fatal(err)
		}
		open = append(open, conn)
	}
	until(t, func() bool { return p.connections.Load() == 20 })
	for _, conn := range open {
		conn.Close()
	}
	until(t, func() bool { return p.connections.Load() == 0 })
}

func TestCountsAndOldMessagesAreTidiedWhileRunning(t *testing.T) {
	p := start(t, func(h *HTTP, _ *sink) {
		h.saveEvery, h.forgetEvery = 10*time.Millisecond, 10*time.Millisecond
		old := time.Now().Add(-rememberFor - time.Minute).UnixMilli()
		if _, err := h.db.Exec("INSERT INTO state VALUES ('http.seen.old', ?)", old); err != nil {
			t.Fatal(err)
		}
	})
	want(t, p.post(t, id(1)), 200)
	want(t, p.post(t, "skip"), 200)
	until(t, func() bool {
		saved, err := db.ReadCounts(t.Context(), p.db, countSkipped)
		return err == nil && saved[countSkipped] == 2
	})
	until(t, func() bool {
		var old, young int
		err := p.db.QueryRow("SELECT count(*) FILTER (WHERE key = 'http.seen.old'), count(*) FROM state WHERE key LIKE 'http.seen.%'").Scan(&old, &young)
		return err == nil && old == 0 && young == 1
	})
	p.wantCount(t, countSkipped, 2)
	if h := New(Settings{}, plain, nil, nil); h.saveEvery != 10*time.Second || h.forgetEvery != time.Hour {
		t.Errorf("every %v and %v", h.saveEvery, h.forgetEvery)
	}
}

func TestStopFinishesWhatItBegan(t *testing.T) {
	hold := make(chan struct{})
	p := start(t, func(_ *HTTP, s *sink) { s.hold = hold })
	want(t, p.post(t, "skip"), 200)
	answered := make(chan int, 1)
	go func() { answered <- p.post(t, id(1)).StatusCode }()
	until(t, func() bool { return p.open() == 1 })
	time.AfterFunc(100*time.Millisecond, func() { close(hold) })
	if err := p.stop(); err != nil {
		t.Error(err)
	}
	if status := <-answered; status != 200 || p.out.count() != 1 {
		t.Errorf("status %d, %d stored", status, p.out.count())
	}
	if saved, err := db.ReadCounts(t.Context(), p.db, countSkipped); err != nil || saved[countSkipped] != 2 {
		t.Errorf("counts at the end: %v %v", saved, err)
	}
}

func TestOffWithoutAnAddress(t *testing.T) {
	if err := New(Settings{}, plain, nil, nil).Run(t.Context(), nil); err != nil {
		t.Error(err)
	}
}

func TestPortTaken(t *testing.T) {
	taken, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	store, err := db.Open(filepath.Join(t.TempDir(), "lens.sqlite"))
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	log := &safeBuffer{}
	settings := Settings{Address: taken.Addr().String(), Keys: []string{key}, Origins: []string{origin}, KeyLimit: 10, AddressLimit: 10}
	h := New(settings, plain, store, slog.New(slog.NewTextHandler(log, nil)))
	h.listenEvery = 10 * time.Millisecond
	p := place{HTTP: h, out: &sink{db: store}, url: "http://" + settings.Address}
	ctx, stop := context.WithCancel(t.Context())
	done := make(chan error, 1)
	go func() { done <- h.Run(ctx, p.out) }()

	until(t, func() bool { return strings.Contains(log.String(), "messages over HTTP are off") })
	p.wantCount(t, listening, 0)
	taken.Close()
	until(t, func() bool { return h.listening.Load() == 1 })
	want(t, p.post(t, id(1)), 200)
	p.wantCount(t, listening, 1)
	stop()
	if err := <-done; err != nil {
		t.Error(err)
	}
	p.wantCount(t, listening, 0)
}

func TestClientAddress(t *testing.T) {
	for _, test := range []struct {
		from      string
		forwarded []string
		want      string
	}{
		{"203.0.113.5:1", nil, "203.0.113.5"},
		{"203.0.113.5:1", []string{"6.6.6.6"}, "203.0.113.5"}, // not from a proxy of the user
		{"127.0.0.1:1", nil, "127.0.0.1"},
		{"127.0.0.1:1", []string{"198.51.100.7"}, "198.51.100.7"},
		{"10.0.0.2:1", []string{"6.6.6.6, 198.51.100.7"}, "198.51.100.7"},
		{"127.0.0.1:1", []string{"6.6.6.6", "7.7.7.7,198.51.100.7"}, "198.51.100.7"},
		{"127.0.0.1:1", []string{"198.51.100.7, nonsense"}, "127.0.0.1"},
		{"127.0.0.1:1", []string{""}, "127.0.0.1"},
		{"[::1]:1", []string{"2001:db8:1:2:3:4:5:6"}, "2001:db8:1:2::/64"},
		{"[2001:db8:1:2:9::1]:1", nil, "2001:db8:1:2::/64"},
		{"[::ffff:203.0.113.5]:1", nil, "203.0.113.5"},
		{"127.0.0.1:1", []string{"::ffff:203.0.113.5"}, "203.0.113.5"},
	} {
		r := httptest.NewRequest("POST", "/", nil)
		r.RemoteAddr = test.from
		for _, line := range test.forwarded {
			r.Header.Add("X-Forwarded-For", line)
		}
		if got := clientAddress(r); got != test.want {
			t.Errorf("%s %q: got %s, want %s", test.from, test.forwarded, got, test.want)
		}
	}
}

func TestPerMinute(t *testing.T) {
	now := time.Now()
	p := newPerMinute(2)
	p.take("a", now)
	p.take("a", now)
	if wait := p.take("a", now.Add(20*time.Second)); wait != 40*time.Second {
		t.Errorf("waits %v", wait)
	}
	next := now.Add(time.Minute)
	if p.take("b", now) != 0 || p.take("a", next) != 0 {
		t.Error("refused")
	}
	for n := range maxNames {
		p.take(fmt.Sprint(n), next)
	}
	// Full: a new name may go on and is not kept, and a known one keeps its limit.
	for range 3 {
		if p.take("new", next) != 0 {
			t.Error("a new name was refused")
		}
	}
	if p.take("a", next) != 0 || p.take("a", next) == 0 || p.look("a", next) == 0 || p.look("b", next) != 0 || len(p.names) != maxNames {
		t.Errorf("%d names", len(p.names))
	}
}

func TestSettings(t *testing.T) {
	good := Settings{Address: "127.0.0.1:1", Keys: []string{"a_1"},
		Origins: []string{"https://a.example", "http://localhost:3000", "https://xn--mnchen-3ya.example", "http://[::1]:3000", "https://a.example:80"}, KeyLimit: 1, AddressLimit: 1}
	anywhere := good
	anywhere.Address = "[::]:4871"
	if err := errors.Join(good.Check(), anywhere.Check(), Settings{}.Check()); err != nil {
		t.Error(err)
	}
	for name, spoil := range map[string]func(*Settings){
		"no key":        func(s *Settings) { s.Keys = nil },
		"empty key":     func(s *Settings) { s.Keys = []string{""} },
		"odd key":       func(s *Settings) { s.Keys = []string{"a-b"} },
		"no origin":     func(s *Settings) { s.Origins = nil },
		"every origin":  func(s *Settings) { s.Origins = []string{"*"} },
		"with a slash":  func(s *Settings) { s.Origins = []string{"https://a.example/"} },
		"capitals":      func(s *Settings) { s.Origins = []string{"https://A.example"} },
		"no scheme":     func(s *Settings) { s.Origins = []string{"a.example"} },
		"no name":       func(s *Settings) { s.Origins = []string{"https://"} },
		"some origins":  func(s *Settings) { s.Origins = []string{"https://*.example.com"} },
		"a path":        func(s *Settings) { s.Origins = []string{"https://a.example/shop"} },
		"usual port":    func(s *Settings) { s.Origins = []string{"https://a.example:443"} },
		"usual port 80": func(s *Settings) { s.Origins = []string{"http://a.example:80"} },
		"half a port":   func(s *Settings) { s.Origins = []string{"https://a.example:"} },
		"zero in front": func(s *Settings) { s.Origins = []string{"https://a.example:0443"} },
		"no such port":  func(s *Settings) { s.Origins = []string{"https://a.example:99999"} },
		"port 0":        func(s *Settings) { s.Origins = []string{"https://a.example:0"} },
		"not English":   func(s *Settings) { s.Origins = []string{"https://münchen.example"} },
		"one is wrong":  func(s *Settings) { s.Origins = append(s.Origins, "x") },
		"only keys":     func(s *Settings) { s.Address, s.Origins = "", nil },
		"only origins":  func(s *Settings) { s.Address, s.Keys = "", nil },
		"no host":       func(s *Settings) { s.Address = ":4871" },
		"no port":       func(s *Settings) { s.Address = "127.0.0.1" },
		"empty port":    func(s *Settings) { s.Address = "127.0.0.1:" },
		"odd port":      func(s *Settings) { s.Address = "127.0.0.1:http" },
		"large port":    func(s *Settings) { s.Address = "127.0.0.1:65536" },
		"key limit":     func(s *Settings) { s.KeyLimit = 0 },
		"address limit": func(s *Settings) { s.AddressLimit = 0 },
	} {
		s := good
		spoil(&s)
		if s.Check() == nil {
			t.Errorf("%s: no error", name)
		}
	}
}
