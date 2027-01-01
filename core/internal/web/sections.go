package web

import (
	"context"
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

// menu has the issues, the requests, the connections, the backup and AI always, and the other kinds when there is or was something of them.
func (w *Web) menu(ctx context.Context) ([]option, error) {
	entries := []option{{Title: "Issues", Address: issuesPath}}
	for _, s := range sections {
		some := s.Kind == event.Request
		if !some {
			var err error
			if _, some, err = w.metrics.First(ctx, string(s.Kind)); err != nil {
				return nil, err
			}
		}
		if !some { // runs that were skipped have no numbers
			var err error
			if _, some, err = w.traces.Oldest(ctx, s.Kind); err != nil {
				return nil, err
			}
		}
		if some {
			entries = append(entries, option{Title: s.Title, Address: s.Path})
		}
	}
	return append(entries, option{Title: "Connections", Address: connectionsPath}, option{Title: "Backup", Address: backupPath}, option{Title: "AI", Address: aiPath}), nil
}
