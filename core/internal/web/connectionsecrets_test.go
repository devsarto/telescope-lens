package web

import (
	"context"
	"fmt"
	"net/url"
	"regexp"
	"strings"
	"testing"
	"testing/synctest"
	"time"

	"lensd/internal/alert"
)

// stored is everything the database has, as text.
func (s *site) stored() (all string) {
	s.t.Helper()
	if err := s.store.QueryRow("SELECT coalesce(group_concat(key || value, char(10)), '') FROM state").Scan(&all); err != nil {
		s.t.Fatal(err)
	}
	return all
}

// An address is a secret without its https:// too, and a password is one in every field.
func TestASecretInAnotherFieldIsRefused(t *testing.T) {
	s := forUser(t)
	address := func(name string) url.Values {
		return url.Values{"name": {name}, "field.address": {"https://chat.example/T0/" + secret}}
	}
	chat, mail := s.add("chat", address("Team")), s.add("mail", mailForm)
	for _, path := range []string{"/connections/add?kind=chat", chat} {
		for _, name := range []string{"chat.example/T0/" + secret, "see Chat.example/T0/" + secret} {
			s.want(s.send("POST", path, address(name)), 422, "a secret")
		}
	}
	for _, path := range []string{"/connections/add?kind=mail", mail} {
		for _, field := range []string{"name", "field.server", "field.from", "field.to"} {
			s.want(s.send("POST", path, with(field, "x."+secret)), 422, "a secret")
		}
	}
	// The stored ones count as well, when they are not entered again.
	s.want(s.send("POST", chat, url.Values{"name": {"chat.example/T0/" + secret}}), 422, "a secret")
	s.want(s.send("POST", mail, with("name", secret, "field.password", "")), 422, "a secret")
	if strings.Contains(s.stored(), secret) {
		t.Errorf("a secret is stored as it is:\n%s", s.stored())
	}
	s.want(s.send("POST", mail, with("field.password", "lens")), 303) // a common word is no secret inside another text
}

// Postmark has one token for both. Then the user is a secret as well.
func TestOneTokenAsUserAndPassword(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", with("field.user", secret))
	page := s.get(to)
	s.want(page, 200)
	s.has(page, `name="field.user" type="password"`)
	if strings.Contains(s.stored(), secret) {
		t.Errorf("the token is stored as it is:\n%s", s.stored())
	}
	got := ""
	s.Web.settings.Alerts.Kinds[1].Connect = func(settings map[string]string, _ bool) alert.Channel {
		got = settings["user"] + " " + settings["password"]
		return answering{}
	}
	defer func() {
		s.Web.settings.Alerts.Kinds[1].Connect = func(settings map[string]string, _ bool) alert.Channel { return answering{settings["server"]} }
	}()
	s.want(s.send("POST", to, with("name", "New", "field.user", "", "field.password", "")), 303)
	s.want(s.send("POST", to+"/test", url.Values{}), 200, "The test worked.")
	if got != secret+" "+secret {
		t.Error("the token was not kept for both")
	}
	s.want(s.send("POST", to, with("field.user", "", "field.password", "", "field.port", "25")), 422, "entered again: User; Password")
	s.want(s.send("POST", to, with("field.user", "jane", "field.password", "other")), 303)
	s.has(s.get(to), `name="field.user" value="jane"`)
}

func TestOnlyWhatIsStoredIsSaid(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", with("field.password", "", "field.user", ""))
	s.has(s.get("/connections"), "!Secret, never shown")
	s.has(s.get(to), "!One is stored", "!Remove the stored one", "never shown again")
	s.want(s.send("POST", to, mailForm), 303)
	s.has(s.get("/connections"), "Secret, never shown")
	s.has(s.get(to), "One is stored", "Remove the stored one")
	s.has(s.get(s.add("chat", url.Values{"name": {"Team"}, "field.address": {"https://chat.example/x"}})), "One is stored", "!Remove the stored one") // it cannot be without

	// The box stays ticked after a mistake.
	s.has(s.send("POST", to, with("field.password", "", "forget.password", "yes", "name", "")), `name="forget.password" value="yes" checked`)
	s.want(s.send("POST", to, with("field.user", "", "field.password", "", "forget.password", "yes")), 303)
	s.has(s.get(to), "!One is stored")
	if strings.Count(s.stored(), `"secrets"`) != 1 { // that of the chat
		t.Errorf("it is still stored:\n%s", s.stored())
	}
}

