package web

import (
	"context"
	"net/http"
	"net/url"
	"time"

	"lensd/internal/event"
	"lensd/internal/metric"
)

const namesOnPage = 200

// namesPage has the numbers of each name of a kind, such as the routes of the requests.
type namesPage struct {
	Section section
	Views   []option
	Ranges  []option
	Orders  []option
	Order   metric.Order
	Names   metric.Names
	Rows    []nameRow
	// Begins is when the first numbers are from, when that is later than the range. It is the zero time otherwise.
	Begins time.Time
	// RestIsLeftOut: some were counted together, and their row is after those on the page.
	RestIsLeftOut bool
	TooSlow       bool // there are no numbers, because adding them up took too long
	None          bool // there never was one
	CanSkip       bool // one can be due and not run
	Inbox         string
}

type nameRow struct {
	metric.Named
	Average float64
	Latest  string // the address of its latest ones; empty for what was counted together
}

var ranges = []struct {
	word, title string
	length      time.Duration
}{{"hour", "Last hour", time.Hour}, {"day", "24 hours", 24 * time.Hour}, {"week", "7 days", 7 * 24 * time.Hour}, {"month", "30 days", 30 * 24 * time.Hour}}

var orders = []struct {
	word, title string
	order       metric.Order
}{{"total", "Total time", metric.ByTotal}, {"count", "Times", metric.ByCount}, {"failed", "Failed", metric.ByFailed}, {"slowest", "Slowest", metric.BySlowest}}

// listNames is such as /requests?last=week&by=failed.
func (w *Web) listNames(r *http.Request, s section) (view, error) {
	last, by := r.FormValue("last"), r.FormValue("by")
	if last == "" {
		last = "day"
	}
	if by == "" {
		by = "total"
	}
	address := func(last, by string) string { return s.Path + "?" + url.Values{"last": {last}, "by": {by}}.Encode() }
	p := namesPage{Section: s, Views: s.views(s.Path), CanSkip: s.Kind == event.Job || s.Kind == event.Cron, Inbox: w.settings.Inbox}
	var length time.Duration
	for _, one := range ranges {
		p.Ranges = append(p.Ranges, option{one.title, address(one.word, by), one.word == last})
		if one.word == last {
			length = one.length
		}
	}
	for _, one := range orders {
		p.Orders = append(p.Orders, option{one.title, address(last, one.word), one.word == by})
		if one.word == by {
			p.Order = one.order
		}
	}
	if length == 0 || p.Order == "" {
		return view{}, errNoPage
	}

	// First of all: what comes after the names can be too late for the page's own time limit.
	first, some, err := w.metrics.First(r.Context(), string(s.Kind))
	if err != nil {
		return view{}, err
	}
	p.None = !some
	now := time.Now()
	ctx, cancel := context.WithTimeout(context.WithoutCancel(r.Context()), w.namesTimeout)
	defer cancel()
	p.Names, err = w.metrics.Names(ctx, string(s.Kind), now.Add(-length), now, p.Order, namesOnPage)
	if p.TooSlow = err != nil && ctx.Err() != nil; err != nil && !p.TooSlow {
		return view{}, err
	}
	if first.After(p.Names.From) {
		p.Begins = first
	}
	p.RestIsLeftOut = p.Names.Rest
	for _, one := range p.Names.List {
		row := nameRow{Named: one, Average: one.TotalMs / float64(max(1, one.Count))}
		if one.Name != metric.Rest {
			row.Latest = s.latest(one.Name, "", "")
		} else {
			p.RestIsLeftOut = false
		}
		p.Rows = append(p.Rows, row)
	}
	return view{Template: "names.html", Title: s.Title, Section: s.Path, Data: p}, nil
}

// views is the switch between the two lists of a section. current is the address of one of them.
func (s section) views(current string) []option {
	return []option{{s.Names, s.Path, current == s.Path}, {"Latest", s.latest("", "", ""), current != s.Path}}
}
