package web

import (
	"context"
	"fmt"
	"net"
	"net/http"
	"net/url"
	"os"
	"regexp"
	"strings"
	"testing"
	"time"

	"lensd/internal/backup"
	"lensd/internal/s3"
	"lensd/internal/s3/s3test"
)

var recoveryKey = regexp.MustCompile(`(?:[A-Z2-7]{4}-){7}[A-Z2-7]{4}`)

// withStorage is a dashboard whose storage is on this machine, which a real one would refuse.
func withStorage(t *testing.T) (*site, *s3test.Server) {
	t.Helper()
	s := forUser(t)
	s.settings.Backups.Dialer = func(bool) *net.Dialer { return &net.Dialer{} }
	return s, s3test.Start(t)
}

func storageOf(server *s3test.Server, pairs ...string) url.Values {
	form := url.Values{"address": {server.URL}, "region": {s3test.Region}, "bucket": {s3test.Bucket}, "folder": {"shop"}, "key": {s3test.KeyID}, "secret": {s3test.Secret}}
	for i := 0; i < len(pairs); i += 2 {
		form.Set(pairs[i], pairs[i+1])
	}
	return form
}

// hides checks that a text was never on a page, in an address or in the log.
func (s *site) hides(secret string, answers ...answer) {
	s.t.Helper()
	for _, a := range answers {
		if strings.Contains(a.text, secret) || strings.Contains(fmt.Sprint(a.Header), secret) {
			s.t.Errorf("%q is in an answer:\n%v\n%s", secret, a.Header, a.text)
		}
	}
	if strings.Contains(s.log.String(), secret) {
		s.t.Errorf("%q is in the log:\n%s", secret, s.log)
	}
}

// wait runs the copies until the page has a text.
func (s *site) wait(text string) answer {
	s.t.Helper()
	ctx, stop := context.WithCancel(s.t.Context())
	ended := make(chan bool)
	go func() { s.settings.Backups.Run(ctx); close(ended) }()
	defer func() { stop(); <-ended }()
	for end := time.Now().Add(time.Minute); time.Now().Before(end); time.Sleep(10 * time.Millisecond) {
		if p := s.get("/backup"); strings.Contains(p.text, text) {
			return p
		}
	}
	s.t.Fatalf("the page never has %q:\n%s", text, s.get("/backup").text)
	return answer{}
}

func TestSetUpABackup(t *testing.T) {
	s, server := withStorage(t)
	page := s.get("/backup")
	s.has(page, `aria-current="page">Backup`, "recovery key, once", `name="address"`, `type="password"`, "!Make a copy now", "!Remove")
	a := s.send("POST", "/backup/storage", storageOf(server))
	recovery := recoveryKey.FindString(a.text)
	if a.StatusCode != 200 || recovery == "" || a.Header.Get("Cache-Control") != "no-store" {
		t.Fatalf("no recovery key: %d %v\n%s", a.StatusCode, a.Header, a.text)
	}
	s.has(a, "shown only now", "a copy is made each day at 04:00", "newest 14 are kept", "!"+s3test.Secret)

	page = s.get("/backup")
	s.has(page, "No good copy was noted here yet", "Next copy:", "Make a copy now", `value="shop"`, `value="04:00"`, `value="14"`, "!begins with http://", "!Nobody has said when")
	// A second click, or somebody loads the answer again: the one before was perhaps never seen.
	again := s.send("POST", "/backup/storage", storageOf(server))
	s.want(again, 200, "shown only now", "takes the place of the one from before")
	s.hides(recovery, page, again)
	if recovery = recoveryKey.FindString(again.text); recovery == "" {
		t.Error("the second answer has no key")
	}

	if a := s.send("POST", "/backup/now", url.Values{}); a.StatusCode != 303 || a.Header.Get("Location") != "/backup" {
		t.Errorf("got %d %v", a.StatusCode, a.Header)
	}
	s.has(s.get("/backup"), "A copy is being made")
	page = s.wait("last good copy</span>") // the list has it a moment later than the line above it
	s.has(page, "Last good copy:", "1 copy, as the storage listed them", "!A copy is being made")
	s.hides(recovery, page)
	s.hides(s3test.Secret, page, s.get("/backup"))
	if copies := len(server.Files()); copies != 1 {
		t.Errorf("there is %v", server.Files())
	}
	again = s.send("POST", "/backup/storage", storageOf(server)) // the copy needs the key from before
	s.want(again, 303)
	page = s.get(again.Header.Get("Location"))
	s.has(page, "stays the one from before", "<b>You do not have the recovery key?</b>", "lensd backup remove")
	s.hides(recovery, again, page)
}

