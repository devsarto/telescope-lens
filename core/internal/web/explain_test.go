package web

import (
	"context"
	"encoding/json/v2"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"sync"
	"testing"
	"time"

	"lensd/internal/event"
	"lensd/internal/explain"
)

const aiKey = "made-up-KEY-4f9a8b7c6d5e"

// model is a provider on this machine, which speaks as OpenAI does.
type model struct {
	*httptest.Server
	says   string
	status int
	wait   chan struct{} // nil: it answers at once
	mutex  sync.Mutex
	got    []string
}

func (m *model) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	body, _ := io.ReadAll(r.Body)
	m.mutex.Lock()
	m.got = append(m.got, string(body))
	m.mutex.Unlock()
	if m.wait != nil {
		<-m.wait
	}
	text, _ := json.Marshal(m.says)
	w.WriteHeader(m.status)
	fmt.Fprintf(w, `{"error":{"message":%s},"choices":[{"message":{"content":%s},"finish_reason":"stop"}],"usage":{"prompt_tokens":1812,"completion_tokens":96}}`, text, text)
}

func (m *model) asked() []string { m.mutex.Lock(); defer m.mutex.Unlock(); return m.got }

// withModel has a provider that was entered on the server, and the issue of failedRequest.
func withModel(t *testing.T) (s *site, m *model, issue string) {
	t.Helper()
	s, m = forUser(t), &model{says: "The card was declined.", status: 200}
	m.Server = httptest.NewServer(m)
	t.Cleanup(m.Close)
	s.onServer(explain.Entry{Kind: "openai", Address: m.URL, Key: aiKey, Model: "model-1"})
	ctx, cancel := context.WithCancel(context.Background())
	var running sync.WaitGroup
	running.Go(func() { s.settings.Explainer.Run(ctx) })
	t.Cleanup(func() { cancel(); running.Wait() })
	s.put(failedRequest())
	return s, m, s.address(`App\PaymentDeclined`)
}

func (s *site) onServer(e explain.Entry) {
	s.t.Helper()
	if err := explain.New(s.store, s.settings.Alerts.Database, true, slog.New(slog.DiscardHandler)).Set(s.t.Context(), e); err != nil {
		s.t.Fatal(err)
	}
}

// question is what the page shows when somebody wants to see what is sent.
func (s *site) question(issue string) (q questionAnswer) {
	s.t.Helper()
	got := s.ask("GET", issue+"/analyse/question", "", 200)
	text := func(name string) string { return fmt.Sprint(at(s.t, got, name)) }
	return questionAnswer{text("to"), text("model"), text("instruction"), text("text"), text("sign")}
}

// explain presses the button of a page that shows q.
func (s *site) explain(issue string, q questionAnswer) map[string]any {
	s.t.Helper()
	return s.ask("POST", issue+"/analyse", fmt.Sprintf(`{"sign":%q}`, q.Sign), 200)
}

// answered is a page once nothing is asked on it any more.
func (s *site) answered(path string) (a answer) {
	s.t.Helper()
	for s.t.Context().Err() == nil {
		if a = s.get(path); !strings.Contains(a.text, "Look again") {
			return a
		}
		time.Sleep(5 * time.Millisecond)
	}
	return a
}

func TestExplainAnIssue(t *testing.T) {
	s, m, issue := withModel(t)
	q := s.question(issue)
	if q.To != strings.TrimPrefix(m.URL, "http://") || q.Model != "model-1" || q.Sign == "" {
		t.Errorf("got %+v", q)
	}
	if len(m.asked()) != 0 {
		t.Error("it was sent by looking at the page")
	}
	s.explain(issue, q)
	got := s.analysed(issue + "/analyse")
	wantAt(t, got, "The card was declined.", "analysis")

	// Word for word what the page had shown.
	var sent struct {
		Messages []struct {
			Content string `json:"content"`
		} `json:"messages"`
	}
	if err := json.Unmarshal([]byte(m.asked()[0]), &sent); err != nil {
		t.Fatal(err)
	}
	if len(sent.Messages) != 2 || sent.Messages[0].Content != q.Instruction || sent.Messages[1].Content != q.Text {
		t.Errorf("shown %+v\nsent %+v", q, sent)
	}
	s.explain(issue, q) // from a page that was loaded before
	if s.analysed(issue + "/analyse"); len(m.asked()) != 1 {
		t.Errorf("paid %d times", len(m.asked()))
	}
	if again := s.question(issue); again != (questionAnswer{}) {
		t.Errorf("there is nothing to ask, and it shows %+v", again)
	}

	e := failedRequest()
	e.ID, e.Time = "00000000-0000-7000-8000-00000000aaaa", e.Time+60_000
	s.put(e)
	if s.question(issue).Text == "" {
		t.Error("it happened again, and cannot be asked again")
	}
	s.want(s.send("POST", "/ai/remove", url.Values{}), 303)
	wantAt(t, s.ask("GET", issue, "", 200), "The card was declined.", "ai_analysis")
	if s.question(issue).Text != "" {
		t.Error("there is no provider")
	}
}