// When the key is lost, a connection that needs no secret any more can go on without.
func TestAnUnreadableSecretCanBeRemoved(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", mailForm)
	if _, err := s.store.Exec("UPDATE state SET value = json_set(value, '$.secrets', 'AAAA') WHERE key LIKE 'alert.connection.%'"); err != nil {
		t.Fatal(err)
	}
	s.has(s.get(to), "!One is stored", "Remove the stored one")
	s.want(s.send("POST", to, with("field.user", "", "field.password", "", "forget.password", "yes")), 303)
	s.has(s.get(to), "!Cannot send.")
}

// The clock is a made-up one, so this takes no time.
func TestATestMayTakeLongerThanAQuery(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		s := forUser(t)
		to := s.add("mail", mailForm)
		s.answer("smtp.example.com", func(ctx context.Context) error {
			time.Sleep(testTimeout - time.Second)
			return ctx.Err()
		})
		s.want(s.send("POST", to+"/test", url.Values{}), 200, "The test worked.")
		s.answer("smtp.example.com", func(ctx context.Context) error { <-ctx.Done(); return fmt.Errorf("no answer in time") })
		began := time.Now()
		s.want(s.send("POST", to+"/test", url.Values{}), 200, "No answer in time.", "A test waits only 12 seconds.")
		if took := time.Since(began); took != testTimeout {
			t.Errorf("a test without an answer took %v", took)
		}
	})
}

func TestItSaysThatItWasSaved(t *testing.T) {
	s := forUser(t)
	for _, path := range []string{"/connections/add?kind=mail", s.add("mail", mailForm)} {
		a := s.send("POST", path, mailForm)
		s.has(s.get(a.Header.Get("Location")), "<b>It is saved.</b>")
	}
}

func TestWhatWasGivenUpIsSaid(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", mailForm)
	s.has(s.get(to), "!given up")
	if _, err := s.store.Exec(`INSERT INTO state VALUES ('alert.result.' || ?, '{"failed":1,"reason":"closed","given_up":3}')`, strings.TrimPrefix(to, "/connections/")); err != nil {
		t.Fatal(err)
	}
	s.has(s.get(to), "3 alerts were given up")
	s.answer("smtp.example.com", func(context.Context) error { return alert.ErrRefused })
	s.has(s.send("POST", to+"/test", url.Values{}), "given up after a day", "5 tries", "3 alerts were given up")
}

func TestAFieldWithChoicesIsAList(t *testing.T) {
	s := forUser(t)
	page := s.get("/connections/add?kind=mail")
	s.has(page, `<label for="field-encryption">Encryption</label>`, `<select id="field-encryption" name="field.encryption"`, `<option value="">Choose one`, `<option value="tls">From the start</option>`, "!selected")
	to := s.add("mail", with("field.encryption", "none"))
	s.has(s.get(to), `<option value="none" selected>Not at all</option>`, `<option value="tls">`)
	s.has(s.get("/connections"), "Not at all")
	s.has(s.send("POST", to, with("field.encryption", "tls", "field.to", "")), `<option value="tls" selected>`)
}

// A name of 100 characters without a space made the page for removing as wide as the name. Only a browser can measure
// that, so this is about the line that prevents it.
func TestALongNameBreaksInEveryHeading(t *testing.T) {
	s := forUser(t)
	style := s.get("/assets/lens.css").text
	for heading, page := range map[string]string{".empty h1": "connectionremove.html", ".head h1": "connection.html", ".connections h2": "connections.html"} {
		rule := regexp.MustCompile(`(?m)^` + regexp.QuoteMeta(heading) + ` \{.*overflow-wrap: anywhere`)
		if !rule.MatchString(style) {
			t.Errorf("%s: a long name in %s does not break", page, heading)
		}
	}
}