// Nothing is saved, what was right stays, and no secret comes back, wherever it was typed.
func TestMistakesInTheStorage(t *testing.T) {
	s, server := withStorage(t)
	const long = "wJalrXUtnFEMI0K7MDENGbPxRfiCYEXAMPLEKEY1"
	for _, test := range []struct {
		pairs []string
		want  []string
	}{
		{[]string{"secret", long}, []string{"the secret is wrong", `value="shop"`, `value="` + server.URL, "Enter this again"}},
		{[]string{"secret", ""}, []string{"The secret is empty", `value="copies"`}},
		{[]string{"key", long}, []string{"does not know this key id"}},
		{[]string{"bucket", long}, []string{"no bucket with this name", "Enter this again"}},
		{[]string{"key", s3test.KeyID + "x"}, []string{"does not know this key id", "!" + s3test.KeyID + "x"}},
		{[]string{"folder", s3test.Secret}, []string{"text of the secret is in another field"}},
		{[]string{"region", long}, []string{"not where the address and the region say"}},
		{[]string{"address", "https://user:" + long + "@127.0.0.1"}, []string{"must begin with https://"}},
		{[]string{"address", server.URL + "/" + long}, []string{"Nothing was saved."}},
		{[]string{"address", "http://127.0.0.1:1"}, []string{"cannot be reached: connect: connection refused", `value="http://127.0.0.1:1"`}},
		{[]string{"bucket", "other"}, []string{"no bucket with this name", `value="other"`}},
	} {
		s.tests.Limit, s.allTests.Limit = 100, 100
		a := s.send("POST", "/backup/storage", storageOf(server, test.pairs...))
		if a.StatusCode != 422 {
			t.Errorf("%v: got %d", test.pairs, a.StatusCode)
		}
		s.has(a, append(test.want, "Nothing was saved.")...)
		s.hides(long, a)
		s.hides(s3test.Secret, a)
		s.has(s.get("/backup"), "recovery key, once") // still not set up
	}
	s.want(s.send("POST", "/backup/plan", url.Values{"at": {"04:00"}, "zone": {"UTC"}, "keep": {"3"}}), 404)
	s.tests.Limit = 1
	if a := s.send("POST", "/backup/storage", storageOf(server)); a.StatusCode != 429 || a.Header.Get("Retry-After") == "" || !strings.Contains(a.text, "many tries") {
		t.Errorf("got %d\n%s", a.StatusCode, a.text)
	}
}

// A second click on the button ends the first request. What nobody would see is not made.
func TestTheBrowserLeavesBeforeTheKey(t *testing.T) {
	s, server := withStorage(t)
	browser, leave := context.WithCancel(t.Context())
	server.SetBefore(func(_ http.ResponseWriter, r *http.Request) bool {
		if r.URL.Query().Get("prefix") == "shop/lensd-" { // all was tried
			leave()
		}
		return false
	})
	a := s.send("POST", "/backup/storage", storageOf(server), func(r *http.Request) { *r = *r.WithContext(browser) })
	server.SetBefore(nil)
	if key := recoveryKey.FindString(a.text); key != "" {
		t.Error("there is a key for nobody")
	}
	if a := s.send("POST", "/backup/storage", storageOf(server)); recoveryKey.FindString(a.text) == "" {
		t.Errorf("the second one has no key:\n%s", a.text)
	}
}

