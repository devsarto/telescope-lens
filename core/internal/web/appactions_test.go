package web

import (
	"errors"
	"fmt"
	"net/url"
	"strings"
	"testing"
	"time"
)

// analysed asks until there is an answer, as the page does.
func (s *site) analysed(path string) map[string]any {
	s.t.Helper()
	got := s.ask("POST", path, "{}", 200)
	for end := time.Now().Add(10 * time.Second); at(s.t, got, "waiting") == true; got = s.ask("GET", path, "", 200) {
		if time.Now().After(end) {
			s.t.Fatal("no answer")
		}
		time.Sleep(10 * time.Millisecond)
	}
	return got
}

func TestAnalyse(t *testing.T) {
	s, m, _ := withModel(t)
	s.aDay()
	run := "/batches/" + fmt.Sprintf("%032x", 1) + "/ai-explain"
	got := s.analysed("/issues/1/analyse")
	wantAt(t, got, true, "available")
	wantAt(t, got, m.says, "analysis")
	wantAt(t, s.ask("GET", "/issues/1", "", 200), m.says, "ai_analysis")
	before := len(m.asked())
	s.analysed("/issues/1/analyse")
	if len(m.asked()) != before {
		t.Error("it was asked again, though nothing is new")
	}

	wantAt(t, s.analysed(run), m.says, "explanation")
	sent := m.asked()[len(m.asked())-1]
	for _, text := range []string{"the request POST /cart/{id}", "120 ms", "ran 12 times, 24.0 ms in all", "no stock left"} {
		if !strings.Contains(sent, text) {
			t.Errorf("%q was not sent in %s", text, sent)
		}
	}
	if strings.Contains(sent, "/cart/7") || strings.Contains(sent, "amount") {
		t.Errorf("more was sent than may be: %s", sent)
	}
	s.ask("POST", "/batches/"+strings.Repeat("f", 32)+"/ai-explain", "{}", 404)
	s.ask("POST", "/issues/99/analyse", "{}", 404)
}

func TestAnalyseWithoutAProvider(t *testing.T) {
	s := loggedIn(t)
	s.aDay()
	for _, path := range []string{"/issues/1/analyse", "/batches/" + fmt.Sprintf("%032x", 1) + "/ai-explain"} {
		got := s.analysed(path)
		wantAt(t, got, false, "available")
		wantAt(t, got, "No AI provider is set up. Choose one on the page AI.", "reason")
	}
}

func TestTicket(t *testing.T) {
	s, b, connection, issue := withBoard(t)
	path, connection := strings.TrimPrefix(issue, "/"), strings.TrimPrefix(connection, "/connections/")
	wantAt(t, s.ask("GET", "/"+path, "", 200), connection, "trackers", 0, "id")
	body := fmt.Sprintf(`{"target":%q}`, connection)

	b.err = errors.New("the answer got lost")
	if got := at(t, s.ask("POST", "/"+path+"/ticket", body, 200), "unsure"); !strings.Contains(fmt.Sprint(got), "Nobody knows") {
		t.Errorf("%v", got)
	}
	b.err = nil
	link := at(t, s.ask("POST", "/"+path+"/ticket", fmt.Sprintf(`{"target":%q,"again":true}`, connection), 200), "url")
	if parsed, err := url.Parse(fmt.Sprint(link)); err != nil || parsed.Scheme != "https" {
		t.Errorf("%v", link)
	}
	one := s.ask("GET", "/"+path, "", 200)
	wantAt(t, one, link, "external_url")
	wantAt(t, one, "[]", "trackers")
	wantAt(t, one, "linked", "activity", 0, "action")
	s.ask("POST", "/"+path+"/ticket", `{"target":"none"}`, 422)
}

func TestMergeAndSplitOnThePage(t *testing.T) {
	s := loggedIn(t)
	s.aDay()
	s.happen("Timeout", "no answer from the bank", time.Minute)
	s.ask("POST", "/issues/1/merge", `{"ids":[1,99]}`, 422)
	got := s.ask("POST", "/issues/1/merge", `{"ids":[2]}`, 200)
	wantAt(t, got, 1, "merged_count")
	wantAt(t, got, 2, "occurrences")
	wantAt(t, got, "merged", "activity", 0, "action")
	print := at(t, got, "merged", 0, "fingerprint")
	s.ask("GET", "/issues/2", "", 404)
	body := fmt.Sprintf(`{"fingerprint":%q}`, print)
	wantAt(t, s.ask("POST", "/issues/1/unmerge", body, 200), "[]", "merged")
	s.ask("POST", "/issues/1/unmerge", body, 404)
}

func TestWriteATest(t *testing.T) {
	s := loggedIn(t)
	s.aDay()
	s.ask("GET", "/issues/1/test", "", 422) // not of a Laravel application
	if _, err := s.store.Exec(`UPDATE events SET data = json_set(data, '$.app.sdk.name', 'lens-laravel')`); err != nil {
		t.Fatal(err)
	}
	source := fmt.Sprint(at(t, s.ask("GET", "/issues/1/test", "", 200), "source"))
	for _, text := range []string{`$this->json('POST', '/cart/7', $payload)`, `'amount' => 2`, `assertNotReported('App\\NoStock')`} {
		if !strings.Contains(source, text) {
			t.Errorf("no %q in\n%s", text, source)
		}
	}
	s.ask("GET", "/issues/99/test", "", 404)
}
