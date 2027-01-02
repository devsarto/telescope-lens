package web

import (
	"context"
	"database/sql"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"net/url"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
	"testing"
	"time"

	"lensd/internal/alert"
	"lensd/internal/backup"
	"lensd/internal/db"
	"lensd/internal/explain"
)

const (
	email    = "jane@example.com"
	password = "correct horse 1"
)

// site is a dashboard, and a browser that keeps its cookies.
type site struct {
	*Web
	t      *testing.T
	log    *output
	store  *sql.DB
	routes http.Handler
	cookie *http.Cookie
}

// output is a log that is written and read at the same time.
type output struct {
	lock sync.Mutex
	text strings.Builder
}

func (o *output) Write(p []byte) (int, error) {
	o.lock.Lock()
	defer o.lock.Unlock()
	return o.text.Write(p)
}

func (o *output) String() string {
	o.lock.Lock()
	defer o.lock.Unlock()
	return o.text.String()
}

func (s *site) wantLog(texts ...string) {
	s.t.Helper()
	for _, text := range texts {
		if !strings.Contains(s.log.String(), text) {
			s.t.Errorf("%q is not in the log:\n%s", text, s.log)
		}
	}
}

func newSite(t *testing.T) *site {
	t.Helper()
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	store, err := db.Open(path)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { store.Close() })
	reader, err := db.OpenReader(path)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { reader.Close() })
	log := &output{}
	w := New(Settings{Inbox: "/srv/shop/inbox", AddUser: "lensd user -db /srv/lens.sqlite you@example.com",
		Alerts: alert.Settings{Database: path, Kinds: testKinds}, Backups: backup.New(store, path, 0),
		Explainer: explain.New(store, path, false, slog.New(slog.NewTextHandler(log, nil)))},
		reader, store, slog.New(slog.NewTextHandler(log, nil)))
	w.latestTime = time.Minute // a slow machine must not change what a page has
	return &site{Web: w, t: t, log: log, store: store, routes: w.routes()}
}

func (s *site) addUser() {
	s.t.Helper()
	if _, err := SetPassword(s.t.Context(), s.store, email, password); err != nil {
		s.t.Fatal(err)
	}
}

type answer struct {
	*http.Response
	text string
}

// ourScript is the one that each page of ours begins with. It is taken out, so that a test finds any other.
var ourScript = regexp.MustCompile(`<script src="/assets/theme\.js\?v=[0-9a-f]{12}"></script>`)

// send is a request on a connection from a proxy on this server. change can make it another one.
func (s *site) send(method, path string, form url.Values, change ...func(*http.Request)) answer {
	s.t.Helper()
	r := httptest.NewRequest(method, path, strings.NewReader(form.Encode()))
	r.RemoteAddr = "127.0.0.1:5000"
	if form != nil {
		r.Header.Set("Content-Type", "application/x-www-form-urlencoded")
	}
	if s.cookie != nil {
		r.AddCookie(s.cookie)
	}
	for _, c := range change {
		c(r)
	}
	recorder := httptest.NewRecorder()
	s.routes.ServeHTTP(recorder, r)
	a := answer{Response: recorder.Result()}
	body, err := io.ReadAll(a.Body)
	if err != nil {
		s.t.Fatal(err)
	}
	a.text = ourScript.ReplaceAllString(string(body), "")
	return a
}

func (s *site) get(path string) answer {
	s.t.Helper()
	return s.send("GET", path, nil)
}

func (s *site) tryLogin(email, password string, change ...func(*http.Request)) answer {
	s.t.Helper()
	return s.send("POST", "/login", url.Values{"email": {email}, "password": {password}}, change...)
}

func (s *site) login() {
	s.t.Helper()
	a := s.tryLogin(email, password)
	if a.StatusCode != http.StatusSeeOther || len(a.Cookies()) != 1 {
		s.t.Fatalf("no login: %d %s", a.StatusCode, a.text)
	}
	s.cookie = a.Cookies()[0]
}

func from(address string) func(*http.Request) {
	return func(r *http.Request) { r.Header.Set("X-Forwarded-For", address) }
}

func (s *site) wantOut(a answer) {
	s.t.Helper()
	if a.StatusCode != http.StatusSeeOther || !strings.HasPrefix(a.Header.Get("Location"), "/login") {
		s.t.Errorf("got %d to %q, want the login", a.StatusCode, a.Header.Get("Location"))
	}
}

