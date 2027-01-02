package web

import (
	"embed"
	"encoding/json/v2"
	"errors"
	"html/template"
	"net/http"
	"strconv"
	"strings"
	"time"

	"lensd/internal/issue"
	"lensd/internal/trace"
)

// The page with the screens. It is one document with its own script, which asks for the numbers under apiPath. Its files
// are in app; the other pages, such as the login and the connections, are made here from templates.

//go:embed app
var appFiles embed.FS

var appPage = template.Must(template.ParseFS(appFiles, "app/page.html"))

const apiPath = "/api"

// appPolicy is withHeaders' policy with what the page's library needs: it makes functions of the expressions in the
// page, and sets styles on elements. A script inside the page, or one from elsewhere, still does not run.
const appPolicy = "default-src 'none'; connect-src 'self'; font-src 'self'; img-src 'self' data:; script-src 'self' 'unsafe-eval'; " +
	"style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'"

func (w *Web) addApp(routes *http.ServeMux) {
	routes.HandleFunc("GET /{$}", w.forUser(w.showApp))
	routes.HandleFunc("GET /app/{file}", serveApp)
	w.addIssueAnswers(routes)
	w.addActions(routes)
	w.addPerformanceAnswers(routes)
	w.addReportAnswers(routes)
	w.addEntryAnswers(routes)
	routes.HandleFunc(apiPath+"/", w.answer(func(*http.Request, visitor) (any, error) { return nil, errNoPage }))
}

func (w *Web) showApp(rw http.ResponseWriter, _ *http.Request, who visitor) error {
	rw.Header().Set("Content-Security-Policy", appPolicy)
	rw.Header().Set("Content-Type", "text/html; charset=utf-8")
	return appPage.Execute(rw, struct{ Version, User string }{assetsVersion, who.User})
}

func serveApp(rw http.ResponseWriter, r *http.Request) {
	serveFile(rw, r, appFiles, "app/"+r.PathValue("file"))
}

// wrong is what somebody sent that cannot be done. They read it.
type wrong string

func (w wrong) Error() string { return string(w) }

// answer makes a handler that answers the page's script with JSON. Who is not logged in gets no page to log in: the
// script loads its own again, which leads there.
func (w *Web) answer(make func(*http.Request, visitor) (any, error)) http.HandlerFunc {
	return func(rw http.ResponseWriter, r *http.Request) {
		say := func(status int, what any) {
			data, err := json.Marshal(what, json.FormatNilMapAsNull(true), json.Deterministic(true))
			if err != nil {
				w.log.Error("cannot write an answer", "path", r.URL.Path, "error", err)
				http.Error(rw, `{"error":"Lens cannot make this answer. Its log says why."}`, http.StatusInternalServerError)
				return
			}
			rw.Header().Set("Content-Type", "application/json")
			rw.WriteHeader(status)
			_, _ = rw.Write(data)
		}
		fail := func(status int, text string) { say(status, map[string]string{"error": text}) }

		session := sessionOf(r)
		if wait := w.loaded.Look(session, time.Now()); wait > 0 {
			tooManyPages(rw, wait)
			return
		}
		ctx, cancel := limited(r)
		defer cancel()
		user, err := w.userOf(ctx, r)
		if err == nil && user == "" {
			fail(http.StatusUnauthorized, "Log in first.")
			return
		}
		w.loaded.Take(session, time.Now())
		var what any
		if err == nil {
			what, err = make(r.WithContext(ctx), visitor{User: user})
		}
		var said wrong
		switch {
		case err == nil:
			say(http.StatusOK, what)
		case errors.As(err, &said):
			fail(http.StatusUnprocessableEntity, string(said))
		case errors.Is(err, errNoPage), errors.Is(err, issue.ErrNotFound), errors.Is(err, trace.ErrNotFound):
			fail(http.StatusNotFound, "Not here, or not any more.")
		default:
			w.log.Error("the dashboard cannot use the database", "path", r.URL.Path, "error", err)
			fail(http.StatusInternalServerError, "The database did not answer. Try again in a moment.")
		}
	}
}

// wholeOf reads a number from the address. What is missing or no number is the usual one.
func wholeOf(r *http.Request, name string, usual, least, most int) int {
	n, err := strconv.Atoi(r.URL.Query().Get(name))
	if err != nil {
		n = usual
	}
	return min(max(n, least), most)
}

// isoTime is nil for no time, which the page shows as a dash.
func isoTime(t time.Time) *string {
	if t.IsZero() {
		return nil
	}
	text := t.UTC().Format(time.RFC3339)
	return &text
}

// orNil is null in the answer when there is nothing.
func orNil[T comparable](value T) *T {
	if value == *new(T) {
		return nil
	}
	return &value
}

// messageOf leaves out what the name of something slow says already.
func messageOf(i issue.Issue) string {
	name := issue.NameOf(i.Class)
	if name == "" {
		return i.Message
	}
	if text, ok := strings.CutPrefix(i.Message, name+" ("); ok { // such as: Slow query (1420 ms): select
		return strings.Replace(text, "): ", ": ", 1)
	}
	return strings.TrimPrefix(i.Message, name+": ")
}

// shortClass leaves log.error and the like as they are.
func shortClass(class string) string {
	if name := issue.NameOf(class); name != "" {
		return name
	}
	if issue.IsOwnClass(class) {
		return class
	}
	return class[strings.LastIndexAny(class, `\.`)+1:]
}
