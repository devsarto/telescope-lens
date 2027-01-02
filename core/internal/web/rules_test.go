package web

import (
	"context"
	"errors"
	"net/url"
	"strings"
	"testing"
	"time"

	"lensd/internal/alert"
)

// rulesOf is the form on the page of a connection.
func rulesOf(pairs ...string) url.Values {
	form := url.Values{"news": {""}, "environments": {""}, "from": {""}, "to": {""}, "zone": {""}}
	for i := 0; i < len(pairs); i += 2 {
		form.Set(pairs[i], pairs[i+1])
	}
	return form
}

// quietNow are quiet hours that began an hour ago and end in some hours, whatever the time is.
func quietNow() url.Values {
	now := time.Now().UTC()
	return rulesOf("from", now.Add(-time.Hour).Format("15:04"), "to", now.Add(5*time.Hour).Format("15:04"), "zone", "UTC")
}

func TestChooseWhatAConnectionHearsOf(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", mailForm)
	all := "It hears of new issues and of those that came back, at any time."
	s.has(s.get(to), all, `<option value="" selected>New issues and those that came back`, `<option value="" selected>Choose one`, `<option value="Africa/Cairo">`, "!Quiet hours are on")
	s.has(s.get(to), "also told when a scheduled task fails or did not start, when no backup of Lens was made", "Only the quiet hours count")
	s.has(s.get("/connections"), all)
	s.want(s.send("POST", to+"/test", url.Values{}), 200, "The test worked.")
	before := s.stored()

	a := s.send("POST", to+"/rules", rulesOf("news", "new", "environments", "production, qa", "from", "22:00", "to", "08:00", "zone", "Africa/Cairo"))
	s.want(a, 303)
	sentence := "It hears of new issues only, in the environment production or qa or an unknown one, but not from 22:00 to 08:00 (Africa/Cairo): what happens then comes as one message afterwards."
	page := s.get(a.Header.Get("Location"))
	s.has(page, sentence, "It is saved.", `<option value="new" selected>`, `value="production, qa"`, `value="22:00"`, `value="08:00"`, `<option value="Africa/Cairo" selected>`,
		"Works.", "!Send a test to see whether it works")
	s.has(s.get("/connections"), sentence, "Works.")
	if !strings.HasPrefix(s.stored(), before[:strings.Index(before, "alert.result.")]) {
		t.Errorf("new rules changed the connection:\n%s\n%s", before, s.stored())
	}
	s.want(s.send("POST", to+"/rules", rulesOf("summary", "09:00", "zone", "UTC")), 303)
	s.has(s.get(to), all+" A summary comes each day at 09:00 (UTC).", `name="summary" type="time" value="09:00"`)
	s.want(s.send("POST", to+"/rules", rulesOf()), 303)
	s.has(s.get(to), all)
	s.want(s.send("POST", "/connections/none/rules", rulesOf()), 404)
}

// What was typed stays, and nothing is saved.
func TestAMistakeInTheRules(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", mailForm)
	before := s.stored()
	s.want(s.send("POST", to+"/rules", rulesOf("news", "back", "environments", "qa, <b>", "from", "22:00", "zone", "UTC")), 422,
		"Nothing was saved.", "Quiet hours need both times", `<option value="back" selected>`, `value="qa, &lt;b&gt;"`, `value="22:00"`, `<option value="UTC" selected>`)
	s.want(s.send("POST", to+"/rules", rulesOf("environments", "x "+secret)), 422, "text of a secret")
	s.want(s.send("POST", to+"/rules", rulesOf("environments", "https://chat.example/"+secret, "from", "22:00")), 422, "not an address")
	s.want(s.send("POST", to+"/rules", rulesOf("environments", strings.Repeat("x", maxForm))), 422, "too much text")
	if s.stored() != before {
		t.Errorf("stored %s", s.stored())
	}
	s.want(s.send("POST", to+"/rules", rulesOf("environments", "<b>")), 303)
	s.has(s.get("/connections"), "in the environment &lt;b&gt; or")
}

func TestQuietHoursAreSaid(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", mailForm)
	form := quietNow()
	s.want(s.send("POST", to+"/rules", form), 303)
	on := "Quiet hours are on until " + form.Get("to")
	s.has(s.get(to), on)
	s.has(s.get("/connections"), on)
	s.has(s.send("POST", to+"/test", url.Values{}), "The test worked.", on, "A test is sent all the same")
	s.answer("smtp.example.com", func(context.Context) error { return errors.New("closed") })
	s.has(s.send("POST", to+"/test", url.Values{}), "The test did not work.", on)
	if _, err := s.store.Exec("UPDATE state SET value = '{' WHERE key LIKE 'alert.rules.%'"); err != nil {
		t.Fatal(err)
	}
	s.has(s.get(to), "cannot be read, so it hears of everything", "!Quiet hours are on")
}

func TestWhoMissedAMessageIsNamed(t *testing.T) {
	s := forUser(t)
	to := s.add("mail", mailForm)
	s.answer("smtp.example.com", func(context.Context) error {
		return &alert.PartlyError{Err: errors.New("the server did not take it for <b@example.com>")}
	})
	s.want(s.send("POST", to+"/test", url.Values{}), 200, "The test arrived, but not for everybody.", "The server did not take it for &lt;b@example.com&gt;.")
	for _, path := range []string{"/connections", to} {
		s.has(s.get(path), "Works, but not for everybody.", "The server did not take it for &lt;b@example.com&gt;.", "!Does not work")
	}
}