func (s *site) wantIn() {
	s.t.Helper()
	if a := s.get("/issues"); a.StatusCode != 200 || !strings.Contains(a.text, email) {
		s.t.Errorf("not logged in: %d", a.StatusCode)
	}
}

// endless is a form with a file in it that does not end before 1 MB.
type endless struct {
	io.Reader
	read int
}

func newEndless() *endless {
	begin := "--b\r\nContent-Disposition: form-data; name=\"f\"; filename=\"f\"\r\n\r\n"
	return &endless{Reader: io.MultiReader(strings.NewReader(begin), strings.NewReader(strings.Repeat("x", 1<<20)))}
}

func (e *endless) Read(into []byte) (int, error) {
	n, err := e.Reader.Read(into)
	e.read += n
	return n, err
}

func TestABodyWithoutEndIsNotRead(t *testing.T) {
	s := newSite(t)
	s.addUser()
	try := func(method, path string) {
		t.Helper()
		body := newEndless()
		s.send(method, path, nil, func(r *http.Request) {
			r.Body = io.NopCloser(body)
			r.Header.Set("Content-Type", "multipart/form-data; boundary=b")
		})
		if body.read > maxForm+4096 {
			t.Errorf("%s %s: read %d bytes", method, path, body.read)
		}
	}
	try("GET", "/login")
	try("POST", "/login")
	s.login()
	for _, path := range []string{"/issues", "/requests", "/requests/latest", "/login", "/connections/add"} {
		try("GET", path)
	}
}

func TestOnlyTheLoginAndItsAssetsAreOpen(t *testing.T) {
	s := newSite(t)
	s.addUser()
	for _, request := range []string{"GET /issues", "GET /issues?status=resolved", "HEAD /issues", "POST /issues", "GET /issues/1", "GET /requests", "GET /requests/latest", "GET /requests/a1", "GET /jobs", "GET /nothing", "GET /login/x", "GET /connections", "GET /connections/add", "POST /connections/add?kind=chat", "GET /connections/abc", "POST /connections/abc", "POST /connections/abc/test", "GET /connections/abc/remove", "POST /connections/abc/remove", "GET /backup", "POST /backup/storage", "POST /backup/plan", "POST /backup/now", "POST /backup/go-on", "GET /ai", "POST /ai", "POST /ai/test", "POST /ai/remove", "POST /issues/1/explain", "DELETE /login", "GET /assets/", "GET /status"} {
		method, path, _ := strings.Cut(request, " ")
		if a := s.send(method, path, nil); a.StatusCode != http.StatusSeeOther || !strings.HasPrefix(a.Header.Get("Location"), "/login") {
			t.Errorf("%s: %d to %q", request, a.StatusCode, a.Header.Get("Location"))
		}
	}
	for _, path := range []string{"/login", "/assets/lens.css", "/assets/icon.svg"} {
		if a := s.get(path); a.StatusCode != 200 {
			t.Errorf("%s: %d", path, a.StatusCode)
		}
	}
	for _, path := range []string{"/assets/..%2ftemplates%2fissues.html", "/assets/web.go"} {
		if a := s.get(path); a.StatusCode < 400 {
			t.Errorf("%s: %d", path, a.StatusCode)
		}
	}
	for _, made := range []string{"", "x", strings.Repeat("A", 52)} {
		s.cookie = &http.Cookie{Name: cookieName, Value: made}
		s.wantOut(s.get("/issues"))
	}
}

func TestHeaders(t *testing.T) {
	s := newSite(t)
	s.addUser()
	for _, path := range []string{"/login", "/issues", "/nothing", "/assets/lens.css"} {
		h := s.get(path).Header
		policy := h.Get("Content-Security-Policy")
		for _, part := range []string{"default-src 'none'", "style-src 'self'", "frame-ancestors 'none'", "form-action 'self'"} {
			if !strings.Contains(policy, part) {
				t.Errorf("%s: no %s in %q", path, part, policy)
			}
		}
		if h.Get("X-Content-Type-Options") != "nosniff" || h.Get("Referrer-Policy") != "same-origin" || h.Get("Cache-Control") != "no-store" {
			t.Errorf("%s: %v", path, h)
		}
	}
	// The address in a page changes with the file, so a browser may keep it.
	style := regexp.MustCompile(`/assets/lens\.css\?v=\w+`).FindString(s.get("/login").text)
	a := s.get(style)
	if !strings.Contains(a.Header.Get("Cache-Control"), "immutable") || !strings.HasPrefix(a.Header.Get("Content-Type"), "text/css") {
		t.Errorf("%q: %v", style, a.Header)
	}
}

