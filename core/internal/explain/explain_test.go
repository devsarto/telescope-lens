package explain

import (
	"compress/gzip"
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
	"lensd/internal/reach"
)

const (
	key      = "test-KEY-4f9a8b7c6d5e-made-up"
	lastSeen = 1_798_740_000_000
)

var kindsToTry = []string{"anthropic", "openai"}

// provided is a provider on this machine.
type provided struct {
	*httptest.Server
	mutex  sync.Mutex
	bodies []string
	paths  []string
	heads  []http.Header
	answer http.HandlerFunc
}

func serve(t *testing.T, answer http.HandlerFunc) *provided {
	t.Helper()
	p := &provided{answer: answer}
	p.Server = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		p.mutex.Lock()
		p.bodies, p.paths, p.heads = append(p.bodies, string(body)), append(p.paths, r.URL.Path), append(p.heads, r.Header.Clone())
		p.mutex.Unlock()
		r.Body = io.NopCloser(strings.NewReader(string(body)))
		p.answer(w, r)
	}))
	t.Cleanup(p.Close)
	return p
}

func (p *provided) asked() int { p.mutex.Lock(); defer p.mutex.Unlock(); return len(p.bodies) }

// says is a good answer in the way of a kind. end is why it ended, in words of that kind.
func says(kind, text, end string) http.HandlerFunc {
	quoted, _ := json.Marshal(text)
	body := fmt.Sprintf(`{"id":"1","type":"message","content":[{"type":"thinking","thinking":"hidden"},{"type":"text","text":%s}],"stop_reason":%q,"usage":{"input_tokens":812,"output_tokens":96}}`, quoted, end)
	if kind == "openai" {
		body = fmt.Sprintf(`{"id":"1","choices":[{"index":0,"message":{"role":"assistant","content":%s,"refusal":null},"finish_reason":%q}],"usage":{"prompt_tokens":812,"completion_tokens":96,"total_tokens":908}}`, quoted, end)
	}
	return func(w http.ResponseWriter, _ *http.Request) { io.WriteString(w, body) }
}

func answers(status int, body string, header ...string) http.HandlerFunc {
	return func(w http.ResponseWriter, _ *http.Request) {
		for i := 0; i < len(header); i += 2 {
			w.Header().Set(header[i], header[i+1])
		}
		w.WriteHeader(status)
		io.WriteString(w, body)
	}
}

type fixture struct {
	*Explainer
	t     *testing.T
	store *sql.DB
	path  string
}

func newFixture(t *testing.T) *fixture {
	t.Helper()
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	store, err := db.Open(path)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { store.Close() })
	f := &fixture{Explainer: New(store, path, true, slog.New(slog.DiscardHandler)), t: t, store: store, path: path}
	for id := range 100 {
		f.exec("INSERT INTO issues (id, fingerprint, spot, class, message, place, count, first_seen, last_seen) VALUES (?, ?, '', '', '', '', 1, 0, 0)", id+1, fmt.Sprint(id))
	}
	return f
}

func (f *fixture) exec(statement string, values ...any) {
	f.t.Helper()
	if _, err := f.store.Exec(statement, values...); err != nil {
		f.t.Fatal(err)
	}
}

// with sets a provider, and runs what Ask begins until the test ends.
func with(t *testing.T, kind string, answer http.HandlerFunc) (*fixture, *provided) {
	t.Helper()
	f, p := newFixture(t), serve(t, answer)
	f.set(Entry{Kind: kind, Address: p.URL, Key: key, Model: "model-1"})
	f.begin()
	return f, p
}

func (f *fixture) begin() (stop func()) {
	ctx, cancel := context.WithCancel(context.Background())
	var running sync.WaitGroup
	running.Go(func() { f.Run(ctx) })
	stop = func() { cancel(); running.Wait() }
	f.t.Cleanup(stop)
	return stop
}

func (f *fixture) set(e Entry) {
	f.t.Helper()
	if err := f.Set(f.t.Context(), e); err != nil {
		f.t.Fatal(err)
	}
}

func (f *fixture) wanted(issue int64) Wanted {
	f.t.Helper()
	s, err := f.Look(f.t.Context(), f.store)
	if err != nil {
		f.t.Fatal(err)
	}
	q := NewQuestion(About{Errors: []event.Error{{Class: "E", Message: fmt.Sprint("issue ", issue)}}})
	return Wanted{Issue: issue, Who: "jane@example.com", Question: q, Sign: f.Sign(s, q), Error: time.UnixMilli(lastSeen), LastSeen: time.UnixMilli(lastSeen)}
}

func (f *fixture) ask(issue int64) {
	f.t.Helper()
	if err := f.Ask(f.t.Context(), f.wanted(issue)); err != nil {
		f.t.Fatal(err)
	}
}