// The storage takes the connection and never answers: each page is there all the same, and the form ends.
func TestADeadStorage(t *testing.T) {
	s, server := withStorage(t)
	s.send("POST", "/backup/storage", storageOf(server))
	dead := make(chan bool)
	defer close(dead)
	asked := make(chan bool, 100)
	server.SetBefore(func(http.ResponseWriter, *http.Request) bool { asked <- true; <-dead; return false })
	ctx, stop := context.WithCancel(t.Context())
	ended := make(chan bool)
	go func() { s.settings.Backups.Run(ctx); close(ended) }()
	<-asked
	s.send("POST", "/backup/now", url.Values{})
	<-asked
	s.has(s.get("/backup"), "A copy is being made", "Lens is reading the list")
	s.want(s.send("POST", "/backup/plan", url.Values{"at": {"05:00"}, "zone": {"UTC"}, "keep": {"14"}}), 303)
	s.want(s.send("POST", "/backup/now", url.Values{}), 303)
	s.testTimeout = 50 * time.Millisecond
	s.want(s.send("POST", "/backup/storage", storageOf(server)), 422, "The storage did not answer everything in 50ms")
	stop()
	<-ended
}

func TestChooseWhenAndHowMany(t *testing.T) {
	s, server := withStorage(t)
	s.send("POST", "/backup/storage", storageOf(server))
	plan := func(pairs ...string) url.Values {
		form := url.Values{"at": {"03:30"}, "zone": {"Africa/Cairo"}, "keep": {"20"}}
		for i := 0; i < len(pairs); i += 2 {
			form.Set(pairs[i], pairs[i+1])
		}
		return form
	}
	a := s.send("POST", "/backup/plan", plan())
	s.want(a, 303)
	s.has(s.get(a.Header.Get("Location")), "It is saved.", `value="03:30"`, `<option value="Africa/Cairo" selected>`, `value="20"`, ", 03:30 (Africa/Cairo).")
	for want, form := range map[string]url.Values{"must be from 1 to": plan("keep", "0"), "must be from 1 to 10000": plan("keep", "many"), "from 00:00 to 23:59": plan("at", "25:00"),
		"Choose the time zone": plan("zone", "")} {
		a := s.send("POST", "/backup/plan", form)
		s.want(a, 422, want, `value="`+form.Get("at")+`"`)
		s.has(s.get("/backup"), `value="03:30"`, `value="20"`)
	}

	// A smaller number: first the page says how many go.
	s.has(s.send("POST", "/backup/plan", plan("keep", "5")), "Keep only 5?", "has not given its list yet")
	good := time.Now().UTC()
	for n := range 12 {
		server.SetFile(fmt.Sprintf("shop/lensd-%s-abcdefgh.backup", good.AddDate(0, 0, -n).Format("20060102T150405Z")), []byte("x"))
	}
	s.wait("12 copies, as the storage listed them")
	a = s.send("POST", "/backup/plan", plan("keep", "5"))
	s.want(a, 200, "Keep only 5?", "There are 12 copies", "The oldest 8 are deleted", `name="sure" value="5"`)
	s.has(s.get("/backup"), `value="20"`)
	s.has(s.send("POST", "/backup/plan", plan("keep", "4", "sure", "5")), "The oldest 9 are deleted") // he was told of another number
	s.want(s.send("POST", "/backup/plan", plan("keep", "5", "sure", "5")), 303)
	s.has(s.get("/backup"), `value="5"`)
	s.want(s.send("POST", "/backup/plan", plan("keep", "6")), 303)
	if len(server.Files()) != 12 {
		t.Error("something was deleted without a new copy")
	}
	s.want(s.send("POST", "/backup/plan", plan("at", "", "zone", "")), 303)
	s.has(s.get("/backup"), "No copy is made by itself, because no time is chosen")
}

func TestThePageOfARestoredServer(t *testing.T) {
	s, server := withStorage(t)
	s.send("POST", "/backup/storage", storageOf(server))
	if err := backup.HoldBack(t.Context(), s.store); err != nil {
		t.Fatal(err)
	}
	s.has(s.get("/backup"), "restored from a copy", "folder “shop”", `action="/backup/go-on"`, "!Make a copy now", "!Next copy:")
	s.want(s.send("POST", "/backup/go-on", url.Values{}), 303)
	s.has(s.get("/backup"), "!restored from a copy", "Make a copy now", "Next copy:")
}

