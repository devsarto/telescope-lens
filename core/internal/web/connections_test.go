package web

import (
	"context"
	"errors"
	"fmt"
	"net/http"
	"net/url"
	"regexp"
	"strings"
	"sync"
	"testing"
	"time"

	"lensd/internal/alert"
	"lensd/internal/repo"
)

const secret = "t0p-s3cret"

// answering is a service that answers what the test says. It is found by its address.
type answering struct{ address string }

var (
	answersLock sync.Mutex
	answers     = map[string]func(context.Context) error{}
)

func (s *site) answer(address string, how func(context.Context) error) {
	answersLock.Lock()
	defer answersLock.Unlock()
	answers[address] = how
	s.t.Cleanup(func() {
		answersLock.Lock()
		defer answersLock.Unlock()
		delete(answers, address)
	})
}

func (a answering) Send(ctx context.Context, _ alert.Notice) error {
	answersLock.Lock()
	how := answers[a.address]
	answersLock.Unlock()
	if how == nil {
		return nil
	}
	return how(ctx)
}

// testKinds are one with a secret address, as Slack has, and one with a field of each sort, as mail has.
var testKinds = []alert.Kind{{
	Name: "chat", Title: "Chat", Help: "Chat gives you an address.", Link: "https://chat.example/help",
	Fields: []alert.Field{{Name: "address", Label: "Address of the channel", Secret: true, Target: true}},
	Check: func(settings map[string]string) error {
		if !strings.HasPrefix(settings["address"], "https://") {
			return errors.New("this is not an address")
		}
		return nil
	},
	Connect: func(settings map[string]string, _ bool) alert.Channel { return answering{settings["address"]} },
}, {
	Name: "mail",
	Fields: []alert.Field{{Name: "server", Label: "Mail server", Target: true}, {Name: "port", Label: "Port", Target: true},
		{Name: "encryption", Label: "Encryption", Target: true, Choices: []alert.Choice{{Value: "tls", Label: "From the start"}, {Value: "none", Label: "Not at all"}}},
		{Name: "user", Label: "User", CanBeSecret: true},
		{Name: "password", Label: "Password", Secret: true}, {Name: "from", Label: "From"}, {Name: "to", Label: "To"}},
	Check: func(settings map[string]string) error {
		if settings["to"] == "" || (settings["user"] == "") != (settings["password"] == "") {
			return errors.New("it needs a password and somebody it goes to")
		}
		return nil
	},
	Connect: func(settings map[string]string, _ bool) alert.Channel { return answering{settings["server"]} },
}}

func forUser(t *testing.T) *site {
	t.Helper()
	s := newSite(t)
	s.addUser()
	s.login()
	return s
}

var mailForm = url.Values{"name": {"Team"}, "field.server": {"smtp.example.com"}, "field.port": {"465"}, "field.encryption": {"tls"},
	"field.user": {"lens"}, "field.password": {secret}, "field.from": {"lens@example.com"}, "field.to": {"team@example.com"}}

// has is for what a page must say, and with a "!" in front for what it must not.
func (s *site) has(a answer, texts ...string) {
	s.t.Helper()
	for _, text := range texts {
		text, not := strings.CutPrefix(text, "!")
		if strings.Contains(a.text, text) == not {
			s.t.Errorf("%q on the page: %v\n%s", text, !not, a.text)
		}
	}
}

// with is the mail form with other values.
func with(pairs ...string) url.Values {
	form := url.Values{}
	for name, values := range mailForm {
		form[name] = values
	}
	for i := 0; i < len(pairs); i += 2 {
		form.Set(pairs[i], pairs[i+1])
	}
	return form
}

// add returns the address of the new connection's page.
func (s *site) add(kind string, form url.Values) string {
	s.t.Helper()
	a := s.send("POST", "/connections/add?kind="+kind, form)
	to, _, _ := strings.Cut(a.Header.Get("Location"), "?")
	if a.StatusCode != http.StatusSeeOther || !strings.HasPrefix(to, "/connections/") {
		s.t.Fatalf("not added: %d to %q\n%s", a.StatusCode, to, a.text)
	}
	return to
}

func (s *site) want(a answer, status int, texts ...string) {
	s.t.Helper()
	if a.StatusCode != status {
		s.t.Errorf("got %d, want %d", a.StatusCode, status)
	}
	for _, text := range texts {
		if !strings.Contains(a.text, text) {
			s.t.Errorf("%q is not on the page:\n%s", text, a.text)
		}
	}
	if strings.Contains(a.text, secret) || strings.Contains(s.log.String(), secret) || strings.Contains(a.Header.Get("Location"), secret) {
		s.t.Errorf("a secret is on the page, in the log or in an address:\n%s\n%s", a.text, s.log)
	}
}