func (f *fixture) of(issue int64) Explanation {
	f.t.Helper()
	x, err := f.Of(f.t.Context(), f.store, issue, time.UnixMilli(lastSeen))
	if err != nil {
		f.t.Fatal(err)
	}
	return x
}

// ended waits until the question about an issue has an end.
func (f *fixture) ended(issue int64) Explanation {
	f.t.Helper()
	for f.t.Context().Err() == nil {
		if x := f.of(issue); x.Asking.IsZero() {
			return x
		}
		time.Sleep(5 * time.Millisecond)
	}
	return Explanation{}
}

// hidesKey looks at every row, and at a text that people see.
func (f *fixture) hidesKey(shown string) {
	f.t.Helper()
	rows, err := db.ReadAll(f.t.Context(), f.store, func(rows *sql.Rows) (row string, err error) { err = rows.Scan(&row); return row, err }, "SELECT CAST(value AS TEXT) FROM state")
	if err != nil {
		f.t.Fatal(err)
	}
	if all := shown + strings.Join(rows, "\n"); leaks(all, key) {
		f.t.Errorf("a part of the key is in\n%s", all)
	}
}

func TestAnAnswer(t *testing.T) {
	for _, kind := range kindsToTry {
		t.Run(kind, func(t *testing.T) {
			f, p := with(t, kind, says(kind, "The card was declined.\n\nLook at Gateway.", map[string]string{"anthropic": "end_turn", "openai": "stop"}[kind]))
			if f.of(1).Text != "" || p.asked() != 0 {
				t.Error("something was sent before anybody asked")
			}
			f.ask(1)
			x := f.ended(1)
			if x.Text != "The card was declined.\n\nLook at Gateway." || x.Model != "model-1" || "http://"+x.To != p.URL || x.In != 812 || x.Out != 96 || x.Cut || x.Failed != "" ||
				x.Error.UnixMilli() != lastSeen || time.Since(x.Asked) > time.Hour || x.MayAsk() {
				t.Errorf("got %+v", x)
			}
			want, _ := kindOf(kind)
			if p.paths[0] != want.path || p.heads[0].Get("Authorization") != "Bearer "+key || (kind == "anthropic") != (p.heads[0].Get("anthropic-version") == "2026-10-21") {
				t.Errorf("got %s %v", p.paths[0], p.heads[0])
			}
			body, _ := json.Marshal(want.body("model-1", f.wanted(1).Question, false))
			if p.bodies[0] != string(body) {
				t.Errorf("sent %s", p.bodies[0])
			}
			for _, head := range p.heads { // what Go adds itself, and ours
				for name := range head {
					if !strings.Contains("|Accept|Accept-Encoding|Content-Length|Content-Type|User-Agent|Connection|Anthropic-Version|Authorization|", "|"+name+"|") {
						t.Errorf("the header %s was sent", name)
					}
				}
			}
			f.ask(1) // it is there
			if f.of(1).Asking != (time.Time{}) || p.asked() != 1 {
				t.Errorf("paid %d times", p.asked())
			}
			if s, _ := f.Look(t.Context(), f.store); !s.Used {
				t.Error("it is not noted that something was sent")
			}
			f.hidesKey(fmt.Sprintf("%+v", x))
		})
	}
}

func TestANewAnswer(t *testing.T) {
	f, p := with(t, "openai", says("openai", "First.", "stop"))
	f.ask(1)
	f.ended(1)
	later := time.UnixMilli(lastSeen + 1)
	if x, _ := f.Of(t.Context(), f.store, 1, later); !x.HasNewer || !x.MayAsk() || x.Text != "First." {
		t.Errorf("got %+v", x)
	}
	w := f.wanted(1)
	w.LastSeen = later
	p.answer = answers(500, `{"error":{"message":"odd"}}`)
	if err := f.Ask(t.Context(), w); err != nil {
		t.Fatal(err)
	}
	if x := f.ended(1); x.Text != "First." || !strings.Contains(x.Failed, "odd") { // the one from before stays
		t.Errorf("got %+v", x)
	}
	p.answer = says("openai", "Second.", "stop")
	if err := f.Ask(t.Context(), w); err != nil {
		t.Fatal(err)
	}
	f.ended(1)
	if x, _ := f.Of(t.Context(), f.store, 1, later); x.Text != "Second." || x.Failed != "" || x.MayAsk() {
		t.Errorf("got %+v", x)
	}
	f.set(Entry{Kind: "openai", Address: p.URL, Model: "model-2"})
	if x := f.of(1); !x.IsOther || !x.MayAsk() {
		t.Errorf("with another model: %+v", x)
	}
	if err := f.Remove(t.Context()); err != nil {
		t.Fatal(err)
	}
	if x := f.of(1); x.Text != "Second." || x.IsOther {
		t.Errorf("when it is off: %+v", x)
	}
	if err := f.Ask(t.Context(), w); !errors.Is(err, ErrOff) {
		t.Errorf("got %v", err)
	}
}