func TestLogin(t *testing.T) {
	s := newSite(t)
	if a := s.get("/login"); !strings.Contains(a.text, "lensd user you@example.com") || strings.Contains(a.text, "/srv") || strings.Contains(a.text, `type="password"`) {
		t.Errorf("without a user:\n%s", a.text)
	}
	s.addUser()
	if a := s.get("/login"); strings.Contains(a.text, "lensd user") || !strings.Contains(a.text, `type="password"`) {
		t.Errorf("with a user:\n%s", a.text)
	}

	wrong, unknown := s.tryLogin(email, "correct horse 2"), s.tryLogin("john@example.com", password)
	if wrong.StatusCode != 403 || unknown.StatusCode != 403 || len(wrong.Cookies())+len(unknown.Cookies()) != 0 {
		t.Errorf("got %d and %d", wrong.StatusCode, unknown.StatusCode)
	}
	if strings.ReplaceAll(unknown.text, "john@", "jane@") != wrong.text {
		t.Error("the answer says which e-mail is known")
	}

	a := s.tryLogin(" Jane@Example.com ", password) // as a phone writes it
	if a.StatusCode != http.StatusSeeOther || a.Header.Get("Location") != "/" || len(a.Cookies()) != 1 {
		t.Fatalf("got %d to %q", a.StatusCode, a.Header.Get("Location"))
	}
	s.cookie = a.Cookies()[0]
	if c := s.cookie; !c.HttpOnly || c.Secure || c.SameSite != http.SameSiteLaxMode || c.Path != "/" || c.MaxAge != 14*24*60*60 {
		t.Errorf("cookie %+v", c)
	}
	s.wantIn()
	var kept int
	if err := s.store.QueryRow("SELECT count(*) FROM state WHERE key || value LIKE '%' || ? || '%'", s.cookie.Value).Scan(&kept); err != nil || kept != 0 {
		t.Errorf("the number of the session is in the database: %d %v", kept, err)
	}
	if a := s.get("/login?next=/issues?status=resolved"); a.Header.Get("Location") != "/issues?status=resolved" {
		t.Errorf("a login again: %d to %q", a.StatusCode, a.Header.Get("Location"))
	}
	over := s.tryLogin(email, password, func(r *http.Request) { r.Header.Set("X-Forwarded-Proto", "https") })
	if len(over.Cookies()) != 1 || !over.Cookies()[0].Secure {
		t.Errorf("over HTTPS: %v", over.Cookies())
	}
}

func TestLogout(t *testing.T) {
	s := newSite(t)
	s.addUser()
	s.login()
	if a := s.get("/logout"); a.StatusCode != 404 {
		t.Errorf("a link can log out: %d", a.StatusCode)
	}
	s.wantIn()
	a := s.send("POST", "/logout", url.Values{})
	s.wantOut(a)
	if len(a.Cookies()) != 1 || a.Cookies()[0].MaxAge != -1 {
		t.Errorf("cookies %v", a.Cookies())
	}
	s.wantOut(s.get("/issues")) // with the old cookie
}

func TestSessionEnds(t *testing.T) {
	s := newSite(t)
	s.addUser()
	s.login()
	old := s.cookie
	if _, err := s.store.Exec("UPDATE state SET value = json_set(value, '$.ends', ?) WHERE key LIKE 'session.%'", time.Now().UnixMilli()); err != nil {
		t.Fatal(err)
	}
	s.wantOut(s.get("/issues"))
	s.login() // deletes the old one
	s.wantIn()
	if email, err := readSession(t.Context(), s.reader, hashToken(old.Value), time.UnixMilli(0)); err != nil || email != "" {
		t.Errorf("the old session is still there: %q %v", email, err)
	}
}

