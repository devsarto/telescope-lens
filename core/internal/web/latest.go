package web

import (
	"context"
	"net/http"
	"net/url"
	"strings"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
	"lensd/internal/metric"
	"lensd/internal/trace"
)

const latestOnPage = 50

// The words in the address for what a list is limited to.
const (
	onlyFailed = "failed"
	onlySlow   = "slow"
)

// latestPage is a list of the newest pieces of work of one kind.
type latestPage struct {
	Section section
	Views   []option
	Filters []option
	Name    string // only of this one, or nothing
	AnyName string // the address without the name
	Text    string // only with these words, or nothing
	AnyText string // the address without them
	Days    []day
	Found   trace.Found
	From    time.Time // where this page begins; the zero time is the newest
	Newest  string    // the address of the first page
	Older   string    // and of the next one; empty on the last
	Oldest  time.Time // that is kept; the zero time when there is none
	// Where the hourly numbers have one, when a search found none:
	Hint        time.Time
	HintAddress string
	Inbox       string
}

// day has what began on one day, in the time zone of the server.
type day struct {
	Title string
	Rows  []latestRow
}

type latestRow struct {
	trace.Summary
	Address string
	Result  string // the status of a request, the outcome of others
	Failed  bool
	Refused bool // the status is 400 or more, but below 500
	Slow    bool
	InName  bool // the path is the one in the name: a phone leaves it out
}

// latest is the address of the list. Each of the three can be empty.
func (s section) latest(name, only, after string) string {
	values := url.Values{}
	for key, value := range map[string]string{"name": name, "only": only, "after": after} {
		if value != "" {
			values.Set(key, value)
		}
	}
	if len(values) == 0 {
		return s.Path + "/latest"
	}
	return s.Path + "/latest?" + values.Encode()
}

// listLatest is such as /requests/latest?name=GET /orders/{id}&only=failed&after=<time>-<id>&q=<text>.
func (w *Web) listLatest(r *http.Request, s section) (view, error) {
	name, only := r.FormValue("name"), r.FormValue("only")
	at, id, err := readPosition(r.FormValue("after"))
	if err != nil || only != "" && only != onlyFailed && only != onlySlow {
		return view{}, errNoPage
	}
	text, _ := searchText(r)
	address := func(name, only, after string) string { return withText(s.latest(name, only, after), text) }
	search := trace.Search{Kind: s.Kind, Name: name, Failed: only == onlyFailed, Words: db.NewWords(text), After: trace.Position{Time: at, ID: id}, Limit: latestOnPage, Within: w.latestTime}
	if only == onlySlow {
		search.FromMs = s.FromMs
	}
	p := latestPage{Section: s, Views: s.views(""), Name: name, AnyName: address("", only, ""), Text: text, AnyText: s.latest(name, only, ""), From: at, Newest: address(name, only, ""), Inbox: w.settings.Inbox,
		Filters: []option{
			{"All", address(name, "", ""), only == ""},
			{"Failed", address(name, onlyFailed, ""), only == onlyFailed},
			{"Slow, " + took(s.FromMs) + " or more", address(name, onlySlow, ""), only == onlySlow}}}

	if p.Found, err = w.traces.Newest(r.Context(), search); err != nil {
		return view{}, err
	}
	if p.Oldest, _, err = w.traces.Oldest(r.Context(), s.Kind); err != nil {
		return view{}, err
	}
	if older := p.Found.Older; older != (trace.Position{}) {
		p.Older = address(name, only, writePosition(older.Time, older.ID))
	}
	p.Days = byDay(p.Found.List, s)
	if p.Found.Cut && len(p.Found.List) == 0 && text == "" { // the numbers know nothing of a path or a user
		ctx, cancel := context.WithTimeout(r.Context(), w.hintTimeout)
		defer cancel()
		began, ended, ok, err := w.metrics.LastLike(ctx, string(s.Kind), metric.Like{Name: name, Failed: search.Failed, FromMs: search.FromMs}, p.Found.Older.Time)
		if err != nil && ctx.Err() == nil { // too late is no error: the page goes without the hint
			return view{}, err
		}
		if ok && ended.Before(p.Found.Older.Time) && ended.After(p.Oldest) {
			p.Hint, p.HintAddress = began, s.latest(name, only, writePosition(ended, 0))
		}
	}
	return view{Template: "latest.html", Title: "Latest " + s.One() + "s", Section: s.Path, Data: p}, nil
}

// byDay needs the newest first.
func byDay(list []trace.Summary, s section) []day {
	var days []day
	for _, one := range list {
		title := one.Time.Format("2 January 2006 (MST)")
		if len(days) == 0 || days[len(days)-1].Title != title {
			days = append(days, day{Title: title})
		}
		last := &days[len(days)-1]
		last.Rows = append(last.Rows, newLatestRow(one, s))
	}
	return days
}

func newLatestRow(one trace.Summary, s section) latestRow {
	e := event.Event{Kind: s.Kind, ID: one.MessageID, Outcome: one.Outcome, Status: one.Status}
	return latestRow{Summary: one, Address: pageOf(e), Result: outcome(e), Failed: one.Outcome == event.Failed, Refused: one.Status >= 400 && one.Status < 500,
		Slow: one.Ms >= s.FromMs, InName: isPathIn(one.Name, one.Path)}
}

// isPathIn is true for GET /login and /login: a route without values says it all.
func isPathIn(name, path string) bool {
	_, pattern, _ := strings.Cut(name, " ")
	return path == pattern
}

const maxSearchText = 500 // bytes: what is left of a longer text finds the same and some more

// searchText is what somebody typed in, or what the address has.
func searchText(r *http.Request) (text string, short bool) {
	text = strings.TrimSpace(strings.ToValidUTF8(r.FormValue("q"), "\uFFFD"))
	if len(text) <= maxSearchText {
		return text, false
	}
	return strings.ToValidUTF8(text[:maxSearchText], ""), true // never half a character
}

func withText(address, text string) string {
	if text == "" {
		return address
	}
	separator := "?"
	if strings.Contains(address, "?") {
		separator = "&"
	}
	return address + separator + "q=" + url.QueryEscape(text)
}