// What a provider can answer, and what a person reads then. None of it has the key, and only a good one is an answer.
func TestWhatAProviderCanAnswer(t *testing.T) {
	back := func(status int) http.HandlerFunc { // our request, as some proxies show it
		return func(w http.ResponseWriter, r *http.Request) {
			body, _ := io.ReadAll(r.Body)
			all, _ := json.Marshal(fmt.Sprintf("%v %s", r.Header, body))
			w.WriteHeader(status)
			fmt.Fprintf(w, `{"error":{"message":%s},"content":[{"type":"text","text":%s}],"stop_reason":"end_turn","choices":[{"message":{"content":%s},"finish_reason":"stop"}]}`, all, all, all)
		}
	}
	part := key[5:17]
	for name, test := range map[string]struct {
		answer map[string]http.HandlerFunc // by kind, or one for both
		text   string
		cut    bool
		failed string
	}{
		"cut": {answer: map[string]http.HandlerFunc{"anthropic": says("anthropic", "It is", "max_tokens"), "openai": says("openai", "It is", "length")}, text: "It is", cut: true},
		"the thinking took it all": {answer: map[string]http.HandlerFunc{"anthropic": says("anthropic", "", "max_tokens"), "openai": says("openai", "", "length")},
			failed: "a model that thinks less. It used 812 tokens for the question and 96 for the answer all the same"},
		"no text": {answer: map[string]http.HandlerFunc{"anthropic": says("anthropic", " \n", "end_turn"), "openai": says("openai", " \n", "stop")}, failed: "no text in it. It used 812 tokens for the question and 96 for the answer all the same"},
		"refused by the model": {answer: map[string]http.HandlerFunc{"anthropic": says("anthropic", "I", "refusal"), "openai": says("openai", "I", "content_filter")},
			failed: "the model refused to answer this. It used 812 tokens for the question and 96 for the answer all the same"},
		"refused in words":         {answer: map[string]http.HandlerFunc{"openai": answers(200, `{"choices":[{"message":{"content":null,"refusal":"I cannot."},"finish_reason":"stop"}]}`)}, failed: "the model refused to answer this. It can have cost something all the same"},
		"half of it, then a fault": {answer: map[string]http.HandlerFunc{"openai": says("openai", "It is", "error"), "anthropic": says("anthropic", "It is", "server_timeout")}, text: "It is", cut: true},
		"a fault before the first word": {answer: map[string]http.HandlerFunc{"openai": answers(200, `{"choices":[{"message":{"content":""},"finish_reason":"error","error":{"code":502,"message":"The one behind is down."}}]}`)},
			failed: "had a fault. It said: “The one behind is down.”. It can have cost something"},
		"200 with an error":             {answer: both(answers(200, `{"error":{"code":402,"message":"No credit is left."}}`)), failed: "had a fault. It said: “No credit is left.”"},
		"200 with the key in the error": {answer: both(answers(200, `{"error":{"message":"bad `+part+`"}}`)), failed: "had a fault. It can have cost something"},
		"parts":                         {answer: map[string]http.HandlerFunc{"openai": answers(200, `{"choices":[{"message":{"content":[{"type":"thinking","thinking":[{"type":"text","text":"hidden"}]},{"type":"text","text":"It is "},{"type":"text","text":"this."}]},"finish_reason":"stop"}]}`)}, text: "It is this."},
		"a fault":                       {answer: both(answers(500, `{}`)), failed: "answered 500 Internal Server Error: it is overloaded or has a fault. Try again later."},
		"wrong key":                     {answer: both(answers(401, `{"error":{"message":"Incorrect key `+part+`"}}`)), failed: "answered 401 Unauthorized: it does not accept the key"},
		"no such model":                 {answer: both(answers(404, `{"error":{"type":"not_found_error","message":"model: model-1"}}`)), failed: "are the name of the model and the address right? It said: “model: model-1”"},
		"limit":                         {answer: both(answers(429, `{"error":{"message":"Slow down."}}`, "Retry-After", "17")), failed: "It says to wait 17 seconds. It said: “Slow down.”"},
		"overloaded":                    {answer: both(answers(529, `{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}`)), failed: "answered 529: it is overloaded or has a fault. Try again later. It said: “Overloaded”"},
		"an error as text":              {answer: both(answers(400, `{"error":"bad\u202e\n<b>thing</b>"}`)), failed: "It said: “bad <b>thing</b>”"},
		"long words":                    {answer: both(answers(400, `{"message":"`+strings.Repeat("ä", 5000)+`"}`)), failed: strings.Repeat("ä", 300) + "…"},
		"part of the key":               {answer: both(answers(400, `{"error":{"message":"bad header `+part+`"}}`)), failed: "answered 400 Bad Request"},
		"back, as an error":             {answer: both(back(400)), failed: "answered 400 Bad Request"},
		"back, as an answer":            {answer: both(back(200)), failed: "had the key in it"},
		"another address":               {answer: both(answers(307, "", "Location", "http://127.0.0.1:1/")), failed: "another address"},
		"a page":                        {answer: both(answers(200, "<html>Welcome")), failed: "speak as "},
		"empty":                         {answer: both(answers(200, "{}")), failed: "speak as "},
		"nothing":                       {answer: both(answers(200, "")), failed: "speak as "},
		"the line broke": {answer: both(func(w http.ResponseWriter, _ *http.Request) {
			io.WriteString(w, `{"content"`)
			w.(http.Flusher).Flush()
			panic(http.ErrAbortHandler)
		}), failed: "cut off on its way"},
		"no answer at all":     {answer: both(func(http.ResponseWriter, *http.Request) { panic(http.ErrAbortHandler) }), failed: "did not give a proper answer"},
		"signs nobody can see": {answer: map[string]http.HandlerFunc{"openai": says("openai", "a\u202eb\U000e0041\x1b[2J\u200b\r\n\n\n\n\nc", "stop")}, text: "ab[2J\n\nc"},
		"markup stays text":    {answer: map[string]http.HandlerFunc{"openai": says("openai", "<script>x</script> [a](https://example.com)", "stop")}, text: "<script>x</script> [a](https://example.com)"},
	} {
		for kind, answer := range test.answer {
			t.Run(name+" "+kind, func(t *testing.T) {
				t.Parallel()
				f, p := with(t, kind, answer)
				f.ask(1)
				x := f.ended(1)
				if x.Text != test.text || x.Cut != test.cut || (test.failed == "") != (x.Failed == "") || !strings.Contains(x.Failed, test.failed) {
					t.Errorf("got %+v", x)
				}
				if !x.MayAsk() && test.cut {
					t.Error("one that was cut cannot be asked again")
				}
				if p.asked() != 1 && name != "back, as an error" {
					t.Errorf("asked %d times", p.asked())
				}
				if strings.Contains(x.Failed, "hidden") || strings.Contains(x.Failed, p.URL) {
					t.Errorf("got %s", x.Failed)
				}
				f.hidesKey(fmt.Sprintf("%+v", x))
			})
		}
	}
}

