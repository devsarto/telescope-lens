package web

import (
	"context"
	"encoding/json/v2"
	"fmt"
	"html"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"net/url"
	"regexp"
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

var hidden = regexp.MustCompile(`<input type="hidden" name="(sign|error)" value="([^"]*)">`)

// explain presses the button of a page.
func (s *site) explain(issue string, page answer) answer {
	s.t.Helper()
	form := url.Values{}
	for _, field := range hidden.FindAllStringSubmatch(page.text, -1) {
		form.Set(field[1], field[2])
	}
	if form.Get("sign") == "" {
		s.t.Fatalf("no button:\n%s", page.text)
	}
	return s.send("POST", issue+"/explain", form)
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
	page := s.get(issue)
	host := strings.TrimPrefix(m.URL, "http://")
	s.want(page, 200, "<button>Explain</button>", "sends the text below to <b>"+host+"</b>, for the model <bdi>model-1</bdi>", "<details open>", "Nothing is sent before you press it")
	if len(m.asked()) != 0 {
		t.Error("it was sent by looking at the page")
	}
	a := s.explain(issue, page)
	if s.want(a, 303); a.Header.Get("Location") != issue {
		t.Errorf("leads to %q", a.Header.Get("Location"))
	}
	after := s.answered(issue)
	s.want(after, 200, `<blockquote class="answer" dir="auto">The card was declined.</blockquote>`, "it can be wrong", "<bdi>model-1</bdi> at "+host, "1,812 tokens for the question and 96 for the answer")
	s.has(after, "!<button>Explain", "!"+aiKey)

	// Word for word what the page had shown.
	var sent struct {
		Messages []struct {
			Content string `json:"content"`
		} `json:"messages"`
	}
	if err := json.Unmarshal([]byte(m.asked()[0]), &sent); err != nil {
		t.Fatal(err)
	}
	for _, message := range sent.Messages {
		if !strings.Contains(html.UnescapeString(page.text), `<pre tabindex="0">`+message.Content+"</pre>") {
			t.Errorf("the page had not shown\n%s", message.Content)
		}
	}
	s.want(s.explain(issue, page), 303) // from a page that was loaded before
	if s.answered(issue); len(m.asked()) != 1 {
		t.Errorf("paid %d times", len(m.asked()))
	}

	e := failedRequest()
	e.ID, e.Time = "00000000-0000-7000-8000-00000000aaaa", e.Time+60_000
	s.put(e)
	s.want(s.get(issue), 200, "It happened again since then.", "<button>Explain it again</button>", "The card was declined.", "<details><summary>")
	s.want(s.send("POST", "/ai/remove", url.Values{}), 303)
	s.has(s.get(issue), "The card was declined.</blockquote>", "!<button>Explain")
}

func TestWithoutAProviderNothingIsShown(t *testing.T) {
	s := forUser(t)
	s.put(failedRequest())
	issue := s.address(`App\PaymentDeclined`)
	s.has(s.get(issue), "!Explanation by AI", "!Explain")
	s.want(s.send("POST", issue+"/explain", url.Values{"sign": {"x"}}), 409, "issue")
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
	s.want(s.explain(issue, s.get(issue)), 303)
	s.answered(issue)
	if got := m.asked()[0]; strings.Contains(got, "marker") || !strings.Contains(got, "[user] has [email]") || !strings.Contains(got, "where email = ?") {
		t.Errorf("sent %s", got)
	}
}

func TestTheAnswerIsOnlyText(t *testing.T) {
	s, m, issue := withModel(t)
	m.says = `<script>alert(1)</script><img src=x onerror=alert(1)> [log in](https://evil.example/login) https://evil.example </blockquote><form action="/logout"> ` + "\u202e"
	s.want(s.explain(issue, s.get(issue)), 303)
	page := s.answered(issue)
	s.want(page, 200, "&lt;script&gt;alert(1)&lt;/script&gt;&lt;img src=x", "[log in](https://evil.example/login)")
	s.has(page, "!<script", "!<img src=x", `!href="https://evil`, `!action="/logout"> `, "!\u202e")
	m.status = 400 // and the same as the reason
	s.onServer(explain.Entry{Kind: "openai", Address: m.URL, Key: aiKey, Model: "model-2"})
	s.want(s.explain(issue, s.get(issue)), 303)
	page = s.answered(issue)
	s.want(page, 200, "There is no new answer.", "&lt;script&gt;alert(1)")
	s.has(page, "!<script", "!<img src=x", `!href="https://evil`)
}

func TestTheProviderRefuses(t *testing.T) {
	s, m, issue := withModel(t)
	m.status, m.says = 429, "Slow <b>down</b> "+aiKey[3:20]
	s.want(s.explain(issue, s.get(issue)), 303)
	page := s.answered(issue)
	s.want(page, 200, "There is no answer.</b>", "429 Too Many Requests", "<button>Explain</button>", "Look at the text before you press it.", "telephone number, a bank account (IBAN)")
	s.has(page, "!"+aiKey[3:20], "!Slow")
	if strings.Contains(s.log.String(), aiKey[3:20]) {
		t.Error("the key is in the log")
	}
}

// A refusal was paid too.
func TestWhatARefusalUsed(t *testing.T) {
	s, m, issue := withModel(t)
	m.says = "" // and that has no text
	s.want(s.explain(issue, s.get(issue)), 303)
	s.want(s.answered(issue), 200, "There is no answer.</b>", "It used 1812 tokens for the question and 96 for the answer all the same.")
}

// The page comes back at once, and others are not held up. wait ends only after all of that.
func TestNoPageWaitsForTheProvider(t *testing.T) {
	s, m, issue := withModel(t)
	m.wait = make(chan struct{})
	page := s.get(issue)
	s.want(s.explain(issue, page), 303)
	s.want(s.get(issue), 200, "was asked at", "This page does not wait for the answer", `<a href="`+issue+`">Look again</a>`)
	s.has(s.get(issue), "!<button>Explain")
	s.onServer(explain.Entry{Kind: "openai", Address: "https://other.example.com/v1", Key: aiKey, Model: "model-2"})
	s.want(s.get(issue), 200, "<b>"+strings.TrimPrefix(m.URL, "http://")+" was asked at")
	s.want(s.explain(issue, page), 303) // another person, with the page from before
	s.put(browserError())
	s.want(s.get("/issues"), 200)
	close(m.wait)
	s.want(s.answered(issue), 200, "The card was declined.")
	if len(m.asked()) != 1 {
		t.Errorf("paid %d times", len(m.asked()))
	}
}

func TestWhatWasShownHasChanged(t *testing.T) {
	s, m, issue := withModel(t)
	page := s.get(issue)
	s.onServer(explain.Entry{Kind: "openai", Address: m.URL, Key: aiKey, Model: "model-2"})
	s.want(s.explain(issue, page), 409, "Nothing was sent.</b> What would be sent, or to whom, has changed", "<bdi>model-2</bdi>", "<details open>")
	s.want(s.send("POST", issue+"/explain", url.Values{}), 409)
	s.want(s.send("POST", issue+"/explain", url.Values{"error": {"999999"}, "sign": {"x"}}), 409)
	s.want(s.send("POST", "/issues/999/explain", url.Values{}), 404)
	if len(m.asked()) != 0 {
		t.Error("it was sent")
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
	a := s.explain(issue, s.get(issue))
	s.want(a, 429, "Nothing was sent.</b> You asked 20 times in the last hour", "The next one is possible in")
	b := s.send("POST", "/ai/test", url.Values{})
	s.want(b, 429, "You asked 20 times")
	if a.Header.Get("Retry-After") == "" || b.Header.Get("Retry-After") == "" || len(m.asked()) != 0 {
		t.Errorf("%v, asked %d times", a.Header, len(m.asked()))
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
