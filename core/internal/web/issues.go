package web

import (
	"fmt"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"time"

	"lensd/internal/issue"
)

const issuesOnPage = 50

type issuesPage struct {
	Status issue.Status
	Groups []issueGroup
	Later  bool   // this is not the first page
	Older  string // the address of the next page; empty on the last
	// For a page without issues:
	HasResolved bool
	Receives    bool // messages arrive
	LastMessage time.Time
	Inbox       string
}

// issueGroup has the issues that happened last in one stretch of time.
type issueGroup struct {
	Title  string
	Issues []issue.Issue
}

// listIssues is /issues?status=resolved&after=<last seen>-<id>.
func (w *Web) listIssues(r *http.Request) (view, error) {
	p := issuesPage{Status: issue.Status(r.FormValue("status"))}
	if p.Status == "" {
		p.Status = issue.Open
	}
	after, err := readPosition(r.FormValue("after"))
	if err != nil || p.Status != issue.Open && p.Status != issue.Resolved {
		return view{}, errNoPage
	}
	p.Later = after != issue.Position{}

	list, err := w.issues.List(r.Context(), p.Status, after, issuesOnPage+1)
	if err != nil {
		return view{}, err
	}
	if len(list) > issuesOnPage { // the one more only says that there is a next page
		list = list[:issuesOnPage]
		p.Older = p.addressAfter(list[issuesOnPage-1].Position())
	}
	p.Groups = groupByTime(list, time.Now())
	if len(list) == 0 {
		if err := w.explainEmpty(r, &p); err != nil {
			return view{}, err
		}
	}
	return view{Template: "issues.html", Title: "Issues", Section: "issues", Data: p}, nil
}

// explainEmpty finds out whether there is no error, or whether nothing arrives.
func (w *Web) explainEmpty(r *http.Request, p *issuesPage) error {
	resolved, err := w.issues.List(r.Context(), issue.Resolved, issue.Position{}, 1)
	if err != nil {
		return err
	}
	p.HasResolved, p.Inbox = len(resolved) > 0, w.settings.Inbox
	p.LastMessage, p.Receives, err = w.traces.Last(r.Context())
	return err
}

// groupByTime needs the newest first. The stretches go back from now, so that no time zone is needed.
func groupByTime(list []issue.Issue, now time.Time) []issueGroup {
	var groups []issueGroup
	for _, one := range list {
		title := stretch(now.Sub(one.LastSeen))
		if len(groups) == 0 || groups[len(groups)-1].Title != title {
			groups = append(groups, issueGroup{Title: title})
		}
		last := &groups[len(groups)-1]
		last.Issues = append(last.Issues, one)
	}
	return groups
}

func stretch(passed time.Duration) string {
	switch {
	case passed < time.Hour:
		return "Last hour"
	case passed < 24*time.Hour:
		return "Last 24 hours"
	case passed < 7*24*time.Hour:
		return "Last 7 days"
	case passed < 30*24*time.Hour:
		return "Last 30 days"
	}
	return "Older"
}

func (p issuesPage) addressAfter(at issue.Position) string {
	values := url.Values{"after": {fmt.Sprintf("%d-%d", at.LastSeen.UnixMilli(), at.ID)}}
	if p.Status != issue.Open {
		values.Set("status", string(p.Status))
	}
	return "/issues?" + values.Encode()
}

func readPosition(text string) (issue.Position, error) {
	if text == "" {
		return issue.Position{}, nil
	}
	seen, id, _ := strings.Cut(text, "-")
	ms, err := strconv.ParseInt(seen, 10, 64)
	if err != nil {
		return issue.Position{}, err
	}
	number, err := strconv.ParseInt(id, 10, 64)
	return issue.Position{LastSeen: time.UnixMilli(ms), ID: number}, err
}