func both(answer http.HandlerFunc) map[string]http.HandlerFunc {
	return map[string]http.HandlerFunc{"anthropic": answer, "openai": answer}
}

// flood writes 100 MB, and says how much was taken.
func flood(taken *int64, done chan<- struct{}, packed bool) http.HandlerFunc {
	return func(w http.ResponseWriter, _ *http.Request) {
		defer close(done)
		var out io.Writer = w
		if packed {
			w.Header().Set("Content-Encoding", "gzip")
			zip := gzip.NewWriter(w)
			defer zip.Close()
			out = zip
		}
		io.WriteString(out, `{"content":[{"type":"text","text":"`)
		part := []byte(strings.Repeat("a", 1<<20))
		for range 100 {
			n, err := out.Write(part)
			if *taken += int64(n); err != nil {
				return
			}
		}
	}
}

func TestAnAnswerOf100MB(t *testing.T) {
	for _, packed := range []bool{false, true} {
		var taken int64
		done := make(chan struct{})
		f, _ := with(t, "anthropic", flood(&taken, done, packed))
		f.ask(1)
		if x := f.ended(1); !strings.Contains(x.Failed, "larger than 1 MB") || x.Text != "" {
			t.Errorf("got %+v", x)
		}
		<-done
		if !packed && taken > 50<<20 { // what is on the way is in the buffers of the system
			t.Errorf("%d MB were taken", taken>>20)
		}
	}
	// One that can be read is cut.
	f, _ := with(t, "openai", says("openai", strings.Repeat("ä ", 50_000), "stop"))
	f.ask(1)
	if x := f.ended(1); !x.Cut || len(x.Text) > maxShown+len("…") || !strings.HasSuffix(x.Text, "…") {
		t.Errorf("%d bytes, %v", len(x.Text), x.Cut)
	}
}

