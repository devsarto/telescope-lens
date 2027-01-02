package web

import (
	"errors"
	"fmt"
	"net/url"
	"strings"
	"testing"
	"time"

	"lensd/internal/event"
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

// What the page says of a task is there for everybody, also after it is loaded again.
func TestTheStateOfATask(t *testing.T) {
	for name, test := range map[string]struct {
		link   string
		err    error
		remove bool
		want   string
		create bool // the button is there
	}{
		"made":                 {link: "https://board.example/browse/SHOP-12"},
		"without an address":   {want: "came back without an address that Lens can trust"},
		"unsure":               {err: errors.New("the answer got lost"), want: "creates one only when it finds none", create: true},
		"unsure, and no board": {err: errors.New("the answer got lost"), remove: true, want: "Lens cannot look for it any more"},
	} {
		s, b, connection, issue := withBoard(t)
		b.link, b.err = test.link, test.err
		s.ask("POST", issue+"/ticket", fmt.Sprintf(`{"target":%q}`, strings.TrimPrefix(connection, "/connections/")), 200)
		if test.remove {
			s.want(s.send("POST", connection+"/remove", url.Values{}), 303)
		}
		one := s.ask("GET", issue, "", 200)
		if notes := fmt.Sprint(at(t, one, "ticket_notes")); !strings.Contains(notes, test.want) || test.want == "" && notes != "[]" {
			t.Errorf("%s: %s", name, notes)
		}
		if trackers := fmt.Sprint(at(t, one, "trackers")); (trackers != "[]") != test.create {
			t.Errorf("%s: %s", name, trackers)
		}
		wantAt(t, one, "[]", "more_tickets")
	}
}

func TestASecondTicket(t *testing.T) {
	s, b, first, issue := withBoard(t)
	second := s.add("board", url.Values{"name": {"Other"}, "field.token": {secret}})
	for n, connection := range []string{first, second} {
		b.link = fmt.Sprintf("https://board.example/browse/SHOP-%d", n)
		s.ask("POST", issue+"/ticket", fmt.Sprintf(`{"target":%q}`, strings.TrimPrefix(connection, "/connections/")), 200)
		time.Sleep(2 * time.Millisecond) // the newest is told by its time
	}
	one := s.ask("GET", issue, "", 200)
	wantAt(t, one, "https://board.example/browse/SHOP-1", "external_url")
	wantAt(t, one, "https://board.example/browse/SHOP-0", "more_tickets", 0, "url")
	wantAt(t, one, "Open SHOP-0 in Board (Team)", "more_tickets", 0, "label")
}

// An error in a browser leads to its request, and the error of that one back to the browser.
func TestWhatElseHasTheTrace(t *testing.T) {
	s := loggedIn(t)
	s.put(browserError())
	s.put(request("good", "GET /late", -time.Second, event.OK))
	s.put(request("bad", "POST /pay", -2*time.Second, event.Failed))
	browser := s.ask("GET", s.address("TypeError"), "", 200)
	links := at(t, browser, "related", "links").([]any)
	if len(links) != 2 {
		t.Fatalf("%v", links)
	}
	wantAt(t, links[0], "bad", "batch_id")
	wantAt(t, links[0], true, "is_behind") // it failed, which says more than the later one
	wantAt(t, links[1], "good", "batch_id")
	wantAt(t, links[1], false, "is_behind")
	wantAt(t, links[1], nil, "issue_id")

	server := s.ask("GET", fmt.Sprintf("/issues/%v", at(t, links[0], "issue_id")), "", 200)
	wantAt(t, server, true, "related", "links", 0, "in_browser")
	wantAt(t, server, "TypeError", "related", "links", 0, "title")
	wantAt(t, server, false, "related", "links", 0, "is_behind")
}

func TestTheHintAboutSourceMaps(t *testing.T) {
	for reason, want := range map[event.NoMap]string{event.NoMapThere: "run \"lensd maps\" after each build", event.MapHasNoPlace: "its source map says nothing about it", "": ""} {
		s := loggedIn(t)
		e := browserError()
		e.Errors[0].Frames[0].NoMap = reason
		s.put(e)
		hint := fmt.Sprint(at(t, s.ask("GET", s.address("TypeError"), "", 200), "sample", "frames_hint"))
		if !strings.Contains(hint, want) || want == "" && hint != "" {
			t.Errorf("%q: %s", reason, hint)
		}
	}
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
