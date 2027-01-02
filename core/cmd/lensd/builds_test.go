package main

import (
	"encoding/json/v2"
	"fmt"
	"log/slog"
	"net/http"
	"net/http/cookiejar"
	"net/http/httptest"
	"net/url"
	"os"
	"os/exec"
	"path"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
	"lensd/internal/issue"
	"lensd/internal/sourcemap"
)

// TestRealBuilds makes the application of testdata/builds with Vite, as Laravel does, and with esbuild, without a hash in
// the names. It opens them in real browsers and looks at the issues. It needs npm, and the browsers:
//
//	LENS_TEST_BROWSERS="chromium firefox" go test -count=1 -v -run TestRealBuilds ./cmd/lensd
func TestRealBuilds(t *testing.T) {
	browsers := strings.Fields(os.Getenv("LENS_TEST_BROWSERS"))
	if len(browsers) == 0 {
		t.Skip("only when LENS_TEST_BROWSERS is set")
	}
	first := shopFront{t.TempDir()}
	if err := os.CopyFS(first.folder, os.DirFS("testdata/builds")); err != nil {
		t.Fatal(err)
	}
	first.run(t, "npm", "ci", "--ignore-scripts", "--no-audit", "--no-fund")
	second := first.changed(t)
	for _, front := range []shopFront{first, second} {
		front.run(t, "npx", "vite", "build")
		front.run(t, "npx", "esbuild", "resources/js/app.js", "--bundle", "--minify", "--sourcemap", "--outdir=public/plain")
	}
	if one, two := first.entry(t, "build/assets/app-*.js"), second.entry(t, "build/assets/app-*.js"); one == two {
		t.Fatalf("both builds have %s, so they prove nothing", one)
	}

	t.Run("lookups", func(t *testing.T) { compareLookups(t, first) })
	for _, browser := range browsers {
		t.Run(filepath.Base(browser), func(t *testing.T) { twoBuilds(t, browser, first, second) })
	}
	t.Run("without a hash", func(t *testing.T) { withoutHash(t, browsers[0], first, second) })
}

// shopFront is the application at one moment.
type shopFront struct{ folder string }

func (f shopFront) public(name string) string { return filepath.Join(f.folder, "public", name) }

func (f shopFront) run(t *testing.T, program string, arguments ...string) string {
	t.Helper()
	command := exec.Command(program, arguments...)
	command.Dir = f.folder
	command.Stderr = t.Output()
	said, err := command.Output()
	if err != nil {
		t.Fatalf("%s %v: %v\n%s", program, arguments, err, said)
	}
	return string(said)
}