// Some know only the older name of the limit, and say which one they do not know.
func TestTheOlderNameOfTheLimit(t *testing.T) {
	f, p := with(t, "openai", nil)
	p.answer = func(w http.ResponseWriter, r *http.Request) {
		if body, _ := io.ReadAll(r.Body); strings.Contains(string(body), "max_completion_tokens") {
			answers(422, `{"detail":[{"type":"extra_forbidden","loc":["body","max_completion_tokens"]}]}`)(w, r)
			return
		}
		says("openai", "Fine.", "stop")(w, r)
	}
	f.ask(1)
	if x := f.ended(1); x.Text != "Fine." || p.asked() != 2 || !strings.Contains(p.bodies[1], `"max_tokens":8000`) {
		t.Errorf("got %+v %q", x, p.bodies)
	}
}

// slowly answers when the test says so, or when nobody waits any more.
func slowly(answer http.HandlerFunc) (slow http.HandlerFunc, begun chan struct{}, goOn chan struct{}) {
	begun, goOn = make(chan struct{}, 10), make(chan struct{})
	return func(w http.ResponseWriter, r *http.Request) {
		begun <- struct{}{}
		select {
		case <-goOn:
			answer(w, r)
		case <-r.Context().Done():
		}
	}, begun, goOn
}

func TestASlowProvider(t *testing.T) {
	slow, begun, _ := slowly(nil)
	f := newFixture(t)
	p := serve(t, slow)
	f.set(Entry{Kind: "anthropic", Address: p.URL, Key: key, Model: "m"})
	f.timeout = 300 * time.Millisecond
	f.begin()
	f.ask(1)
	<-begun
	if x := f.ended(1); !strings.Contains(x.Failed, "did not answer in time. It can have cost") {
		t.Errorf("got %+v", x)
	}
}

// The database is free while a provider thinks, and others see that it was asked.
func TestTwoPeopleAtOncePayOnce(t *testing.T) {
	slow, begun, goOn := slowly(says("openai", "Fine.", "stop"))
	f, p := with(t, "openai", slow)
	w := f.wanted(1)
	var all sync.WaitGroup
	failed := make(chan error, 10)
	for n := range 10 {
		all.Go(func() {
			w := w
			w.Who = fmt.Sprint(n)
			if err := f.Ask(t.Context(), w); err != nil && !errors.Is(err, ErrBusy) {
				failed <- err
			}
		})
	}
	all.Wait()
	close(failed)
	for err := range failed {
		t.Error(err)
	}
	<-begun
	if x := f.of(1); x.Asking.IsZero() || x.MayAsk() {
		t.Errorf("got %+v", x)
	}
	f.exec("INSERT INTO state VALUES ('other', 1)") // it waits for nobody
	close(goOn)
	if x := f.ended(1); x.Text != "Fine." || p.asked() != 1 {
		t.Errorf("paid %d times, got %+v", p.asked(), x)
	}
	if n, _ := f.Asked(t.Context(), f.store); n != 1 {
		t.Errorf("%d questions count", n)
	}
}

func TestOnlySomeAreAskedAtOnce(t *testing.T) {
	slow, begun, goOn := slowly(says("openai", "Fine.", "stop"))
	f, p := with(t, "openai", slow)
	for n := range atOnce {
		f.ask(int64(n + 1))
		<-begun
	}
	if err := f.Ask(t.Context(), f.wanted(50)); !errors.Is(err, ErrBusy) {
		t.Errorf("got %v", err)
	}
	close(goOn)
	for n := range atOnce {
		f.ended(int64(n + 1))
	}
	for err := ErrBusy; errors.Is(err, ErrBusy) && t.Context().Err() == nil; { // the place is free a moment after the answer is there
		err = f.Ask(t.Context(), f.wanted(50))
	}
	if x := f.ended(50); x.Text != "Fine." || p.asked() != atOnce+1 {
		t.Errorf("got %+v", x)
	}
}

// lensd was stopped while it asked. The next one does not wait, and does not ask again by itself.
func TestARestartWhileOneIsAsked(t *testing.T) {
	slow, begun, _ := slowly(nil)
	f := newFixture(t)
	p := serve(t, slow)
	f.set(Entry{Kind: "openai", Address: p.URL, Key: key, Model: "m"})
	stop := f.begin()
	f.ask(1)
	<-begun
	stop()
	if f.of(1).Asking.IsZero() {
		t.Error("the row was changed while lensd stopped")
	}
	f.Explainer = New(f.store, f.path, true, slog.New(slog.DiscardHandler))
	f.begin()
	x := f.of(1)
	if !x.Asking.IsZero() || !strings.Contains(x.Failed, "stopped before the answer came. It can have cost") || !x.MayAsk() {
		t.Errorf("got %+v", x)
	}
	if p.asked() != 1 {
		t.Errorf("asked %d times", p.asked())
	}
	p.answer = says("openai", "Fine.", "stop")
	f.ask(1)
	if x := f.ended(1); x.Text != "Fine." {
		t.Errorf("got %+v", x)
	}
}