func TestNewPasswordEndsTheSessions(t *testing.T) {
	s := newSite(t)
	s.addUser()
	if _, err := SetPassword(t.Context(), s.store, "john@example.com", password); err != nil {
		t.Fatal(err)
	}
	s.login()
	jane := s.cookie
	john := s.tryLogin("john@example.com", password).Cookies()[0]

	before, err := readUser(t.Context(), s.reader, email)
	if err != nil {
		t.Fatal(err)
	}
	if isNew, err := SetPassword(t.Context(), s.store, "Jane@example.com", "another horse 2"); err != nil || isNew {
		t.Fatalf("new %v %v", isNew, err)
	}
	s.cookie = jane
	s.wantOut(s.get("/issues"))
	s.cookie = john
	if a := s.get("/issues"); a.StatusCode != 200 {
		t.Errorf("another user was logged out: %d", a.StatusCode)
	}
	if a := s.tryLogin(email, password); a.StatusCode != 403 {
		t.Errorf("the old password: %d", a.StatusCode)
	}
	// A login that had read the old password when it was changed.
	if saved, err := saveSession(t.Context(), s.store, "hash", session{Email: email}, before, time.Now()); err != nil || saved {
		t.Errorf("saved %v %v", saved, err)
	}
}

func TestBadUsersAreRefused(t *testing.T) {
	s := newSite(t)
	for _, bad := range [][2]string{{email, "123456789"}, {email, strings.Repeat("x", 1001)}, {"jane", password}, {"Jane <jane@example.com>", password}, {"", password}} {
		if _, err := SetPassword(t.Context(), s.store, bad[0], bad[1]); err == nil {
			t.Errorf("%.40q was taken", bad)
		}
	}
	if some, err := hasUsers(t.Context(), s.reader); err != nil || some {
		t.Errorf("users: %v %v", some, err)
	}
}

func TestGuessingIsLimited(t *testing.T) {
	s := newSite(t)
	s.addUser()
	s.failed.Limit = 2
	for range 2 {
		if a := s.tryLogin(email, "wrong", from("203.0.113.1")); a.StatusCode != 403 {
			t.Errorf("got %d", a.StatusCode)
		}
	}
	// The right password too: otherwise the limit would say that it is right.
	a := s.tryLogin(email, password, from("203.0.113.1"))
	if a.StatusCode != 429 || a.Header.Get("Retry-After") == "" || len(a.Cookies()) != 0 {
		t.Errorf("got %d %v", a.StatusCode, a.Header)
	}
	for range 3 { // a right one does not count
		if a := s.tryLogin(email, password, from("203.0.113.2")); a.StatusCode != http.StatusSeeOther {
			t.Errorf("another address: %d", a.StatusCode)
		}
	}
}

// Tries that come together are counted one after the other, so that no more than the limit are checked.
func TestGuessingTogether(t *testing.T) {
	s := newSite(t)
	s.addUser()
	s.failed.Limit = 2
	results := make(chan int)
	for range 8 {
		go func() { results <- s.tryLogin(email, "wrong").StatusCode }()
	}
	got := map[int]int{}
	for range 8 {
		got[<-results]++
	}
	if got[403] != 2 || got[429] != 6 {
		t.Errorf("got %v", got)
	}
}

// An e-mail that is not known must take as long, and not by a wait: that could be told apart under load.
func TestUnknownEmailTakesTheSameWork(t *testing.T) {
	s := newSite(t)
	s.addUser()
	for _, email := range []string{email, "john@example.com"} {
		u, err := readUser(t.Context(), s.reader, email)
		if err != nil || u.Rounds != rounds || len(u.Salt) != 16 || len(u.Hash) != 32 {
			t.Errorf("%s: %+v %v", email, u, err)
		}
	}
	if a, b := nobody(), nobody(); string(a.Hash) == string(b.Hash) {
		t.Error("the hash of nobody is always the same")
	}
}

