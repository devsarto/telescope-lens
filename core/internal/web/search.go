package web

import (
	"cmp"
	"context"
	"errors"
	"net/http"
	"net/url"
	"slices"
	"strings"
	"time"

	"lensd/internal/db"
	"lensd/internal/issue"
	"lensd/internal/metric"
	"lensd/internal/trace"
)

const (
	searchPath = "/search"
	// searchTime is for all that one search page looks for, and idTime for the part that looks for an id.
	searchTime = 700 * time.Millisecond
	idTime     = 200 * time.Millisecond

	maxSearchText = 500 // bytes: what is left of a longer text finds the same and some more
	foundAtMost   = 5   // of each group; its own page has all
)

// searchPage has what was found in groups. A group says itself how far it looked.
type searchPage struct {
	Text    string
	Short   bool // the text was too long, and only the beginning is looked for
	IDSlow  bool // looking for an id took too long
	SameID  []link
	MoreID  string // what of the same trace is not in the list
	Issues  foundIssues
	Names   []foundName
	Left    int         // names that are not in the list
	Counted []countedIn // where the hourly numbers were not all looked at
	Work    []foundWork
	Some    bool // at least one group has something
	Cut     bool // at least one group did not look at everything
}

type foundIssues struct {
	Found db.Looked[issue.Issue]
	Rows  []issueRow
	All   string // the address of all of them; empty when they are all here
	Older string // where to go on after a search that stopped
}

type foundName struct {
	Section section
	metric.Named
	Address string // of its latest ones
}

type countedIn struct {
	Section section
	From    time.Time
}

type foundWork struct {
	Section section
	Days    []day
	Found   trace.Found
	All     string // as in foundIssues
	Older   string
}

// search is /search?q=<text>. An id leads straight to what has it.
func (w *Web) search(rw http.ResponseWriter, r *http.Request, who visitor) error {
	turn := turns{end: time.Now().Add(w.searchTime), left: 2*len(sections) + 1}
	p := searchPage{}
	p.Text, p.Short = searchText(r)
	if isID(p.Text) {
		to, err := w.findID(r.Context(), &p)
		if err != nil {
			return err
		}
		if to != "" {
			http.Redirect(rw, r, to, http.StatusSeeOther)
			return nil
		}
	}
	if p.Text != "" && len(p.SameID) == 0 {
		if err := w.findText(r.Context(), &p, &turn); err != nil {
			return err
		}
	}
	title := "Search"
	if p.Text != "" {
		title = p.Text + " - Search"
	}
	w.show(rw, http.StatusOK, who, view{Template: "search.html", Title: title, Search: p.Text, Data: p})
	return nil
}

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

// isID is true for the id of a message and for that of a trace: they look the same.
func isID(text string) bool {
	return len(text) == 32 && strings.Trim(strings.ToLower(text), "0123456789abcdef") == ""
}

// findID returns the address when only one thing has the id, and otherwise puts them in the page.
func (w *Web) findID(ctx context.Context, p *searchPage) (to string, err error) {
	short, cancel := context.WithTimeout(ctx, w.idTime) // a page that stays open can have a trace of thousands
	defer cancel()
	p.SameID, p.MoreID, err = w.withID(short, strings.ToLower(p.Text))
	if err != nil && short.Err() != nil && ctx.Err() == nil {
		p.IDSlow = true
		return "", nil
	}
	if err != nil { // the log must not have what somebody looked for, and this can be a key
		return "", errors.New(strings.ReplaceAll(err.Error(), strings.ToLower(p.Text), "(an id)"))
	}
	if len(p.SameID) == 1 && p.MoreID == "" {
		to = p.SameID[0].Address
	}
	return to, nil
}

// withID looks for a message first: its page links to all with the same trace.
func (w *Web) withID(ctx context.Context, id string) (links []link, more string, err error) {
	e, err := w.message(ctx, id)
	if err == nil {
		return []link{{Address: pageOf(e)}}, "", nil
	}
	if !errors.Is(err, trace.ErrNotFound) {
		return nil, "", err
	}
	occurrences, err := w.issues.ByMessage(ctx, id)
	if err != nil {
		return nil, "", err
	}
	for _, o := range occurrences {
		links = append(links, errorLink(o, o.Time))
	}
	if len(links) > 0 {
		return links, "", nil
	}
	same, err := w.sameTrace(ctx, id, time.Now(), func(*issue.Occurrence, string) bool { return false })
	return same.Links, same.More, err
}

// turns share out the time of one page. Each search gets an equal part of what is left: a slow one takes nothing from
// those after it, and what a quick one did not use is for them.
type turns struct {
	end  time.Time
	left int
}