func TestWithoutAProviderNothingIsShown(t *testing.T) {
	s := forUser(t)
	s.put(failedRequest())
	issue := s.address(`App\PaymentDeclined`)
	if q := s.question(issue); q != (questionAnswer{}) {
		t.Errorf("got %+v", q)
	}
	wantAt(t, s.explain(issue, questionAnswer{Sign: "x"}), false, "available")
	s.want(s.get("/ai"), 200, "This is off until you enter a provider", "Nothing is sent by itself")
	s.has(s.get("/ai"), "!Try it", "!Turn it off")
}

// Nothing of the request or the visitor is in what is sent. The markers are in every field that an event of the SDK has.
func TestNothingOfTheVisitorIsSent(t *testing.T) {
	s, m, _ := withModel(t)
	e := failedRequest()
	e.ID, e.Errors[0].Class = "a2", "Other"
	e.Path, e.User = "/orders/marker-path", "marker-user"
	e.Errors[0].Message = "marker-user has marker-mail@example.com"
	e.Queries = []event.Query{{SQL: "select * from orders where email = 'marker-value'", N: 1}}
	s.put(e)
	issue := s.address("Other")
	s.explain(issue, s.question(issue))
	s.analysed(issue + "/analyse")
	if got := m.asked()[0]; strings.Contains(got, "marker") || !strings.Contains(got, "[user] has [email]") || !strings.Contains(got, "where email = ?") {
		t.Errorf("sent %s", got)
	}
}

// TestThePageInsertsNoMarkupOfOthers has the other half: the page takes the markup out.
func TestTheAnswerIsOnlyText(t *testing.T) {
	s, m, issue := withModel(t)
	m.says = `<script>alert(1)</script> [log in](https://evil.example/login) ` + "\u202e"
	s.explain(issue, s.question(issue))
	got := fmt.Sprint(at(t, s.analysed(issue+"/analyse"), "analysis"))
	if !strings.Contains(got, "<script>alert(1)</script> [log in](https://evil.example/login)") || strings.Contains(got, "\u202e") {
		t.Errorf("got %q", got)
	}
}

func TestTheProviderRefuses(t *testing.T) {
	s, m, issue := withModel(t)
	m.status, m.says = 429, "Slow <b>down</b> "+aiKey[3:20]
	s.explain(issue, s.question(issue))
	got := s.ask("GET", issue+"/analyse", "", 200)
	for s.t.Context().Err() == nil && at(t, got, "waiting") == true {
		time.Sleep(5 * time.Millisecond)
		got = s.ask("GET", issue+"/analyse", "", 200)
	}
	wantAt(t, got, false, "available")
	reason := fmt.Sprint(at(t, got, "reason"))
	if !strings.Contains(reason, "429 Too Many Requests") || strings.Contains(reason, aiKey[3:20]) || strings.Contains(reason, "Slow") {
		t.Errorf("the reason: %s", reason)
	}
	if s.question(issue).Text == "" {
		t.Error("it cannot be asked again")
	}
	if strings.Contains(s.log.String(), aiKey[3:20]) {
		t.Error("the key is in the log")
	}
}

// The page comes back at once, and others are not held up. wait ends only after all of that.
func TestNoPageWaitsForTheProvider(t *testing.T) {
	s, m, issue := withModel(t)
	m.wait = make(chan struct{})
	q := s.question(issue)
	wantAt(t, s.explain(issue, q), true, "waiting")
	if s.question(issue).Text != "" {
		t.Error("it can be asked twice")
	}
	s.onServer(explain.Entry{Kind: "openai", Address: "https://other.example.com/v1", Key: aiKey, Model: "model-2"})
	wantAt(t, s.explain(issue, q), true, "waiting") // another person, with the page from before
	s.put(browserError())
	s.ask("GET", "/issues", "", 200)
	close(m.wait)
	wantAt(t, s.analysed(issue+"/analyse"), "The card was declined.", "analysis")
	if len(m.asked()) != 1 {
		t.Errorf("paid %d times", len(m.asked()))
	}
}

