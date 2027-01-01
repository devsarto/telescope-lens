package web

import (
	"bytes"
	"crypto/sha256"
	"embed"
	"encoding/hex"
	"errors"
	"fmt"
	"html/template"
	"io/fs"
	"net/http"
	"net/url"
	"path"
	"strconv"
	"time"

	"lensd/internal/issue"
)

//go:embed assets templates
var files embed.FS

// templates has each page by its file's name, with the layout around it.
var templates = parseTemplates()

func parseTemplates() map[string]*template.Template {
	pages := map[string]*template.Template{}
	names, err := fs.Glob(files, "templates/*.html")
	if err != nil {
		panic(err) // only for a wrong pattern
	}
	for _, name := range names {
		pages[path.Base(name)] = template.Must(template.New("layout.html").Funcs(template.FuncMap{
			"ago":   func(t time.Time) string { return ago(time.Now(), t) },
			"exact": exact, "iso": iso, "number": number, "took": took, "class": splitClass, "place": splitPlace,
		}).ParseFS(files, "templates/layout.html", name))
	}
	return pages
}

// assetsVersion changes with any asset. It is in their addresses, so that a browser can keep each file for good.
var assetsVersion = hashAssets()

func hashAssets() string {
	hash := sha256.New()
	err := fs.WalkDir(files, "assets", func(name string, entry fs.DirEntry, err error) error {
		if err != nil || entry.IsDir() {
			return err
		}
		data, err := files.ReadFile(name)
		hash.Write(data)
		return err
	})
	if err != nil {
		panic(err) // not possible with files that are in the program
	}
	return hex.EncodeToString(hash.Sum(nil))[:12]
}

func serveAsset(rw http.ResponseWriter, r *http.Request) {
	if r.URL.Query().Get("v") == assetsVersion {
		rw.Header().Set("Cache-Control", "public, max-age=31536000, immutable")
	}
	http.ServeFileFS(rw, r, files, "assets/"+r.PathValue("file"))
}

// view is what a handler wants to show.
type view struct {
	Template string // a file in templates
	Title    string
	Section  string // the entry of the menu it belongs to
	Data     any    // what the template gets as .Data
}

// frame is what the layout gets.
type frame struct {
	view
	User    string // empty: nobody is logged in
	Version string // of the assets
}

var errNoPage = errors.New("no such page")

// page makes a handler that shows something.
func (w *Web) page(show func(*http.Request) (view, error)) http.HandlerFunc {
	return w.forUser(func(rw http.ResponseWriter, r *http.Request, user string) error {
		v, err := show(r)
		if err == nil {
			w.show(rw, http.StatusOK, user, v)
		}
		return err
	})
}

// change makes a handler that changes something, and then sends the browser to a page of ours.
func (w *Web) change(do func(*http.Request) (to string, err error)) http.HandlerFunc {
	return w.forUser(func(rw http.ResponseWriter, r *http.Request, _ string) error {
		to, err := do(r)
		if err == nil {
			http.Redirect(rw, r, to, http.StatusSeeOther)
		}
		return err
	})
}

// forUser lets only somebody who is logged in pass, and gives the time limit for the queries. Everybody else is sent
// to the login, which leads back.
func (w *Web) forUser(answer func(rw http.ResponseWriter, r *http.Request, user string) error) http.HandlerFunc {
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
			w.fail(rw, "", err)
			return
		}
		if user == "" {
			to := "/login"
			if r.Method == http.MethodGet && r.URL.RequestURI() != "/issues" {
				to += "?next=" + url.QueryEscape(r.URL.RequestURI())
			}
			http.Redirect(rw, r, to, http.StatusSeeOther)
			return
		}
		w.loaded.Take(session, time.Now()) // only here, so that made-up sessions fill no memory
		if err := answer(rw, r.WithContext(ctx), user); err != nil {
			w.fail(rw, user, err)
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
	w.show(rw, http.StatusForbidden, "", view{Template: "error.html", Title: "This form came from another address",
		Data: "Open Lens at its own address and try again there. A proxy in front of it must pass on the Host header."})
}

// show makes the whole page before it sends any of it, so that an error can still have its own.
func (w *Web) show(rw http.ResponseWriter, status int, user string, v view) {
	var page bytes.Buffer
	if err := templates[v.Template].Execute(&page, frame{v, user, assetsVersion}); err != nil {
		w.log.Error("cannot make a page", "page", v.Template, "error", err)
		http.Error(rw, "Lens cannot make this page. Its log says why.", http.StatusInternalServerError)
		return
	}
	rw.Header().Set("Content-Type", "text/html; charset=utf-8")
	rw.WriteHeader(status)
	_, _ = page.WriteTo(rw) // fails only when the reader has left
}

// fail shows an error. What went wrong inside is for the log only.
func (w *Web) fail(rw http.ResponseWriter, user string, err error) {
	if errors.Is(err, errNoPage) || errors.Is(err, issue.ErrNotFound) {
		w.show(rw, http.StatusNotFound, user, view{Template: "error.html", Title: "Page not found",
			Data: "Nothing is at this address. It can have been deleted, or the address is not complete."})
		return
	}
	w.log.Error("the dashboard cannot use the database", "error", err)
	w.show(rw, http.StatusInternalServerError, user, view{Template: "error.html", Title: "The database did not answer",
		Data: "Try again in a moment. If this stays, the log of lensd says why."})
}