func (t *turns) next() time.Duration {
	part := time.Until(t.end) / time.Duration(t.left)
	t.left--
	return max(part, 1)
}

// findText asks for what is mostly little first, and for the requests last, so that these get the most time.
func (w *Web) findText(ctx context.Context, p *searchPage, turn *turns) error {
	words := db.NewWords(p.Text)
	p.Work = make([]foundWork, len(sections))
	find := func(at int) error {
		if err := w.findNames(ctx, p, sections[at], words, turn.next()); err != nil {
			return err
		}
		var err error
		p.Work[at], err = w.findWork(ctx, p.Text, sections[at], words, turn.next())
		p.Some = p.Some || len(p.Work[at].Days) > 0
		p.Cut = p.Cut || p.Work[at].Found.Cut
		return err
	}
	for at := len(sections) - 1; at > 0; at-- {
		if err := find(at); err != nil {
			return err
		}
	}
	var err error
	if p.Issues, err = w.findIssues(ctx, p.Text, words, issue.Position{}, foundAtMost, turn.next()); err != nil {
		return err
	}
	if err := find(0); err != nil {
		return err
	}
	slices.SortFunc(p.Names, func(a, b foundName) int { return cmp.Or(cmp.Compare(b.Count, a.Count), cmp.Compare(a.Name, b.Name)) })
	p.Some = p.Some || len(p.Issues.Rows) > 0 || len(p.Names) > 0
	p.Cut = p.Cut || p.Issues.Found.Cut || len(p.Counted) > 0
	return nil
}

func (w *Web) findIssues(ctx context.Context, text string, words db.Words, after issue.Position, limit int, within time.Duration) (f foundIssues, err error) {
	f.Found, err = w.issues.Find(ctx, issue.Search{Words: words, After: after, Limit: limit, Within: within})
	if err != nil {
		return f, err
	}
	for _, one := range f.Found.List {
		f.Rows = append(f.Rows, issueRow{Issue: one, SaysResolved: one.Status == issue.Resolved})
	}
	if f.Found.Older.ID == 0 {
		return f, nil
	}
	f.All = withText(searchPath+"/issues", text)
	older := f.Found.Older.Position()
	f.Older = withText(searchPath+"/issues?after="+writePosition(older.LastSeen, older.ID), text)
	return f, nil
}

func (w *Web) findNames(ctx context.Context, p *searchPage, s section, words db.Words, within time.Duration) error {
	found, err := w.metrics.Find(ctx, string(s.Kind), words, within)
	if err != nil {
		return err
	}
	for _, one := range found.List[:min(foundAtMost, len(found.List))] {
		p.Names = append(p.Names, foundName{Section: s, Named: one, Address: s.latest(one.Name, "", "")})
	}
	p.Left += max(0, len(found.List)-foundAtMost)
	if !found.From.IsZero() {
		p.Counted = append(p.Counted, countedIn{s, found.From})
	}
	return nil
}

func (w *Web) findWork(ctx context.Context, text string, s section, words db.Words, within time.Duration) (f foundWork, err error) {
	f.Section = s
	f.Found, err = w.traces.Newest(ctx, trace.Search{Kind: s.Kind, Words: words, Limit: foundAtMost, Within: within})
	if err != nil {
		return f, err
	}
	f.Days = byDay(f.Found.List, s)
	if older := f.Found.Older; older != (trace.Position{}) {
		f.All = withText(s.latest("", "", ""), text)
		f.Older = withText(s.latest("", "", writePosition(older.Time, older.ID)), text)
	}
	return f, nil
}

// searchIssuesPage has all issues with a text, open and resolved.
type searchIssuesPage struct {
	Text   string
	Issues foundIssues
	From   time.Time // where this page begins; the zero time is the newest
	Newest string
}

// searchIssues is /search/issues?q=<text>&after=<last seen>-<id>.
func (w *Web) searchIssues(r *http.Request) (view, error) {
	p := searchIssuesPage{}
	p.Text, _ = searchText(r)
	at, id, err := readPosition(r.FormValue("after"))
	if err != nil {
		return view{}, errNoPage
	}
	p.From, p.Newest = at, withText(searchPath+"/issues", p.Text)
	p.Issues, err = w.findIssues(r.Context(), p.Text, db.NewWords(p.Text), issue.Position{LastSeen: at, ID: id}, issuesOnPage, w.searchTime)
	return view{Template: "searchissues.html", Title: p.Text + " - Issues", Section: issuesPath, Search: p.Text, Data: p}, err
}