// changed is the application after somebody has worked on it: every line of an error is another one, and so are the names
// that the minifier gives.
func (f shopFront) changed(t *testing.T) shopFront {
	t.Helper()
	next := shopFront{t.TempDir()}
	for _, name := range []string{"resources", "package.json", "vite.config.js"} {
		if out, err := exec.Command("cp", "-r", filepath.Join(f.folder, name), next.folder).CombinedOutput(); err != nil {
			t.Fatalf("%v %s", err, out)
		}
	}
	if err := os.Symlink(filepath.Join(f.folder, "node_modules"), filepath.Join(next.folder, "node_modules")); err != nil {
		t.Fatal(err)
	}
	for _, name := range []string{"app.js", "checkout.ts", "money.js", "pages/stock.js"} {
		file := filepath.Join(next.folder, "resources/js", name)
		text, err := os.ReadFile(file)
		if err != nil {
			t.Fatal(err)
		}
		more := "// These lines\n// are new.\nexport function more(first, second) { return [first, second, window.location]; }\nwindow.more = more;\n\n"
		if err := os.WriteFile(file, []byte(more+string(text)), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	return next
}

// entry is the one script whose name fits, below public.
func (f shopFront) entry(t *testing.T, pattern string) string {
	t.Helper()
	found, err := filepath.Glob(f.public(pattern))
	if err != nil || len(found) != 1 {
		t.Fatalf("%s: %v %v", pattern, found, err)
	}
	name, err := filepath.Rel(f.public(""), found[0])
	if err != nil {
		t.Fatal(err)
	}
	return name
}

// Each error of the application: where it is in the first build, by what its message has. The second has 5 lines more.
var shopErrors = map[string]struct {
	file, function string
	line           int
	code           string
}{
	"takes no coupon": {"resources/js/checkout.ts", "applyCoupon", 23, "throw new RangeError('this order takes no coupon', { cause: code });"},
	"not an amount":   {"resources/js/money.js", "readTotal", 6, "throw new SyntaxError(`not an amount: ${text}`);"},
	"pay":             {"resources/js/checkout.ts", "pay", 12, "const first = order.lines![0];"}, // browsers have words of their own for these two
	"countStock":      {"resources/js/pages/stock.js", "countStock", 2, "return shelves.reduce((sum, shelf) => sum + shelf.items.length, 0);"},
}

const newLines = 5

// shopWith is a lensd for the application, with somebody who is logged in to its dashboard.
type shopWith struct {
	*lensd
	receiver, address string
	dashboard         *http.Client
	page              *httptest.Server
	mutex             sync.Mutex
	front             shopFront
	script, release   string
}

func openShop(t *testing.T) *shopWith {
	t.Helper()
	p := newPlace(t)
	s := &shopWith{}
	pages := http.NewServeMux()
	pages.HandleFunc("/", s.serve)
	s.page = httptest.NewServer(pages)
	t.Cleanup(s.page.Close)
	// Every response of the application says which trace it had, as the SDK for Laravel does with its message.
	pages.HandleFunc("/orders/{id}", func(w http.ResponseWriter, r *http.Request) {
		trace, _, _ := strings.Cut(r.Header.Get("sentry-trace"), "-")
		id := newID(9, int(time.Now().UnixNano()))
		if err := p.put(inboxFile, "\n"+strings.Replace(message(id), `"trace":"`+id+`"`, `"trace":"`+trace+`"`, 1)+"\n"); err != nil {
			t.Error(err)
		}
	})
	s.lensd = start(t, p, "-http-address", "127.0.0.1:0", "-http-keys", browserKey, "-http-origins", s.page.URL, "-web-address", "127.0.0.1:0")
	after := func(text string) string {
		s.waitForLog(t, text)
		_, rest, _ := strings.Cut(s.log.String(), text)
		return strings.Fields(rest)[0]
	}
	s.receiver, s.address = after(`over HTTP" address=`), after("msg=dashboard url=")
	if out, err := lensdUser(password+"\n", "-db", p.database, "jane@example.com"); err != nil {
		t.Fatalf("%v %s", err, out)
	}
	cookies, err := cookiejar.New(nil)
	if err != nil {
		t.Fatal(err)
	}
	s.dashboard = &http.Client{Jar: cookies}
	answer, err := s.dashboard.PostForm(s.address+"/login", url.Values{"email": {"jane@example.com"}, "password": {password}})
	read(t, answer, err)
	return s
}

// serve is the web server of the application: the page, and what the build has made.
func (s *shopWith) serve(w http.ResponseWriter, r *http.Request) {
	s.mutex.Lock()
	defer s.mutex.Unlock()
	if r.URL.Path != "/shop" {
		http.ServeFile(w, r, s.front.public(path.Clean(r.URL.Path)))
		return
	}
	fmt.Fprintf(w, `<!doctype html><title>Shop</title><button id="pay">Pay</button>
		<script>window.shop = {dsn: "http://%s@%s/1", api: location.origin%s}</script><script type="module" src="/%s"></script>`, browserKey, s.receiver, s.release, s.script)
}

// visit opens the page in a browser, and waits for the 4 errors that come then, and the request.
func (s *shopWith) visit(t *testing.T, browser string, front shopFront, script, release string) {
	t.Helper()
	s.mutex.Lock()
	s.front, s.script, s.release = front, script, ""
	if release != "" {
		s.release = fmt.Sprintf(", release: %q", release)
	}
	s.mutex.Unlock()
	before, err := s.status()
	if err != nil {
		t.Fatal(err)
	}
	t.Run("visit", func(t *testing.T) { // the browser ends with it
		open(t, browser, s.page.URL+"/shop")
		s.waitFor(t, status{Stored: before.Stored + 5})
	})
}

func (s *shopWith) issuesOfBrowsers(t *testing.T) []issue.Issue {
	t.Helper()
	store, err := db.Open(s.place.database)
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	list, err := issue.New(store, nil).List(t.Context(), issue.Open, issue.Position{}, 100)
	if err != nil {
		t.Fatal(err)
	}
	var found []issue.Issue
	for _, one := range list {
		if one.Class != "RuntimeException" { // of the request
			found = append(found, one)
		}
	}
	return found
}

// pageOf is what the page of an issue has about its newest error, a line for each thing.
func (s *shopWith) pageOf(t *testing.T, one issue.Issue) string {
	t.Helper()
	answer, err := s.dashboard.Get(fmt.Sprintf("%s/api/issues/%d", s.address, one.ID))
	var got struct {
		Sample struct {
			Frames []struct {
				File, Symbol string
				Line         int
			}
			Code map[string]string `json:"line_preview"`
			Hint string            `json:"frames_hint"`
		}
		Related struct {
			Links []struct {
				While    string
				IsBehind bool `json:"is_behind"`
			}
		}
	}
	if err := json.Unmarshal([]byte(read(t, answer, err)), &got, json.MatchCaseInsensitiveNames(true)); err != nil {
		t.Fatal(err)
	}
	var page strings.Builder
	for _, f := range got.Sample.Frames {
		fmt.Fprintf(&page, "%s %s:%d\n", f.Symbol, f.File, f.Line)
	}
	for number, line := range got.Sample.Code {
		fmt.Fprintf(&page, "%s %s\n", number, strings.TrimSpace(line))
	}
	for _, link := range got.Related.Links {
		if link.IsBehind {
			fmt.Fprintf(&page, "On the server: %s\n", link.While)
		}
	}
	return page.String() + got.Sample.Hint
}

// checkIssues wants one issue for each error, with the place of the newest build.
func (s *shopWith) checkIssues(t *testing.T, times int64, moved int) {
	t.Helper()
	list := s.issuesOfBrowsers(t)
	if len(list) != len(shopErrors) {
		t.Errorf("%d issues, want %d", len(list), len(shopErrors))
	}
	for _, one := range list {
		found := false
		for key, want := range shopErrors {
			place := fmt.Sprintf("%s:%d", want.file, want.line+moved)
			if one.Place != place || !strings.Contains(one.Message, key) && want.function != key {
				continue
			}
			found = true
			page := s.pageOf(t, one)
			for _, text := range []string{want.function + " " + place + "\n", fmt.Sprintf("%d %s", want.line+moved, want.code), "On the server: GET /orders/{id}"} {
				if !strings.Contains(page, text) {
					t.Errorf("%s: no %q in\n%s", place, text, page)
				}
			}
			if strings.Contains(page, "source map") {
				t.Errorf("%s: the page speaks of source maps:\n%s", place, page)
			}
		}
		if !found || one.Count != times {
			t.Errorf("%s: %s at %s, %d times, want %d", one.Class, one.Message, one.Place, one.Count, times)
		}
	}
}

func twoBuilds(t *testing.T, browser string, first, second shopFront) {
	s := openShop(t)
	for i, front := range []shopFront{first, second} {
		build := shopFront{t.TempDir()} // each browser deletes the maps of its own copy
		if err := os.CopyFS(build.public("build"), os.DirFS(front.public("build"))); err != nil {
			t.Fatal(err)
		}
		out := lensdMaps(t, s.place, "-delete", build.public("build"))
		if !strings.Contains(out, "Took the maps of 2 scripts") || !strings.Contains(out, "Deleted 2 .map files") || strings.Contains(out, "No map") || strings.Contains(out, "can be the same") {
			t.Errorf("it said: %s", out)
		}
		s.visit(t, browser, build, build.entry(t, "build/assets/app-*.js"), "")
		s.checkIssues(t, int64(i+1), i*newLines)
	}
	if strings.Contains(s.log.String(), "level=ERROR") {
		t.Error(s.log)
	}
}

// Both builds have a script app.js. Only the release tells them apart.
func withoutHash(t *testing.T, browser string, first, second shopFront) {
	s := openShop(t)
	out := lensdMaps(t, s.place, "-release", "one", first.public("plain"))
	if !strings.Contains(out, "can be the same in the next build") || !strings.Contains(out, "app.js") {
		t.Errorf("it said: %s", out)
	}
	lensdMaps(t, s.place, "-release", "two", second.public("plain"))

	// Somebody still has the page of the first build open.
	s.visit(t, browser, first, "plain/app.js", "one")
	s.checkIssues(t, 1, 0)
	s.visit(t, browser, second, "plain/app.js", "two")
	s.checkIssues(t, 2, newLines)

	// Nobody knows which build this is, so no line is shown.
	s.visit(t, browser, first, "plain/app.js", "")
	minified := 0
	for _, one := range s.issuesOfBrowsers(t) {
		if one.Count != 1 {
			continue
		}
		minified++
		if page := s.pageOf(t, one); !strings.Contains(one.Place, "/plain/app.js:") || !strings.Contains(page, "cannot be sure that its source map for this name is from the same build") {
			t.Errorf("%s:\n%s", one.Place, page)
		}
	}
	if minified != len(shopErrors) {
		t.Errorf("%d minified issues", minified)
	}
}

// compareLookups asks for thousands of places, and compares with what another decoder and another parser say.
func compareLookups(t *testing.T, front shopFront) {
	type place struct {
		Line, Column int
		Source       string
		ToLine       int `json:"toLine"`
		ToColumn     int `json:"toColumn"`
		InBody       bool
		Name         string
	}
	maps := filepath.Join(t.TempDir(), "maps")
	s := sourcemap.Settings{Release: "one", Keep: time.Hour, MaxSize: 1 << 30}
	if _, err := sourcemap.Take(maps, []string{front.public("build"), front.public("plain")}, s); err != nil {
		t.Fatal(err)
	}
	known := sourcemap.New(maps, slog.New(slog.NewTextHandler(t.Output(), nil)))
	for _, script := range []string{front.entry(t, "build/assets/app-*.js"), front.entry(t, "build/assets/stock-*.js"), "plain/app.js"} {
		var want []place
		if err := json.Unmarshal([]byte(front.run(t, "node", "expect.mjs", front.public(script), "5000")), &want, json.MatchCaseInsensitiveNames(true)); err != nil {
			t.Fatal(err)
		}
		e := event.Event{App: event.App{Release: "one"}, Errors: []event.Error{{}}}
		for _, w := range want {
			e.Errors[0].Frames = append(e.Errors[0].Frames, event.Frame{File: "https://shop.example.com/" + script, Line: w.Line + 1, Column: w.Column + 1, OwnHost: true})
		}
		known.Apply(&e)
		fromSource, named, wrong := 0, 0, 0
		for i, got := range e.Errors[0].Frames {
			w := want[i]
			if w.Source == "" {
				if got.NoMap != event.MapHasNoPlace {
					wrong++
					t.Errorf("%s:%d:%d: got %+v, want nothing", script, w.Line, w.Column, got)
				}
				continue
			}
			fromSource++
			if w.Name != "" {
				named++
			}
			source := strings.TrimLeft(w.Source, "./")
			if got.NoMap != "" || got.File != source || got.Line != w.ToLine || got.Column != w.ToColumn+1 || w.InBody && got.Function != w.Name {
				if wrong++; wrong < 10 {
					t.Errorf("%s:%d:%d: got %+v, want %+v", script, w.Line, w.Column, got, w)
				}
			}
		}
		t.Logf("%s: %d places, %d from a source, %d in a function with a name, %d wrong", script, len(want), fromSource, named, wrong)
		if fromSource == 0 || named == 0 {
			t.Error("this proves nothing")
		}
	}
}