func TestTheEndCouldNotBeStored(t *testing.T) {
	f := newFixture(t)
	for passed, isLost := range map[time.Duration]bool{timeout: false, lostAfter + time.Second: true, -time.Hour: true} {
		asked := time.Now().Add(-passed).UnixMilli()
		f.exec(upsert, issueKey(1), fmt.Sprintf(`{"try":{"id":"x","by":%q,"asked":%d}}`, f.run, asked))
		if x := f.of(1); x.Asking.IsZero() != isLost {
			t.Errorf("after %v: %+v", passed, x)
		}
	}
	f.exec(upsert, issueKey(1), `{damaged`)
	if x := f.of(1); x != (Explanation{}) {
		t.Errorf("a damaged row: %+v", x)
	}
}

// The limits are in the database, so a restart does not begin them again.
func TestLimitsOfAnHour(t *testing.T) {
	f, p := newFixture(t), serve(t, says("openai", "Fine.", "stop"))
	f.set(Entry{Kind: "openai", Address: p.URL, Key: key, Model: "model-1"})
	note := func(who string, times int, ago time.Duration) {
		t.Helper()
		if err := inTransaction(t.Context(), f.store, func(tx *sql.Tx) error {
			for range times {
				if err := count(t.Context(), tx, who, time.Now().Add(-ago)); err != nil {
					return err
				}
			}
			return nil
		}); err != nil {
			t.Fatal(err)
		}
	}
	refused := func(who string, isOwn bool) {
		t.Helper()
		w := f.wanted(1)
		w.Who = who
		limit, ok := errors.AsType[*LimitError](f.Ask(t.Context(), w))
		if !ok || limit.IsOwn != isOwn || limit.Wait <= 25*time.Minute || limit.Wait > 30*time.Minute {
			t.Errorf("%s: %v", who, limit)
		}
		if x := f.of(1); x != (Explanation{}) || p.asked() != 0 {
			t.Errorf("it was asked: %+v", x)
		}
	}
	note("jane", perPerson, 30*time.Minute)
	refused("jane", true)
	f.Explainer = New(f.store, f.path, true, slog.New(slog.DiscardHandler))
	refused("jane", true)
	note("joe", perPerson, 30*time.Minute)
	note("ann", perHour-2*perPerson, 30*time.Minute)
	refused("eve", false)
	if err := f.AskTest(t.Context(), "eve"); err == nil {
		t.Error("a test has no limit")
	}

	f.exec("DELETE FROM state WHERE key = ?", keyAsked)
	note("jane", perPerson, 61*time.Minute)
	f.begin()
	w := f.wanted(1)
	w.Who = "jane"
	if err := f.Ask(t.Context(), w); err != nil || f.ended(1).Text != "Fine." {
		t.Errorf("after an hour: %v", err)
	}
}

func TestOnlyWhatWasShownIsSent(t *testing.T) {
	f, p := with(t, "openai", says("openai", "Fine.", "stop"))
	shown := f.wanted(1)
	for name, change := range map[string]func(w *Wanted){
		"another text":  func(w *Wanted) { w.Question.Text += "x" },
		"another order": func(w *Wanted) { w.Question.Instruction += "x" },
		"nothing":       func(w *Wanted) { w.Question = Question{}; w.Sign = f.Sign(Settings{}, Question{}) },
	} {
		w := shown
		change(&w)
		if err := f.Ask(t.Context(), w); !errors.Is(err, ErrChanged) {
			t.Errorf("%s: %v", name, err)
		}
	}
	other := serve(t, says("openai", "Fine.", "stop"))
	for _, e := range []Entry{{Kind: "openai", Address: p.URL, Model: "model-2"}, {Kind: "openai", Address: other.URL, Key: key, Model: "model-1"}, {Kind: "anthropic", Address: p.URL, Key: key, Model: "model-1"}} {
		f.set(e)
		if err := f.Ask(t.Context(), shown); !errors.Is(err, ErrChanged) {
			t.Errorf("%+v: %v", e, err)
		}
	}
	if n, _ := f.Asked(t.Context(), f.store); p.asked()+other.asked()+n != 0 {
		t.Error("something was sent, or counts")
	}
}