func TestAddAConnection(t *testing.T) {
	s := forUser(t)
	s.want(s.get("/connections"), 200, "Nobody is told about new issues yet", `href="/connections/add"`, `aria-current="page">Connections`)
	s.want(s.get("/connections"), 200, "Not linked.", "LENS_REPOSITORY=")
	s.settings.Repository, _ = repo.ReadAddress("https://github.com/acme/shop")
	s.want(s.get("/connections"), 200, `Linked to <a href="https://github.com/acme/shop"`, "Likely commit")
	s.want(s.get("/connections/add"), 200, `href="/connections/add?kind=chat">Chat`, `href="/connections/add?kind=mail">mail`, "Chat gives you an address.")
	s.want(s.get("/connections/add?kind=chat"), 200, `href="https://chat.example/help"`, `name="field.address" type="password"`)

	page := s.get("/connections/add?kind=mail")
	for _, f := range testKinds[1].Fields {
		s.want(page, 200, `<label for="field-`+f.Name+`">`+f.Label+`</label>`, `id="field-`+f.Name+`" name="field.`+f.Name+`"`)
	}
	if n := strings.Count(page.text, `type="password"`); n != 1 {
		t.Errorf("%d fields hide what is typed", n)
	}

	to := s.add("mail", mailForm)
	for _, path := range []string{"/connections", to} {
		s.want(s.get(path), 200, "Team", "smtp.example.com", "team@example.com", "Nothing was sent", "No alert waits")
	}
	s.want(s.get("/connections"), 200, "Secret, never shown")
}

// What was typed comes back, and no secret: not when it is wrong itself, and not when it was put in the wrong place.
func TestAMistakeGivesNoSecretBack(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", mailForm)
	for _, path := range []string{"/connections/add?kind=mail", to} {
		s.want(s.send("POST", path, with("field.to", "")), 422, "Nothing was saved.", "It needs a password and somebody it goes to.", `value="smtp.example.com"`, "Enter this again")
		s.want(s.send("POST", path, with("name", "")), 422, "needs a name", `value="smtp.example.com"`)
		s.want(s.send("POST", path, with("field.to", "", "field.user", "x "+secret)), 422, `value="smtp.example.com"`)
		s.want(s.send("POST", path, with("name", "https://chat.example/"+secret, "field.password", "")), 422, "a secret")
		s.want(s.send("POST", path, with("field.user", strings.Repeat("x", maxForm))), 422, "too much text")
	}
	s.want(s.send("POST", "/connections/add?kind=chat", url.Values{"name": {"Team"}, "field.address": {secret}}), 422, "This is not an address", `value="Team"`)
	if all, err := s.alerts.Connections(t.Context()); err != nil || len(all) != 1 {
		t.Errorf("stored %v %v", all, err)
	}
}

func TestChangeAConnection(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", mailForm)
	s.want(s.get(to), 200, "Leave this empty to keep it", "when you change “Mail server” or “Port” or “Encryption”")
	for name, value := range map[string]string{"field.server": "smtp.evil.example", "field.port": "25", "field.encryption": "none"} {
		s.want(s.send("POST", to, with("field.password", "", name, value)), 422, "entered again: Password")
	}
	s.want(s.send("POST", to, with("name", "New name", "field.to", "others@example.com", "field.password", "")), 303)
	s.want(s.get(to), 200, "New name", "others@example.com")
	s.want(s.send("POST", to, with("field.server", "smtp.other.example")), 303)
	s.want(s.get(to), 200, "smtp.other.example")
}

func TestRemoveAConnection(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", mailForm)
	s.want(s.get(to+"/remove"), 200, "Remove <bdi>Team</bdi>?", "No alert waits for it")
	id := strings.TrimPrefix(to, "/connections/")
	if _, err := s.store.Exec("INSERT INTO state VALUES ('alert.waiting.' || ?, 41)", id); err != nil {
		t.Fatal(err)
	}
	s.want(s.get(to+"/remove"), 200, "41 alerts that wait for it are deleted too")
	s.want(s.get("/connections"), 200, "41 alerts wait.")
	a := s.send("POST", to+"/remove", url.Values{})
	s.want(a, 303)
	if a.Header.Get("Location") != "/connections" {
		t.Errorf("leads to %q", a.Header.Get("Location"))
	}
	s.want(s.get("/connections"), 200, "Nobody is told")
	s.want(s.send("POST", to+"/test", url.Values{}), 404)
}