func TestOtherSitesCannotPost(t *testing.T) {
	s := newSite(t)
	s.addUser()
	s.login()
	for name, header := range map[string][2]string{
		"another site":     {"Sec-Fetch-Site", "cross-site"},
		"an older browser": {"Origin", "https://evil.example"},
	} {
		for _, path := range []string{"/logout", "/login", "/issues/1/resolve", "/connections/add?kind=chat", "/connections/abc", "/connections/abc/test", "/connections/abc/remove", "/backup/storage", "/backup/plan", "/backup/now", "/backup/go-on", "/ai", "/ai/test", "/ai/remove", "/issues/1/explain", "/api/issues/1/status", "/api/issues/bulk"} {
			a := s.send("POST", path, url.Values{}, func(r *http.Request) { r.Header.Set(header[0], header[1]) })
			if a.StatusCode != 403 {
				t.Errorf("%s, %s: %d", name, path, a.StatusCode)
			}
			if !strings.Contains(a.text, "Open Lens at its own address") || a.Header.Get("Content-Security-Policy") == "" {
				t.Errorf("%s, %s: it does not say what to do:\n%s", name, path, a.text)
			}
		}
	}
	s.wantIn()
}

func TestPagesAreLimited(t *testing.T) {
	s := newSite(t)
	s.addUser()
	s.login()
	s.loaded.Limit = 2
	for range 2 {
		s.wantIn()
	}
	a := s.get("/issues")
	if a.StatusCode != 429 || a.Header.Get("Retry-After") == "" || !strings.Contains(a.text, "Too many pages") {
		t.Errorf("got %d %v %s", a.StatusCode, a.Header, a.text)
	}
	if a := s.get("/assets/lens.css"); a.StatusCode != 200 {
		t.Errorf("the style sheet: %d", a.StatusCode)
	}
	s.login() // another session
	s.wantIn()
	// Who is not logged in is always sent to the login, and is not counted.
	for _, cookie := range []*http.Cookie{nil, {Name: cookieName, Value: "made up"}} {
		s.cookie = cookie
		for range 4 {
			s.wantOut(s.get("/issues"))
		}
	}
}

func TestAfterLoginOnlyOurOwnPages(t *testing.T) {
	for next, want := range map[string]string{
		"/issues?status=resolved": "/issues?status=resolved", "/issues/12": "/issues/12", "": "/", "issues": "/", "/?view=issues&issue=7": "/?view=issues&issue=7",
		"https://evil.example": "/", "//evil.example": "/", `/\evil.example`: "/", `\\evil.example`: "/",
		"/\t/evil.example": "/", "javascript:alert(1)": "/", "https:/issues": "/",
	} {
		if got := ownPath(next); got != want {
			t.Errorf("%q leads to %q", next, got)
		}
	}
	s := newSite(t)
	s.addUser()
	a := s.get("/issues?status=resolved")
	if got := a.Header.Get("Location"); got != "/login?next=%2Fissues%3Fstatus%3Dresolved" {
		t.Errorf("the login does not lead back: %q", got)
	}
	if a := s.get(a.Header.Get("Location")); !strings.Contains(a.text, `name="next" value="/issues?status=resolved"`) {
		t.Errorf("not in the form:\n%s", a.text)
	}
}

func TestErrorsHaveAPage(t *testing.T) {
	s := newSite(t)
	s.addUser()
	s.login()
	for _, path := range []string{"/nothing", "/issues?status=closed", "/issues?after=x", "/issues?after=1-", "/issues/1", "/connections/abc", "/connections/abc/remove", "/connections/add?kind=fax", "/requests?last=year", "/requests?by=name", "/requests/latest?only=good", "/requests/latest?after=x"} {
		if a := s.get(path); a.StatusCode != 404 || !strings.Contains(a.text, "Page not found") {
			t.Errorf("%s: %d", path, a.StatusCode)
		}
	}
	s.reader.Close()
	if a := s.get("/issues"); a.StatusCode != 500 || strings.Contains(a.text, "sql") {
		t.Errorf("without a database: %d\n%s", a.StatusCode, a.text)
	}
	s.wantLog("the dashboard cannot use the database", "sql: database is closed")
}

func TestAPageThatCannotBeMadeIsLogged(t *testing.T) {
	s := newSite(t)
	a := httptest.NewRecorder()
	s.show(a, http.StatusOK, visitor{}, view{Template: "issues.html", Data: "not what it needs"})
	if a.Code != 500 || strings.Contains(a.Body.String(), "<") {
		t.Errorf("got %d %s", a.Code, a.Body)
	}
	s.wantLog("cannot make a page", "page=issues.html")
}

