package web

import (
	"net/http"
	"net/url"
)

// addOldAddresses leads from the pages that an early 2.0 had to those with the same content.
func (w *Web) addOldAddresses(routes *http.ServeMux) {
	lead := func(from string, to func(r *http.Request) (url.Values, error)) {
		routes.HandleFunc("GET "+from, w.forUser(func(rw http.ResponseWriter, r *http.Request, _ visitor) error {
			query, err := to(r)
			if err == nil {
				http.Redirect(rw, r, "/?"+query.Encode(), http.StatusSeeOther)
			}
			return err
		}))
	}
	lead("/issues", func(*http.Request) (url.Values, error) { return url.Values{"view": {"issues"}}, nil })
	lead("/issues/{id}", func(r *http.Request) (url.Values, error) {
		_, err := issueID(r)
		return url.Values{"view": {"issues"}, "issue": {r.PathValue("id")}}, err
	})
	lead(cronPath, func(*http.Request) (url.Values, error) { return url.Values{"view": {"performance"}}, nil })
	for path, kind := range map[string]string{"/requests": "request", "/jobs": "job", "/commands": "command", cronPath: "schedule"} {
		list := func(*http.Request) (url.Values, error) {
			return url.Values{"view": {"explore"}, "type": {kind}}, nil
		}
		if path != cronPath {
			lead(path, list)
		}
		lead(path+"/latest", list)
		lead(path+"/{id}", func(r *http.Request) (url.Values, error) {
			return url.Values{"view": {"explore"}, "batch_id": {r.PathValue("id")}}, nil
		})
	}
}

// The scheduled tasks are on the page Performance, where alerts about them lead to.
const cronPath = "/cron"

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
