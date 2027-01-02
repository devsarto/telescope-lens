package web

import (
	"context"
	"database/sql"
	"errors"
	"net/http"
	"net/url"
	"strings"
	"testing"
	"testing/synctest"
	"time"

	"lensd/internal/alert"
	"lensd/internal/event"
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

func (s *site) press(connection, issue string, form url.Values) answer {
	s.t.Helper()
	return s.send("POST", issue+"/tasks/"+strings.TrimPrefix(connection, "/connections/"), form)
}

func TestCreateATask(t *testing.T) {
	s, b, connection, issue := withBoard(t)
	page := s.get(issue)
	s.want(page, 200, "Create a task in <bdi>Board (Team)</bdi></button>")
	a := s.press(connection, issue, url.Values{})
	if s.want(a, 303); a.Header.Get("Location") != issue {
		t.Errorf("leads to %q", a.Header.Get("Location"))
	}
	got := b.made[0].Issue
	if got.Class != `App\PaymentDeclined` || got.Message != "The card was declined" || got.Place != "app/Gateway.php:88" || got.Environment != "production" ||
		got.Release != "1.4.0" || got.Count != 1 || got.Link != "https://lens.example.com/?view=issues&issue="+strings.TrimPrefix(issue, "/issues/") || b.made[0].LastSeen.UnixMilli() != began.UnixMilli() || got.FirstSeen.UnixMilli() != began.UnixMilli() {
		t.Errorf("got %+v", b.made[0])
	}
	s.login() // for everybody
	s.routes = s.Web.routes()
	page = s.get(issue)
	s.want(page, 200, `<a href="https://board.example/browse/SHOP-12" target="_blank" rel="noopener noreferrer">SHOP-12 (opens a new page)</a>`)
	s.has(page, "!Create a task")
	s.want(s.press(connection, issue, url.Values{"again": {"yes"}}), 303)
	if len(b.made) != 1 {
		t.Errorf("made %d", len(b.made))
	}
	s.want(s.get(connection+"/remove"), 200, "the issues keep the links")
	s.want(s.send("POST", connection+"/remove", url.Values{}), 303)
	s.want(s.get(issue), 200, "SHOP-12 (opens a new page)")
}

func TestWithoutAConnectionForTasks(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", mailForm)
	s.put(failedRequest())
	issue := s.address(`App\PaymentDeclined`)
	s.has(s.get(issue), "!class=\"tasks\"", "!Create a task")
	for _, other := range []string{to, "/connections/none"} {
		s.want(s.press(other, issue, url.Values{}), 404)
	}
}

func TestATaskThatWasRefused(t *testing.T) {
	s, b, connection, issue := withBoard(t)
	b.err = &alert.NotDoneError{Err: errors.New(`board answered 400: <b>Team</b> is required`)}
	s.want(s.press(connection, issue, url.Values{}), 303)
	page := s.get(issue)
	s.want(page, 200, "No task was created in <bdi>Board (Team)</bdi>.</b> Board answered 400: &lt;b&gt;Team&lt;/b&gt; is required.", "Create a task in")
	s.has(page, "!name=\"again\"")
	b.err = nil
	s.want(s.press(connection, issue, url.Values{}), 303)
	s.has(s.get(issue), "SHOP-12", "!is required")
}

func TestTheAnswerGotLost(t *testing.T) {
	s, b, connection, issue := withBoard(t)
	b.err = errors.New("board did not answer in time")
	s.want(s.press(connection, issue, url.Values{}), 303)
	page := s.get(issue)
	s.want(page, 200, "It is not known whether a task was created in <bdi>Board (Team)</bdi>.</b> Board did not answer in time.", b.made[0].Mark,
		"wait a few minutes before you press it", "only where the connection leads now", `<input type="hidden" name="again" value="yes"><button>Look for it, or create it`)
	s.has(page, "!Create a task in")
	b.err = nil
	s.want(s.press(connection, issue, url.Values{}), 303) // from a page that was loaded before
	s.has(s.get(issue), "It is not known")
	s.want(s.press(connection, issue, url.Values{"again": {"yes"}}), 303)
	s.has(s.get(issue), "SHOP-12", "!It is not known")
	if len(b.made) != 2 {
		t.Errorf("made %d", len(b.made))
	}
}

func TestTheAnswerGotLostAndTheConnectionIsRemoved(t *testing.T) {
	s, b, connection, issue := withBoard(t)
	b.err = errors.New("board did not answer in time")
	s.want(s.press(connection, issue, url.Values{}), 303)
	s.want(s.send("POST", connection+"/remove", url.Values{}), 303)
	page := s.get(issue)
	s.want(page, 200, "It is not known whether a task was created in <bdi>Board (Team)</bdi>.</b>", "the connection was removed", b.made[0].Mark)
	s.has(page, "!Look for it, or create it", "!The button")
}

func TestALinkThatCannotBeTrusted(t *testing.T) {
	s, b, connection, issue := withBoard(t)
	b.link = `javascript:alert("x")`
	s.want(s.press(connection, issue, url.Values{}), 303)
	page := s.get(issue)
	s.has(page, "without an address that Lens can trust", b.made[0].Mark, "!javascript:", "!Create a task")
}

func TestOnlyWhoIsLoggedInHasATaskMade(t *testing.T) {
	s, b, connection, issue := withBoard(t)
	path := issue + "/tasks/" + strings.TrimPrefix(connection, "/connections/")
	s.want(s.send("POST", path, url.Values{}, func(r *http.Request) { r.Header.Set("Sec-Fetch-Site", "cross-site") }), 403, "another address")
	s.want(s.send("POST", path, url.Values{}, func(r *http.Request) { r.Header.Set("Origin", "https://evil.example") }), 403)
	s.want(s.get(path), 404)
	s.want(s.send("POST", "/issues/999/tasks/"+strings.TrimPrefix(connection, "/connections/"), url.Values{}), 404)
	s.cookie = nil
	s.wantOut(s.send("POST", path, url.Values{}))
	if len(b.made) != 0 {
		t.Errorf("made %d", len(b.made))
	}
}

func TestTasksAreLimited(t *testing.T) {
	s, b, connection, issue := withBoard(t)
	s.Web.tasks.Limit = 1
	b.err = &alert.NotDoneError{Err: errors.New("no")}
	s.want(s.press(connection, issue, url.Values{}), 303)
	a := s.press(connection, issue, url.Values{})
	s.want(a, 429, "Nothing was sent.", "Create a task in")
	if len(b.made) != 1 || a.Header.Get("Retry-After") == "" {
		t.Errorf("made %d, %v", len(b.made), a.Header)
	}
}

// A new login is no way around the limit.
func TestTasksAreLimitedForAllTogether(t *testing.T) {
	s, b, connection, issue := withBoard(t)
	s.Web.allTasks.Limit = 2
	b.err = &alert.NotDoneError{Err: errors.New("no")}
	for _, status := range []int{303, 303, 429} {
		s.login()
		s.want(s.press(connection, issue, url.Values{}), status)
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
		start, done := time.Now(), make(chan answer)
		go func() { done <- s.press(connection, issue, url.Values{}) }()
		synctest.Wait()
		s.has(s.get(issue), "A task is being created in", "!Create a task in")
		if err := inTransaction(t.Context(), s.store, func(*sql.Tx) error { return nil }); err != nil {
			t.Error(err)
		}
		s.want(<-done, 303)
		if took := time.Since(start); took != testTimeout {
			t.Errorf("it took %v", took)
		}
		s.has(s.get(issue), "It is not known", "No answer in time.")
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

func TestAHostileErrorInATask(t *testing.T) {
	s, _, connection, _ := withBoard(t)
	e := failedRequest()
	e.ID, e.Errors = "h1", []event.Error{{Class: `<img src=x>`, Message: "<script>"}}
	s.put(e)
	issue := s.address(`<img src=x>`)
	s.want(s.press(connection, issue, url.Values{}), 303)
	s.has(s.get(issue), "SHOP-12", "!<img src=x", "!<script>")
}
