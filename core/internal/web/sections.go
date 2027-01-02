package web

import (
	"net/http"
	"net/url"

	"lensd/internal/event"
)

const issuesPath = "/issues"

// section is the pages of one kind of work: its names with their numbers, the latest ones, and the page of each.
// Another kind needs only its line in sections.
type section struct {
	Kind   event.Kind
	Path   string
	Title  string
	Name   string  // what its numbers are counted by
	Names  string  // the switch to those
	FromMs float64 // that long is slow
}

var sections = []section{
	{event.Request, "/requests", "Requests", "Route", "Routes", 1000},
	{event.Job, "/jobs", "Jobs", "Job", "By job", 10_000},
	{event.Command, "/commands", "Commands", "Command", "By command", 30_000},
	{event.Cron, "/cron", "Cron", "Cron run", "By name", 30_000},
}

// One is what one is called, and with an s what several are.
func (s section) One() string { return nameOf(s.Kind) }

func (w *Web) addSections(routes *http.ServeMux) {
	for _, s := range sections {
		routes.HandleFunc("GET "+s.Path, w.page(func(r *http.Request) (view, error) { return w.listNames(r, s) }))
		routes.HandleFunc("GET "+s.Path+"/latest", w.page(func(r *http.Request) (view, error) { return w.listLatest(r, s) }))
		routes.HandleFunc("GET "+s.Path+"/{id}", w.page(func(r *http.Request) (view, error) { return w.showWork(r, s) }))
	}
}

// pageOf is the address of one piece of work, or nothing for a kind without pages.
func pageOf(e event.Event) string {
	for _, s := range sections {
		if s.Kind == e.Kind {
			return s.Path + "/" + url.PathEscape(e.ID)
		}
	}
	return ""
}

// option is a link that changes what a page shows, or leads to another page.
type option struct {
	Title, Address string
	Current        bool
}

// screens are the tabs of the page in app, which the settings show too.
var screens = []option{
	{Title: "Overview", Address: "/?view=overview"}, {Title: "Issues", Address: "/?view=issues"}, {Title: "Explore", Address: "/?view=explore"},
	{Title: "Releases", Address: "/?view=releases"}, {Title: "Performance", Address: "/?view=performance"}, {Title: "Jobs", Address: "/?view=jobs"},
	{Title: "HTTP", Address: "/?view=http"}, {Title: "Queries", Address: "/?view=queries"}, {Title: "Alerts", Address: "/?view=alerts"},
}

var settingsPages = []option{{Title: "Connections", Address: connectionsPath}, {Title: "Backup", Address: backupPath}, {Title: "AI", Address: aiPath}}