func TestTheTest(t *testing.T) {
	f, p := with(t, "anthropic", says("anthropic", "It works.", "end_turn"))
	x, err := f.Test(t.Context())
	if err != nil || x.Text != "It works." || x.In != 812 || strings.Contains(p.bodies[0], "developer") {
		t.Errorf("got %v %+v %s", err, x, p.bodies[0])
	}
	ended := func() Explanation {
		for {
			if x, err := f.Tried(t.Context(), f.store); err != nil || x.Asking.IsZero() {
				return x
			}
			time.Sleep(5 * time.Millisecond)
		}
	}
	p.answer = answers(401, "{}")
	if err := f.AskTest(t.Context(), "jane"); err != nil {
		t.Fatal(err)
	}
	if x := ended(); !strings.Contains(x.Failed, "does not accept the key") || x.Text != "" {
		t.Errorf("got %+v", x)
	}
	if _, err := f.Test(t.Context()); err == nil {
		t.Error("the command says that it works")
	}
	// What comes back after the settings were changed says nothing about the new ones.
	slow, begun, goOn := slowly(says("anthropic", "It works.", "end_turn"))
	p.answer = slow
	if err := f.AskTest(t.Context(), "jane"); err != nil {
		t.Fatal(err)
	}
	<-begun
	if x, _ := f.Tried(t.Context(), f.store); "http://"+x.AskingTo != p.URL {
		t.Errorf("got %+v", x)
	}
	f.set(Entry{Kind: "anthropic", Address: p.URL, Model: "model-2"})
	close(goOn)
	for len(f.places) > 0 {
		time.Sleep(time.Millisecond)
	}
	if x := ended(); x != (Explanation{}) {
		t.Errorf("got %+v", x)
	}
}

// The command runs beside a lensd, which must not take its question for one of its own that was lost.
func TestTheCommandBesideALensd(t *testing.T) {
	slow, begun, goOn := slowly(says("openai", "It works.", "stop"))
	f, p := with(t, "openai", slow)
	command := New(f.store, f.path, true, slog.New(slog.DiscardHandler))
	ask := func(during func()) Explanation {
		done := make(chan error)
		go func() { _, err := command.Test(t.Context()); done <- err }()
		<-begun
		during()
		goOn <- struct{}{}
		if err := <-done; err != nil {
			t.Error(err)
		}
		x, err := f.Tried(t.Context(), f.store)
		if err != nil {
			t.Error(err)
		}
		return x
	}
	if x := ask(func() {
		if x, _ := f.Tried(t.Context(), f.store); x != (Explanation{}) {
			t.Errorf("while it asks: %+v", x)
		}
	}); x.Text != "It works." {
		t.Errorf("got %+v", x)
	}
	if x := ask(func() { f.set(Entry{Kind: "openai", Address: p.URL, Model: "model-2"}) }); x != (Explanation{}) {
		t.Errorf("after the settings were changed: %+v", x)
	}
}