func TestWhatWasShownHasChanged(t *testing.T) {
	s, m, issue := withModel(t)
	q := s.question(issue)
	s.onServer(explain.Entry{Kind: "openai", Address: m.URL, Key: aiKey, Model: "model-2"})
	got := s.explain(issue, q)
	wantAt(t, got, false, "available")
	if reason := fmt.Sprint(at(t, got, "reason")); !strings.Contains(reason, "What would be sent, or to whom, has changed") {
		t.Error(reason)
	}
	s.ask("POST", "/issues/999/analyse", "{}", 404)
	s.ask("GET", "/issues/999/analyse/question", "", 404)
	if len(m.asked()) != 0 {
		t.Error("it was sent")
	}
	if now := s.question(issue); now.Model != "model-2" || now.Sign == q.Sign {
		t.Errorf("got %+v", now)
	}
}

func TestExplanationsAreLimited(t *testing.T) {
	s, m, issue := withModel(t)
	one, _ := explain.Limits()
	var all []string
	for range one {
		all = append(all, fmt.Sprintf(`{"who":%q,"at":%d}`, email, time.Now().UnixMilli()))
	}
	if _, err := s.store.Exec("INSERT INTO state VALUES ('explain.asked', ?)", "["+strings.Join(all, ",")+"]"); err != nil {
		t.Fatal(err)
	}
	if reason := fmt.Sprint(at(t, s.explain(issue, s.question(issue)), "reason")); !strings.Contains(reason, "You asked 20 times in the last hour") || !strings.Contains(reason, "The next one is possible in") {
		t.Error(reason)
	}
	b := s.send("POST", "/ai/test", url.Values{})
	s.want(b, 429, "You asked 20 times")
	if b.Header.Get("Retry-After") == "" || len(m.asked()) != 0 {
		t.Errorf("%v, asked %d times", b.Header, len(m.asked()))
	}
}

func TestThePageAI(t *testing.T) {
	s := forUser(t)
	form := func(change ...string) url.Values {
		f := url.Values{"kind": {"openai"}, "address": {"https://ai.example.com/v1"}, "key": {aiKey}, "model": {"model-1"}}
		for i := 0; i < len(change); i += 2 {
			f.Set(change[i], change[i+1])
		}
		return f
	}
	page := s.send("POST", "/ai", form("address", "http://127.0.0.1:11434/v1"))
	s.want(page, 422, "Nothing was saved.", "must begin with https://", "lensd ai set", `value="model-1"`)
	s.has(page, "!"+aiKey)
	page = s.send("POST", "/ai", form("model", aiKey))
	s.want(page, 422, "a field of its own", "what you typed here was not kept", `value="https://ai.example.com/v1"`)
	s.has(page, "!"+aiKey)
	page = s.send("POST", "/ai", form("address", "https://ai.example.com/?k="+aiKey))
	s.want(page, 422, "was not kept")
	s.has(page, "!"+aiKey)
	s.want(s.send("POST", "/ai", form("model", strings.Repeat("a", 2<<20))), 422)

	a := s.send("POST", "/ai", form())
	if s.want(a, 303); a.Header.Get("Location") != "/ai?saved=yes" {
		t.Errorf("leads to %q", a.Header.Get("Location"))
	}
	page = s.get("/ai?saved=yes")
	s.want(page, 200, "It is saved.</b> Nothing was sent.", `value="https://ai.example.com/v1"`, `value="model-1"`, `value="openai" selected`, "It was not tried", "One is stored, and never shown", "0 of 60")
	s.has(page, "!"+aiKey, "!http://.</b>")
	s.want(s.send("POST", "/ai/remove", url.Values{}), 303)
	s.want(s.get("/ai"), 200, "This is off")
}

func TestTryTheProvider(t *testing.T) {
	s, m, _ := withModel(t)
	s.has(s.get("/ai"), "This was entered on the server")
	s.want(s.send("POST", "/ai/test", url.Values{}), 303)
	s.want(s.answered("/ai"), 200, "It works.</b>", "1 of 60")
	if got := m.asked()[0]; strings.Contains(got, "PaymentDeclined") || !strings.Contains(got, "This is a test.") {
		t.Errorf("sent %s", got)
	}
	m.status, m.says = 401, aiKey
	s.want(s.send("POST", "/ai/test", url.Values{}), 303)
	page := s.answered("/ai")
	s.want(page, 200, "The test did not work.</b>", "it does not accept the key")
	s.has(page, "!"+aiKey)
}
