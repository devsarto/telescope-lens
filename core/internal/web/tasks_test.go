package web

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"net/http"
	"net/url"
	"strings"
	"testing"
	"testing/synctest"
	"time"

	"lensd/internal/alert"
)

// board is a service for tasks. The test says what comes back.
type board struct {
	check error
	made  []alert.Task
	link  string
	err   error
	wait  time.Duration
}

func (b *board) Check(context.Context) error { return b.check }

func (b *board) Make(ctx context.Context, t alert.Task) (string, error) {
	b.made = append(b.made, t)
	select {
	case <-time.After(b.wait):
		return b.link, b.err
	case <-ctx.Done():
		return "", errors.New("no answer in time")
	}
}

func (b *board) Find(context.Context, string, time.Time) (string, bool, error) { return "", false, nil }

// withBoard has one connection for tasks, and the issue of failedRequest. It returns the addresses of both.
func withBoard(t *testing.T) (s *site, b *board, connection, issue string) {
	t.Helper()
	b = &board{link: "https://board.example/browse/SHOP-12"}
	s = forUser(t)
	kind := alert.Kind{Name: "board", Title: "Board", Help: "Ask the board.", Place: "the list",
		Fields: []alert.Field{{Name: "token", Label: "Token", Secret: true}},
		Check:  func(map[string]string) error { return nil },
		Tasks:  func(map[string]string, bool) alert.Tasks { return b },
	}
	settings := s.settings.Alerts
	settings.WebURL, settings.Kinds = "https://lens.example.com", append([]alert.Kind{kind}, testKinds...)
	s.alerts, s.setUp = alert.New(s.reader, s.Web.log, settings), alert.New(s.writer, s.Web.log, settings)
	connection = s.add("board", url.Values{"name": {"Team"}, "field.token": {secret}})
	s.put(failedRequest())
	return s, b, connection, s.address(`App\PaymentDeclined`)
}

// press the button for a task, and get what the page is told.
func (s *site) press(connection, issue string, again bool, want int) string {
	s.t.Helper()
	got := s.ask("POST", issue+"/ticket", fmt.Sprintf(`{"target":%q,"again":%v}`, strings.TrimPrefix(connection, "/connections/"), again), want)
	return fmt.Sprint(got)
}

// notes are what the page of an issue says about its tasks.
func (s *site) notes(issue string) string {
	s.t.Helper()
	return fmt.Sprint(at(s.t, s.ask("GET", issue, "", 200), "ticket_notes"))
}

func (s *site) wantNote(issue string, texts ...string) {
	s.t.Helper()
	got := s.notes(issue)
	for _, text := range texts {
		if !strings.Contains(got, text) {
			s.t.Errorf("%q is not in %s", text, got)
		}
	}
}

func TestCreateATask(t *testing.T) {
	s, b, connection, issue := withBoard(t)
	wantAt(t, s.ask("GET", issue, "", 200), "Create a task in Board (Team)", "trackers", 0, "label")
	s.press(connection, issue, false, 200)
	got := b.made[0].Issue
	if got.Class != `App\PaymentDeclined` || got.Message != "The card was declined" || got.Place != "app/Gateway.php:88" || got.Environment != "production" ||
		got.Release != "1.4.0" || got.Count != 1 || got.Link != "https://lens.example.com/?view=issues&issue="+strings.TrimPrefix(issue, "/issues/") || b.made[0].LastSeen.UnixMilli() != began.UnixMilli() || got.FirstSeen.UnixMilli() != began.UnixMilli() {
		t.Errorf("got %+v", b.made[0])
	}
	s.login() // for everybody
	s.routes = s.Web.routes()
	one := s.ask("GET", issue, "", 200)
	wantAt(t, one, b.link, "external_url")
	wantAt(t, one, "[]", "trackers")
	s.press(connection, issue, true, 200)
	if len(b.made) != 1 {
		t.Errorf("made %d", len(b.made))
	}
	s.want(s.get(connection+"/remove"), 200, "the issues keep the links")
	s.want(s.send("POST", connection+"/remove", url.Values{}), 303)
	wantAt(t, s.ask("GET", issue, "", 200), b.link, "external_url")
}

func TestWithoutAConnectionForTasks(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", mailForm)
	s.put(failedRequest())
	issue := s.address(`App\PaymentDeclined`)
	wantAt(t, s.ask("GET", issue, "", 200), "[]", "trackers")
	for _, other := range []string{to, "/connections/none"} {
		s.press(other, issue, false, 422)
	}
}

func TestATaskThatWasRefused(t *testing.T) {
	s, b, connection, issue := withBoard(t)
	b.err = &alert.NotDoneError{Err: errors.New("board answered 400: Team is required")}
	if got := s.press(connection, issue, false, 422); !strings.Contains(got, "Team is required") {
		t.Error(got)
	}
	s.wantNote(issue, "No task was created in Board (Team). Board answered 400: Team is required.")
	b.err = nil
	s.press(connection, issue, false, 200)
	if got := s.notes(issue); got != "[]" {
		t.Errorf("still %s", got)
	}
}

func TestTheAnswerGotLost(t *testing.T) {
	s, b, connection, issue := withBoard(t)
	b.err = errors.New("board did not answer in time")
	s.press(connection, issue, false, 200)
	s.wantNote(issue, "It is not known whether a task was created in Board (Team). Board did not answer in time.", b.made[0].Mark)
	b.err = nil
	s.press(connection, issue, false, 200) // from a page that was loaded before
	s.wantNote(issue, "It is not known")
	s.press(connection, issue, true, 200)
	wantAt(t, s.ask("GET", issue, "", 200), b.link, "external_url")
	if len(b.made) != 2 {
		t.Errorf("made %d", len(b.made))
	}
}