func TestSettings(t *testing.T) {
	f := newFixture(t)
	page := New(f.store, f.path, false, slog.New(slog.DiscardHandler)) // what the dashboard uses
	const own = "https://ai.example.com/v1"
	for name, test := range map[string]struct {
		entry Entry
		want  string
		hide  string
	}{
		"no kind":              {Entry{Key: key, Model: "m"}, "anthropic or openai", ""},
		"no key":               {Entry{Kind: "anthropic", Model: "m"}, "enter the key", ""},
		"no key for OpenAI":    {Entry{Kind: "openai", Model: "m"}, "enter the key", ""},
		"no model":             {Entry{Kind: "openai", Key: key}, "name of the model", ""},
		"a model with a space": {Entry{Kind: "openai", Key: key, Model: "a b"}, "name of the model", ""},
		"a key with a line":    {Entry{Kind: "openai", Key: "abc\r\nX-Header: 1", Model: "m"}, "not a key", ""},
		"http":                 {Entry{Kind: "openai", Address: "http://ai.example.com", Model: "m"}, "must begin with https://", ""},
		"no address":           {Entry{Kind: "openai", Address: "file:///etc/passwd", Model: "m"}, "not an address", ""},
		"a key in the address": {Entry{Kind: "openai", Address: "https://ai.example.com/?key=abc", Model: "m"}, "a field of its own", "address"},
		"a user in it":         {Entry{Kind: "openai", Address: "https://jane:pass@ai.example.com", Model: "m"}, "a field of its own", "address"},
		"the key in the model": {Entry{Kind: "openai", Key: key, Model: key}, "a field of its own", "model"},
		"only in the model":    {Entry{Kind: "anthropic", Model: "sk-ant-api03-abcdefghijklmnop"}, "a field of its own", "model"},
		"a random model":       {Entry{Kind: "openai", Model: "gskabcdefghijklmnopqrstuvwxyz0123456789"}, "a field of its own", "model"},
	} {
		err := page.Set(t.Context(), test.entry)
		wrong, ok := errors.AsType[*WrongError](err)
		if !ok || !strings.Contains(wrong.Error(), test.want) || strings.Join(wrong.Hide, " ") != test.hide || leaks(wrong.Error(), key) {
			t.Errorf("%s: %v %+v", name, err, wrong)
		}
	}
	if s, err := page.Look(t.Context(), f.store); err != nil || s.IsSet {
		t.Errorf("something was saved: %+v %v", s, err)
	}

	set := func(e *Explainer, entry Entry, want string) Settings {
		t.Helper()
		err := e.Set(t.Context(), entry)
		if want == "" && err != nil || want != "" && (err == nil || !strings.Contains(err.Error(), want)) {
			t.Errorf("%+v: %v", entry, err)
		}
		s, err := e.Look(t.Context(), f.store)
		if err != nil || s.Problem != "" {
			t.Errorf("got %+v %v", s, err)
		}
		f.hidesKey(fmt.Sprintf("%+v", s))
		return s
	}
	if s := set(page, Entry{Kind: "openai", Address: own + "/chat/completions/", Key: key, Model: "org/model:8b"}, ""); s.Address != own || s.To != "ai.example.com" || !s.HasKey || s.Near {
		t.Errorf("got %+v", s)
	}
	if s := set(page, Entry{Kind: "openai", Address: own, Model: "other"}, ""); !s.HasKey || s.Model != "other" {
		t.Errorf("without a new key: %+v", s)
	}
	set(page, Entry{Kind: "openai", Address: "https://elsewhere.example.com", Model: "m"}, "enter it again")
	set(page, Entry{Kind: "anthropic", Model: "m"}, "enter it again")
	// Who changes the address in the database does not get the key there.
	f.exec("UPDATE state SET value = replace(value, 'ai.example.com', 'bad.example.com') WHERE key = ?", keyProvider)
	if s, _ := page.Look(t.Context(), f.store); s.Problem == "" {
		t.Error("the key goes to another place")
	}
	// Ollama: only the command may enter it, and what it allowed ends with a change on the page.
	if err := page.Remove(t.Context()); err != nil {
		t.Fatal(err)
	}
	const ollama = "http://127.0.0.1:11434/v1"
	if s := set(f.Explainer, Entry{Kind: "openai", Address: ollama, Model: "m"}, ""); !s.Near || s.HasKey || s.Unprotected() {
		t.Errorf("got %+v", s)
	}
	if s := set(page, Entry{Kind: "openai", Address: ollama, Model: "m2"}, ""); !s.Near || s.Model != "m2" {
		t.Errorf("got %+v", s)
	}
	if s := set(page, Entry{Kind: "openai", Address: own, Model: "m"}, ""); s.Near {
		t.Errorf("got %+v", s)
	}
	set(page, Entry{Kind: "openai", Address: ollama, Model: "m"}, "must begin with https://")
	if s := (Settings{Address: "http://10.0.0.1/v1"}); !s.Unprotected() {
		t.Error("http in a network is not unprotected")
	}
	if err := os.Remove(f.path + ".key"); err != nil {
		t.Fatal(err)
	}
}

// What was entered on the page reaches no private address, also when a name leads there.
func TestPrivateAddresses(t *testing.T) {
	p := serve(t, says("openai", "Fine.", "stop"))
	for _, address := range []string{p.URL, strings.Replace(p.URL, "127.0.0.1", "localhost", 1)} {
		_, err := send(t.Context(), provider{Kind: "openai", Address: address, Model: "m"}, test)
		if !errors.Is(err, reach.ErrNear) || !strings.Contains(err.Error(), setCommand) {
			t.Errorf("%s: %v", address, err)
		}
		if _, err := send(t.Context(), provider{Kind: "openai", Address: address, Model: "m", Near: true}, test); err != nil {
			t.Errorf("%s from the command: %v", address, err)
		}
	}
	if _, err := send(t.Context(), provider{Kind: "openai", Address: "http://169.254.169.254", Model: "m", Near: true}, test); !errors.Is(err, reach.ErrNever) {
		t.Errorf("got %v", err)
	}
	if p.asked() != 2 {
		t.Errorf("asked %d times", p.asked())
	}
}

func TestAnExplanationGoesWithItsIssue(t *testing.T) {
	f, _ := with(t, "openai", says("openai", "Fine.", "stop"))
	for _, id := range []int64{1, 2, 10} {
		f.ask(id)
		f.ended(id)
		for len(f.places) > 0 {
			time.Sleep(time.Millisecond)
		}
	}
	f.exec("DELETE FROM issues WHERE id = 1")
	f.ask(3)
	f.ended(3)
	if f.of(1) != (Explanation{}) || f.of(2).Text == "" || f.of(10).Text == "" {
		t.Error("the wrong ones are gone")
	}
	if s, _ := f.Look(t.Context(), f.store); !s.IsSet {
		t.Error("the settings are gone")
	}
}