// The reason can only be words of our own, and everything else from the storage is escaped.
func TestWhatTheBackupPageSaysOfTrouble(t *testing.T) {
	s, server := withStorage(t)
	s.send("POST", "/backup/storage", storageOf(server))
	s.exec(`INSERT OR REPLACE INTO state VALUES ('backup.history', json_object('failed', unixepoch() * 1000, 'reason', 'the storage is <b>full', 'not_deleted', 'it does not allow that',
		'deleted', 30, 'good', unixepoch() * 1000 - 200000000, 'name', 'lensd-c', 'size', 3500000))`)
	s.has(s.get("/backup"), "The last try did not work.", "The storage is &lt;b&gt;full.", "Old copies are still there.", "It does not allow that.", "30 old ones were deleted", "3.3 MB", "2 days ago")
	s.exec(`UPDATE state SET value = json_set(value, '$.place.address', 'http://storage.test') WHERE key = 'backup.storage'`)
	s.has(s.get("/backup"), "begins with http://")
	s.exec(`UPDATE state SET value = 'x' WHERE key = 'backup.plan'`)
	s.has(s.get("/backup"), "Nobody has said when")
	s.exec(`UPDATE state SET value = '{"place":{"folder":"shop"},"secrets":"AAAA"}' WHERE key = 'backup.storage'`)
	s.has(s.get("/backup"), "No copy can be made.", "have to be entered again", "!Make a copy now")
}

func (s *site) exec(statement string) {
	s.t.Helper()
	if _, err := s.store.Exec(statement); err != nil {
		s.t.Fatal(err)
	}
}

// A command sets up another folder while the page knows the copies of the one before.
func TestTheListOfAnotherFolder(t *testing.T) {
	s, server := withStorage(t)
	s.send("POST", "/backup/storage", storageOf(server))
	for n := range 3 {
		server.SetFile(fmt.Sprintf("shop/lensd-%s-abcdefgh.backup", time.Now().UTC().AddDate(0, 0, -n).Format("20060102T150405Z")), []byte("x"))
	}
	s.wait("3 copies, as the storage listed them")
	command := backup.New(s.store, s.settings.Alerts.Database, 0)
	place := s3.Place{Address: server.URL, Region: s3test.Region, Bucket: s3test.Bucket, Folder: "other", KeyID: s3test.KeyID, Secret: s3test.Secret}
	if _, err := command.Set(t.Context(), place); err != nil {
		t.Fatal(err)
	}
	s.has(s.get("/backup"), `value="other"`, "Lens is reading the list", "!3 copies", "!lensd-20")
	s.want(s.send("POST", "/backup/plan", url.Values{"at": {"04:00"}, "zone": {"UTC"}, "keep": {"5"}}), 200, "Keep only 5?", "has not given its list yet")
	s.has(s.get("/backup"), `value="14"`)
}

// An older lensd made copies and noted nothing about them.
func TestThePageAfterAnUpdate(t *testing.T) {
	s, server := withStorage(t)
	s.send("POST", "/backup/storage", storageOf(server))
	s.exec("DELETE FROM state WHERE key IN ('backup.history', 'backup.plan')")
	server.SetFile("shop/lensd-20270102T040000Z-abcdefgh.backup", []byte("x"))
	s.has(s.wait("1 copy, as the storage listed them"), "No good copy was noted here yet.", "made before Lens noted that", "lensd-20270102T040000Z-abcdefgh.backup", "Nobody has said when", "!There is no good copy")
}

func TestThePageWithoutTheKeyFile(t *testing.T) {
	s, server := withStorage(t)
	s.send("POST", "/backup/storage", storageOf(server))
	if err := os.Remove(s.settings.Alerts.Database + ".key"); err != nil {
		t.Fatal(err)
	}
	s.has(s.wait("No copy can be made."), "is missing", "without these settings", "!Next copy:", "!The storage did not give its list", "!Make a copy now")
}
