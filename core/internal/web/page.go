package web

import (
	"bytes"
	"crypto/sha256"
	"embed"
	"encoding/hex"
	"errors"
	"fmt"
	"html/template"
	"io"
	"io/fs"
	"net/http"
	"net/url"
	"path"
	"slices"
	"strconv"
	"time"

	"lensd/internal/alert"
	"lensd/internal/issue"
	"lensd/internal/trace"
)

//go:embed assets templates
var files embed.FS

// shared has what every page can use: the layout around it, and the parts that several pages have.
var shared = []string{"templates/layout.html", "templates/parts.html"}

// templates has each page by its file's name, with the shared ones.
var templates = parseTemplates()

func parseTemplates() map[string]*template.Template {
	pages := map[string]*template.Template{}
	names, err := fs.Glob(files, "templates/*.html")
	if err != nil {
		panic(err) // only for a wrong pattern
	}
	for _, name := range names {
		if slices.Contains(shared, name) {
			continue
		}
		pages[path.Base(name)] = template.Must(template.New("layout.html").Funcs(template.FuncMap{
			"ago":   func(t time.Time) string { return ago(time.Now(), t) },
			"exact": exact, "iso": iso, "clock": clock, "number": number, "count": count, "took": took, "class": splitClass, "place": splitPlace,
			"sentence": sentence, "size": size, "code": codeLines,
		}).ParseFS(files, append(slices.Clone(shared), name)...))
	}
	return pages
}

// assetsVersion changes with any asset. It is in their addresses, so that a browser can keep each file for good.
var assetsVersion = hashAssets()

func hashAssets() string {
	hash := sha256.New()
	addFiles(hash, files, "assets")
	addFiles(hash, appFiles, "app")
	return hex.EncodeToString(hash.Sum(nil))[:12]
}

func addFiles(hash io.Writer, from embed.FS, folder string) {
	err := fs.WalkDir(from, folder, func(name string, entry fs.DirEntry, err error) error {
		if err != nil || entry.IsDir() {
			return err
		}
		data, err := from.ReadFile(name)
		if err == nil {
			_, err = hash.Write(data)
		}
		return err
	})
	if err != nil {
		panic(err) // not possible with files that are in the program
	}
}

func serveAsset(rw http.ResponseWriter, r *http.Request) {
	serveFile(rw, r, files, "assets/"+r.PathValue("file"))
}

func serveFile(rw http.ResponseWriter, r *http.Request, from fs.FS, name string) {
	if r.URL.Query().Get("v") == assetsVersion {
		rw.Header().Set("Cache-Control", "public, max-age=31536000, immutable")
	}
	http.ServeFileFS(rw, r, from, name)
}

// view is what a handler wants to show.
type view struct {
	Template string // a file in templates
	Title    string
	Section  string // the address of its entry in the menu
	Search   string // what the search box has
	Data     any    // what the template gets as .Data
}

// frame is what the layout gets.
type frame struct {
	view
	visitor
	Version string // of the assets
}

// visitor is who looks at a page, and where its two menus lead. It is empty when nobody is logged in.
type visitor struct {
	User              string
	Screens, Settings []option
}

var errNoPage = errors.New("no such page")

// page makes a handler that shows something.
func (w *Web) page(show func(*http.Request) (view, error)) http.HandlerFunc {
	return w.forUser(func(rw http.ResponseWriter, r *http.Request, who visitor) error {
		v, err := show(r)
		if err == nil {
			w.show(rw, http.StatusOK, who, v)
		}
		return err
	})
}

// change makes a handler that changes something, and then sends the browser to a page of ours.
func (w *Web) change(do func(*http.Request) (to string, err error)) http.HandlerFunc {
	return w.forUser(func(rw http.ResponseWriter, r *http.Request, _ visitor) error {
		to, err := do(r)
		if err == nil {
			http.Redirect(rw, r, to, http.StatusSeeOther)
		}
		return err
	})
}

// forUser lets only somebody who is logged in pass, and gives the time limit for the queries. Everybody else is sent
// to the login, which leads back.
func (w *Web) forUser(answer func(rw http.ResponseWriter, r *http.Request, who visitor) error) http.HandlerFunc {
	return func(rw http.ResponseWriter, r *http.Request) {
		session := sessionOf(r)
		if wait := w.loaded.Look(session, time.Now()); wait > 0 {
			tooManyPages(rw, wait)
			return
		}
		ctx, cancel := limited(r)
		defer cancel()
		user, err := w.userOf(ctx, r)
		if err != nil {
			w.fail(rw, visitor{}, err)
			return
		}
		if user == "" {
			to := "/login"
			if r.Method == http.MethodGet && r.URL.RequestURI() != "/" {
				to += "?next=" + url.QueryEscape(r.URL.RequestURI())
			}
			http.Redirect(rw, r, to, http.StatusSeeOther)
			return
		}
		w.loaded.Take(session, time.Now()) // only here, so that made-up sessions fill no memory
		who := visitor{User: user, Screens: screens, Settings: settingsPages}
		if err = answer(rw, r.WithContext(ctx), who); err != nil {
			w.fail(rw, who, err)
		}
	}
}

// tooManyPages is plain text, because this answer must cost next to nothing.
func tooManyPages(rw http.ResponseWriter, wait time.Duration) {
	seconds := int(wait/time.Second) + 1
	rw.Header().Set("Retry-After", strconv.Itoa(seconds))
	http.Error(rw, fmt.Sprintf("Too many pages in one minute. Try again in %d seconds.", seconds), http.StatusTooManyRequests)
}

// refuseForm answers a form that came from another site, or that looks so.
func (w *Web) refuseForm(rw http.ResponseWriter, _ *http.Request) {
	w.show(rw, http.StatusForbidden, visitor{}, view{Template: "error.html", Title: "This form came from another address",
		Data: "Open Lens at its own address and try again there. A proxy in front of it must pass on the Host header."})
}

// show makes the whole page before it sends any of it, so that an error can still have its own.
func (w *Web) show(rw http.ResponseWriter, status int, who visitor, v view) {
	var page bytes.Buffer
	if err := templates[v.Template].Execute(&page, frame{v, who, assetsVersion}); err != nil {
		w.log.Error("cannot make a page", "page", v.Template, "error", err)
		http.Error(rw, "Lens cannot make this page. Its log says why.", http.StatusInternalServerError)
		return
	}
	rw.Header().Set("Content-Type", "text/html; charset=utf-8")
	rw.WriteHeader(status)
	_, _ = page.WriteTo(rw) // fails only when the reader has left
}

// fail shows an error. What went wrong inside is for the log only.
func (w *Web) fail(rw http.ResponseWriter, who visitor, err error) {
	if errors.Is(err, trace.ErrNotFound) {
		w.show(rw, http.StatusNotFound, who, view{Template: "error.html", Title: "Not here any more",
			Data: "Requests, jobs, commands and cron runs are deleted because of their age, or to keep the database small. Their issues and the numbers of each hour stay."})
		return
	}
	if errors.Is(err, errNoPage) || errors.Is(err, issue.ErrNotFound) || errors.Is(err, alert.ErrNoConnection) {
		w.show(rw, http.StatusNotFound, who, view{Template: "error.html", Title: "Page not found",
			Data: "Nothing is at this address. It can have been deleted, or the address is not complete."})
		return
	}
	w.log.Error("the dashboard cannot use the database", "error", err)
	w.show(rw, http.StatusInternalServerError, who, view{Template: "error.html", Title: "The database did not answer",
		Data: "Try again in a moment. If this stays, the log of lensd says why."})
}