// A handler that panics ends only its own request, and the log says where.
func TestAPanicIsLogged(t *testing.T) {
	s := newSite(t)
	s.settings.Address = "127.0.0.1:0"
	s.failed = nil // the login needs it
	s.addUser()
	ctx, stop := context.WithCancel(t.Context())
	done := make(chan struct{})
	go func() { s.Run(ctx); close(done) }()
	defer func() { stop(); <-done }()
	address := regexp.MustCompile(`url=(\S+)`)
	for end := time.Now().Add(10 * time.Second); !address.MatchString(s.log.String()); time.Sleep(time.Millisecond) {
		if time.Now().After(end) {
			t.Fatal("it does not start")
		}
	}
	url := address.FindStringSubmatch(s.log.String())[1]
	if answer, err := http.PostForm(url+"/login", nil); err == nil {
		answer.Body.Close()
		t.Errorf("got %d", answer.StatusCode)
	}
	s.wantLog("level=ERROR", "panic serving", "startSession")
	answer, err := http.Get(url + "/login")
	if err != nil {
		t.Fatal(err)
	}
	answer.Body.Close()
}

func TestTemplatesAreWhole(t *testing.T) {
	for name := range templates {
		if templates[name].Lookup("content") == nil && name != "layout.html" {
			t.Errorf("%s has no content", name)
		}
	}
	if len(templates) < 4 {
		t.Errorf("%d templates", len(templates))
	}
}

func TestPortTaken(t *testing.T) {
	server := httptest.NewServer(http.NotFoundHandler())
	defer server.Close()
	s := newSite(t)
	s.settings.Address = strings.TrimPrefix(server.URL, "http://")
	done := make(chan struct{})
	go func() { s.Run(context.Background()); close(done) }()
	select {
	case <-done:
	case <-time.After(10 * time.Second):
		t.Fatal("it waits")
	}
}

func TestQueriesUseAnIndex(t *testing.T) {
	s := newSite(t)
	for query, want := range map[string]string{
		selectUser:        "SEARCH state USING PRIMARY KEY (key=?)",
		selectHasUsers:    "SCAN CONSTANT ROW\nSCALAR SUBQUERY 1\nSEARCH state USING PRIMARY KEY (key>? AND key<?)",
		deleteSessionsOf:  "SEARCH state USING PRIMARY KEY (key>? AND key<?)",
		deleteOldSessions: "SEARCH state USING PRIMARY KEY (key>? AND key<?)",
	} {
		if got, err := db.QueryPlan(t.Context(), s.reader, query); err != nil || got != want {
			t.Errorf("%s\ngot  %q %v\nwant %q", query, got, err, want)
		}
	}
}

func TestText(t *testing.T) {
	now := time.Date(2027, 1, 1, 12, 0, 0, 0, time.UTC)
	for passed, want := range map[time.Duration]string{
		-time.Hour: "1 Jan 2027", -time.Second: "just now", 59 * time.Second: "just now", time.Minute: "1 min ago", 59 * time.Minute: "59 min ago",
		time.Hour: "1 hour ago", 2 * time.Hour: "2 hours ago", 25 * time.Hour: "1 day ago", 48 * time.Hour: "2 days ago", 31 * 24 * time.Hour: "1 Dec 2026",
	} {
		if got := ago(now, now.Add(-passed)); got != want {
			t.Errorf("%v: %q, want %q", passed, got, want)
		}
	}
	for n, want := range map[int64]string{0: "0", 999: "999", 1000: "1,000", 1234567: "1,234,567", -123456: "-123,456"} {
		if got := number(n); got != want {
			t.Errorf("got %s, want %s", got, want)
		}
	}
	for name, want := range map[string]parts{
		`App\Models\User`: {`App\Models\`, "User"}, "java.io.IOException": {"java.io.", "IOException"}, "TypeError": {"", "TypeError"}, "": {}, "a.": {"", "a."},
	} {
		if got := splitClass(name); got != want {
			t.Errorf("class %q: %+v", name, got)
		}
	}
	for name, want := range map[string]parts{"src/Cart.php:12": {"src/", "Cart.php:12"}, "Cart.php:12": {"", "Cart.php:12"}, "https://a.example/": {"", "https://a.example/"}} {
		if got := splitPlace(name); got != want {
			t.Errorf("place %q: %+v", name, got)
		}
	}
	if got := fmt.Sprint(exact(now)); got != "1 Jan 2027, 12:00:00 UTC" {
		t.Error(got)
	}
}