func TestALinkThatCannotBeTrusted(t *testing.T) {
	s, b, connection, issue := withBoard(t)
	b.link = `javascript:alert("x")`
	got := s.press(connection, issue, false, 200)
	one := s.ask("GET", issue, "", 200)
	wantAt(t, one, nil, "external_url")
	wantAt(t, one, "[]", "trackers")
	s.wantNote(issue, "without an address that Lens can trust", b.made[0].Mark)
	if strings.Contains(got+fmt.Sprint(one), "javascript:") {
		t.Errorf("%s %v", got, one)
	}
}

func TestOnlyWhoIsLoggedInHasATaskMade(t *testing.T) {
	s, b, connection, issue := withBoard(t)
	for name, value := range map[string]string{"Sec-Fetch-Site": "cross-site", "Origin": "https://evil.example"} {
		a := s.send("POST", apiPath+issue+"/ticket", url.Values{}, func(r *http.Request) { r.Header.Set(name, value) })
		s.want(a, 403, "another address")
	}
	s.press(connection, "/issues/999", false, 404)
	s.cookie = nil
	s.press(connection, issue, false, 401)
	if len(b.made) != 0 {
		t.Errorf("made %d", len(b.made))
	}
}

func TestTasksAreLimited(t *testing.T) {
	s, b, connection, issue := withBoard(t)
	s.Web.tasks.Limit = 1
	b.err = &alert.NotDoneError{Err: errors.New("no")}
	s.press(connection, issue, false, 422)
	if got := s.press(connection, issue, false, 422); !strings.Contains(got, "many tasks in a short time. Try again in") || len(b.made) != 1 {
		t.Errorf("made %d: %s", len(b.made), got)
	}
}

// A new login is no way around the limit.
func TestTasksAreLimitedForAllTogether(t *testing.T) {
	s, b, connection, issue := withBoard(t)
	s.Web.allTasks.Limit = 2
	b.err = &alert.NotDoneError{Err: errors.New("no")}
	for range 3 {
		s.login()
		s.press(connection, issue, false, 422)
	}
	if len(b.made) != 2 {
		t.Errorf("made %d", len(b.made))
	}
}

// The clock is a made-up one. A service that does not answer ends before the page is cut off, and holds up no writing.
func TestASlowServiceForTasks(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		s, b, connection, issue := withBoard(t)
		b.wait = time.Hour
		start, done := time.Now(), make(chan string)
		go func() { done <- s.press(connection, issue, false, 200) }()
		synctest.Wait()
		s.wantNote(issue, "A task is being created in Board (Team).")
		if err := inTransaction(t.Context(), s.store, func(*sql.Tx) error { return nil }); err != nil {
			t.Error(err)
		}
		<-done
		if took := time.Since(start); took != testTimeout {
			t.Errorf("it took %v", took)
		}
		s.wantNote(issue, "It is not known", "No answer in time.")
	})
}

// A connection for tasks hears no alerts, and no page may say that it does.
func TestThePagesOfAConnectionForTasks(t *testing.T) {
	s, b, connection, _ := withBoard(t)
	s.has(s.get("/connections/add"), `href="/connections/add?kind=board">Board</a> <span class="mark">tasks</span>`)
	s.has(s.get("/connections/add?kind=board"), "you can check whether it works", "!send a test")
	page := s.get(connection + "?saved=yes")
	s.has(page, "Check now whether it works.", "looks for the list. It creates no task.", "!Send a test", "!made-up")
	s.has(s.get(connection), "It was not checked since", "It is not told about issues", "!alert waits", "!Nothing was sent", "!told nothing any more",
		"!What it hears of", "!It hears of", "!uiet hours", "!/rules", "!aily summary", `!name="summary"`, "!A summary comes")
	s.want(s.send("POST", connection+"/rules", rulesOf("news", "new")), 404)
	s.want(s.send("POST", connection+"/test", url.Values{}), 200, "It works.</b> Board accepts the login, and Lens found the list. That is all that was checked, and no task was created.")
	s.has(s.get("/connections"), "Works.</b> That was checked", "Board, tasks", "!alert waits", "!It hears of", "!uiet hours", "!A summary comes")
	b.check = errors.New("there is no list 7")
	page = s.send("POST", connection+"/test", url.Values{})
	s.want(page, 200, "It does not work.</b> There is no list 7.")
	s.has(page, "!New alerts wait", "!test did not work")
	s.has(s.get(connection), "Does not work.</b> There is no list 7.", "!It began to fail")
	s.has(s.get(connection+"/remove"), "!is told about no more", "!alert waits")
	if len(b.made) != 0 {
		t.Errorf("made %d", len(b.made))
	}
}

func TestTheAddressOfAServiceComesBackAfterAMistake(t *testing.T) {
	s := forUser(t)
	send := func(field, text string) answer {
		return s.send("POST", "/connections/add?kind=mail", with("field."+field, text, "field.to", ""))
	}
	for _, server := range []string{"https://jira.example.com", "https://jira.example.com/", "smtp.example.com", "smtp.example.com:587"} {
		s.has(send("server", server), `value="`+server+`"`)
	}
	for _, secret := range []string{"https://hooks.slack.com/services/T0/B0/SECRET", "hooks.slack.com/services/SECRET", "https://jane:SECRET@jira.example.com", "https://SECRET@jira.example.com/",
		"https://jira.example.com?token=SECRET", "https://jira.example.com/?token=SECRET", "https://jira.example.com#SECRET", `https://jira.example.com\SECRET`} {
		page := send("server", secret)
		s.want(page, 422, `<input id="field-server" name="field.server" value=""`)
		s.has(page, "!SECRET")
	}
	s.has(send("from", "https://jira.example.com"), `!value="https://jira.example.com"`)
}
