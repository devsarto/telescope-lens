package main

import (
	"fmt"
	"io"
	"net"
	"net/http"
	"net/http/cookiejar"
	"net/url"
	"os"
	"os/exec"
	"strings"
	"testing"
	"time"
)

const password = "correct horse 1"

// lensdUser runs "lensd user" with a line on its input.
func lensdUser(line string, words ...string) (out string, err error) {
	command := exec.Command(os.Args[0], append([]string{"user"}, words...)...)
	command.Env = append(os.Environ(), actAsLensd+"=1")
	command.Stdin = strings.NewReader(line)
	text, err := command.CombinedOutput()
	return string(text), err
}

// startWithDashboard returns where the dashboard is, and a browser that is not logged in.
func startWithDashboard(t *testing.T, p place, more ...string) (l *lensd, address string, browser *http.Client) {
	t.Helper()
	l = start(t, p, append(more, "-web-address", "127.0.0.1:0")...)
	l.waitForLog(t, "msg=dashboard")
	_, rest, _ := strings.Cut(l.log.String(), "msg=dashboard url=")
	cookies, err := cookiejar.New(nil)
	if err != nil {
		t.Fatal(err)
	}
	return l, strings.Fields(rest)[0], &http.Client{Jar: cookies}
}

func read(t *testing.T, answer *http.Response, err error) string {
	t.Helper()
	if err != nil {
		t.Fatal(err)
	}
	defer answer.Body.Close()
	text, err := io.ReadAll(answer.Body)
	if err != nil {
		t.Fatal(err)
	}
	return string(text)
}

func TestUserCommandWhileLensdRuns(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	if out, err := lensdUser(password+"\n", "-db", p.database, "jane@example.com"); err == nil || !strings.Contains(out, "start lensd once") {
		t.Errorf("without a database: %v %s", err, out)
	}
	l, root, browser := startWithDashboard(t, p)
	address := root + "/api/issues"
	get := func() string {
		t.Helper()
		answer, err := browser.Get(address)
		return read(t, answer, err)
	}
	login := func(password string) string {
		t.Helper()
		answer, err := browser.PostForm(root+"/login", url.Values{"email": {"jane@example.com"}, "password": {password}, "next": {"/api/issues"}})
		return read(t, answer, err)
	}
	answer, err := browser.Get(root + "/")
	if page := read(t, answer, err); !strings.Contains(page, "lensd user you@example.com") || strings.Contains(page, p.inbox) || strings.Contains(page, p.database) {
		t.Errorf("it does not say how to add a user:\n%s", page)
	}
	l.waitForLog(t, "user -db "+p.database+" you@example.com")
	for name, words := range map[string][]string{
		"too short": {"-db", p.database, "jane@example.com"}, "no e-mail": {"-db", p.database}, "two e-mails": {"-db", p.database, "a@example.com", "b@example.com"}, "not an e-mail": {"-db", p.database, "jane"},
	} {
		if out, err := lensdUser("short\n", words...); err == nil {
			t.Errorf("%s: %s", name, out)
		}
	}
	if out, err := lensdUser(password+"\n", "-db", p.database, "jane@example.com"); err != nil || !strings.Contains(out, "can log in now") {
		t.Fatalf("%v %s", err, out)
	}
	if page := login(password); !strings.Contains(page, `"total":0`) || !strings.Contains(page, p.inbox) {
		t.Errorf("after the login:\n%s", page)
	}
	if out, err := lensdUser("another horse 2", "-db", p.database, "jane@example.com"); err != nil || !strings.Contains(out, "was changed") {
		t.Errorf("%v %s", err, out)
	}
	if page := get(); !strings.Contains(page, "Log in first.") {
		t.Errorf("still logged in after another password:\n%s", page)
	}
	login("another horse 2")
	p.putMessage(t, newID(0, 0))
	l.waitFor(t, status{Stored: 1})
	if page := get(); !strings.Contains(page, "The order could not be loaded") {
		t.Errorf("no issue:\n%s", page)
	}
	if strings.Contains(l.log.String(), "level=ERROR") {
		t.Error(l.log)
	}
	l.stop(t)
}

// More browsers read than there are connections to the database. One of them never pauses, as a script would, and can
// be refused after some pages. The others pause, to leave some of the machine to the tests that run at the same time.
func TestStoresWhilePagesAreRead(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	l, address, browser := startWithDashboard(t, p)
	if out, err := lensdUser(password, "-db", p.database, "jane@example.com"); err != nil {
		t.Fatalf("%v %s", err, out)
	}
	answer, err := browser.PostForm(address+"/login", url.Values{"email": {"jane@example.com"}, "password": {password}})
	read(t, answer, err)

	done, ended := make(chan struct{}), make(chan error)
	const readers = 4
	for reader := range readers {
		go func() {
			for {
				select {
				case <-done:
					ended <- nil
					return
				default:
				}
				answer, err := browser.Get(address + "/api/issues")
				if err == nil {
					_, _ = io.Copy(io.Discard, answer.Body)
					answer.Body.Close()
					if answer.StatusCode != 200 && answer.StatusCode != http.StatusTooManyRequests {
						err = fmt.Errorf("a page answered %s", answer.Status)
					}
				}
				if err != nil {
					ended <- err
					return
				}
				if reader > 0 {
					time.Sleep(10 * time.Millisecond)
				}
			}
		}()
	}
	var ids []string
	for n := range 100 {
		ids = append(ids, newID(0, n))
		p.putMessage(t, ids[n])
	}
	l.waitFor(t, status{Stored: 100})
	close(done)
	for range readers {
		if err := <-ended; err != nil {
			t.Error(err)
		}
	}
	l.stop(t)
	checkEachOnce(t, p, ids)
}

func TestStoresWithoutADashboard(t *testing.T) {
	t.Parallel()
	taken, err := net.Listen("tcp4", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer taken.Close()
	p := newPlace(t)
	l := start(t, p, "-web-address", taken.Addr().String())
	l.waitForLog(t, "no dashboard")
	p.putMessage(t, newID(0, 0))
	l.waitFor(t, status{Stored: 1})
	l.stop(t)
}

func TestUserAfterAFlagIsRefused(t *testing.T) {
	t.Parallel()
	l := start(t, newPlace(t), "user", "jane@example.com")
	if err := l.waitForEnd(t); err == nil || !strings.Contains(l.log.String(), `does not know "user"`) {
		t.Errorf("got %v\n%s", err, l.log)
	}
}

func TestQuoted(t *testing.T) {
	t.Parallel()
	for word, want := range map[string]string{"/srv/shop-1/lens.sqlite": "/srv/shop-1/lens.sqlite", "/a b/$c": "'/a b/$c'", "it's": `'it'\''s'`, "": "''"} {
		if got := quoted(word); got != want {
			t.Errorf("%q: %s", word, got)
		}
	}
}