func TestSendATest(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", mailForm)
	s.want(s.send("POST", to+"/test", url.Values{}), 200, "The test worked.")
	s.want(s.get(to), 200, "Works.", "just now")
	s.answer("smtp.example.com", func(context.Context) error { return fmt.Errorf("%w: the <b>user</b> is not known", alert.ErrRefused) })
	s.want(s.send("POST", to+"/test", url.Values{}), 200, "The test did not work.</b> The &lt;b&gt;user&lt;/b&gt; is not known.")
	s.want(s.get("/connections"), 200, "Does not work", "The &lt;b&gt;user&lt;/b&gt; is not known.")
}

func TestTestsAreLimited(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", mailForm)
	s.tests.Limit, s.allTests.Limit = 2, 3
	sent := 0
	s.answer("smtp.example.com", func(context.Context) error { sent++; return nil })
	for _, status := range []int{200, 200, 429} {
		s.want(s.send("POST", to+"/test", url.Values{}), status)
	}
	s.login() // another session
	s.want(s.send("POST", to+"/test", url.Values{}), 200)
	a := s.send("POST", to+"/test", url.Values{})
	s.want(a, 429, "No test was sent.", "Wait a minute")
	if sent != 3 || a.Header.Get("Retry-After") == "" {
		t.Errorf("%d tests were sent, %v", sent, a.Header)
	}
}

// While a service does not answer, other pages and storing go on. TestATestMayTakeLongerThanAQuery has how a test ends.
func TestASlowTestHoldsUpNothing(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", mailForm)
	s.testTimeout = time.Minute
	began, answered, end := make(chan struct{}), make(chan answer), make(chan struct{})
	s.answer("smtp.example.com", func(ctx context.Context) error {
		close(began)
		select {
		case <-end:
		case <-ctx.Done():
		}
		return errors.New("it took long")
	})
	go func() { answered <- s.send("POST", to+"/test", url.Values{}) }()
	<-began
	s.want(s.get("/connections"), 200, "Team")
	s.add("mail", mailForm)
	select {
	case <-answered:
		t.Fatal("the test did not wait for the service")
	default:
	}
	close(end)
	s.want(<-answered, 200, "It took long.")

	if longest := 3*queryTimeout + testTimeout; longest >= writeTimeout {
		t.Errorf("a test can take %v, and the answer is cut off after %v", longest, writeTimeout)
	}
}

func TestHostileConnection(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", with("name", `<script>"x`, "field.user", `"><img src=x>`))
	for _, path := range []string{"/connections", to, to + "/remove"} {
		a := s.get(path)
		s.want(a, 200, "&lt;script&gt;")
		if strings.Contains(a.text, "<script>") || strings.Contains(a.text, "<img src=x") {
			t.Errorf("%s: not escaped\n%s", path, a.text)
		}
	}
}

// Such as after the key file was lost, or with a row that a newer lensd wrote.
func TestConnectionsThatCannotBeUsed(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", mailForm)
	if _, err := s.store.Exec("UPDATE state SET value = json_set(value, '$.secrets', 'AAAA') WHERE key LIKE 'alert.connection.%'"); err != nil {
		t.Fatal(err)
	}
	s.want(s.get(to), 200, "Cannot send.", "entered again")
	s.want(s.send("POST", to, with("field.password", "")), 422, "entered again")
	s.want(s.send("POST", to, mailForm), 303)
	for name, value := range map[string]string{"bad": `{"name":7`, "newer": `{"kind":"pigeon","name":"Loft"}`} {
		if _, err := s.store.Exec("INSERT INTO state VALUES ('alert.connection.' || ?, ?)", name, value); err != nil {
			t.Fatal(err)
		}
		s.want(s.get("/connections/"+name), 200, "Cannot send.", "Remove this connection")
		s.want(s.send("POST", "/connections/"+name, mailForm), 422)
	}
	s.want(s.get("/connections"), 200, "Loft", "pigeon", "No name", "Team")
	s.want(s.send("POST", "/connections/bad/remove", url.Values{}), 303)
}

// Each field has a label, and what it points to for its explanation is there.
func TestFormsAreLabelled(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", mailForm)
	about, id := regexp.MustCompile(`aria-describedby="([^"]+)"`), regexp.MustCompile(`<(?:input|select) id="([^"]+)"`)
	for _, path := range []string{"/connections/add?kind=mail", "/connections/add?kind=chat", to} {
		page := s.get(path).text
		for _, found := range about.FindAllStringSubmatch(page, -1) {
			if strings.Count(page, `id="`+found[1]+`"`) != 1 {
				t.Errorf("%s: nothing is %s", path, found[1])
			}
		}
		for _, found := range id.FindAllStringSubmatch(page, -1) {
			if !strings.Contains(page, `<label for="`+found[1]+`">`) {
				t.Errorf("%s: %s has no label", path, found[1])
			}
		}
	}
}
