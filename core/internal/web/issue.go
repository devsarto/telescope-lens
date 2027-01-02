package web

import (
	"context"
	"encoding/json/v2"
	"errors"
	"fmt"
	"net/http"
	"slices"
	"strconv"
	"strings"
	"time"

	"lensd/internal/event"
	"lensd/internal/issue"
	"lensd/internal/trace"
)

// failedNear is how long before an error in a browser a failed request is more likely behind it than a later good one.
const failedNear = time.Minute

// issuePage is one issue, with one of the errors that are kept of it.
type issuePage struct {
	Issue        issue.Issue
	Error        *issue.Occurrence // nil when none is kept
	InBrowser    bool              // where this error happened
	Number, Kept int               // the newest is 1
	Newer, Older string            // the addresses of the errors beside this one, or nothing
	Chain        []stack           // the error and what led to it
	Minified     string            // why the calls are not those of the sources, or nothing
	Own          work              // what it happened in; for an error that came on its own only what that has itself
	NoWork       string            // why Own has little, when the whole message is not there
	Trace        sameTrace
	Server       *work // for an error in a browser: the request of the same trace that says most about it
	Tasks        []issueTask
	TaskLater    bool // there were too many tries just now
	Queries      []event.Query
	Explain      explainPart
}

// showIssue is /issues/<id>, and with ?error=<id> an older error of it.
func (w *Web) showIssue(r *http.Request) (view, error) {
	id, err := issueID(r)
	if err != nil {
		return view{}, err
	}
	p := issuePage{}
	if p.Issue, err = w.issues.Get(r.Context(), id); err != nil {
		return view{}, err
	}
	if p.Tasks, err = w.tasksOf(r.Context(), id); err != nil {
		return view{}, err
	}
	if err := w.chooseError(r, &p); err != nil {
		return view{}, err
	}
	if p.Error != nil {
		p.InBrowser = isBrowser(p.Error)
		p.Chain = stacks(p.Error.Errors)
		if p.InBrowser {
			p.Minified = whyMinified(p.Error.Errors)
		}
		if err := w.addWork(r.Context(), &p); err != nil {
			return view{}, err
		}
		if p.Trace, err = w.sameTrace(r.Context(), p.Error.Trace, p.Error.Time, p.isShown); err != nil {
			return view{}, err
		}
		if p.Error.Kind == event.Failure && p.Error.Trace != "" {
			if p.Server, err = w.behind(r.Context(), p.Error); err != nil {
				return view{}, err
			}
		}
	}
	if p.Explain, err = w.explainPart(r.Context(), &p); err != nil {
		return view{}, err
	}
	return view{Template: "issue.html", Title: splitClass(p.Issue.Class).End, Section: issuesPath, Data: p}, nil
}

// isShown leaves out the error of this page, and the request it happened in: its name leads there already.
func (p *issuePage) isShown(o *issue.Occurrence, message string) bool {
	return o != nil && o.ID == p.Error.ID || o == nil && message == p.Error.MessageID
}

func issueID(r *http.Request) (int64, error) {
	id, err := strconv.ParseInt(r.PathValue("id"), 10, 64)
	if err != nil {
		return 0, errNoPage
	}
	return id, nil
}

func (w *Web) resolveIssue(r *http.Request) (string, error) {
	id, err := issueID(r)
	if err != nil {
		return "", err
	}
	return fmt.Sprintf("/issues/%d", id), w.changes.Resolve(r.Context(), id, "", false, time.Now())
}

func (w *Web) reopenIssue(r *http.Request) (string, error) {
	id, err := issueID(r)
	if err != nil {
		return "", err
	}
	return fmt.Sprintf("/issues/%d", id), w.changes.Reopen(r.Context(), id, "", time.Now())
}

// chooseError takes the newest one, or the one in the address.
func (w *Web) chooseError(r *http.Request, p *issuePage) error {
	kept, err := w.issues.Kept(r.Context(), p.Issue.ID)
	if err != nil {
		return err
	}
	at := 0
	if asked := r.FormValue("error"); asked != "" {
		id, err := strconv.ParseInt(asked, 10, 64)
		if at = slices.Index(kept, id); err != nil || at < 0 {
			return errNoPage
		}
	}
	if len(kept) == 0 {
		return nil
	}
	p.Number, p.Kept = at+1, len(kept)
	if at > 0 {
		p.Newer = errorAddress(p.Issue.ID, kept[at-1])
	}
	if at < len(kept)-1 {
		p.Older = errorAddress(p.Issue.ID, kept[at+1])
	}
	o, err := w.issues.Occurrence(r.Context(), p.Issue.ID, kept[at])
	p.Error = &o
	return err
}

// memberAddress is that of the issue when the error itself is not kept, and empty when it has no issue.
func memberAddress(m issue.Member) string {
	switch {
	case m.IssueID == 0:
		return ""
	case m.Occurrence == 0:
		return fmt.Sprintf("/issues/%d", m.IssueID)
	}
	return errorAddress(m.IssueID, m.Occurrence)
}

func errorAddress(issue, occurrence int64) string {
	return fmt.Sprintf("/issues/%d?error=%d", issue, occurrence)
}

// addWork finds the request, job or other work the error happened in. An error that came on its own has its
// timeline itself.
func (w *Web) addWork(ctx context.Context, p *issuePage) error {
	o := p.Error
	if o.Kind == event.Failure {
		p.Own.Facts = facts(event.Event{Kind: o.Kind, Path: o.Path, User: o.User, App: o.App})
		p.Own.Activity = newActivity("query-", o.Errors, o.Queries, o.Timeline, o.DetailsDropped, firstError(o.Errors))
		p.Own.Activity.NeedsNoQueries = true
		p.Queries = o.Queries
		return nil
	}
	e, err := w.message(ctx, o.MessageID)
	if errors.Is(err, trace.ErrNotFound) {
		p.NoWork = fmt.Sprintf("The %s itself was deleted, because of its age or to keep the database small. Errors are kept longer.", nameOf(o.Kind))
		p.Own.Facts = facts(event.Event{Kind: o.Kind, Name: o.Name, Path: o.Path, User: o.User, App: o.App})
		return nil
	}
	if err != nil {
		return err
	}
	p.Own, p.Queries = newWork("query-", e, firstError(o.Errors)), e.Queries
	p.Own.Facts[0].Link = p.Own.Page
	return nil
}

func (w *Web) message(ctx context.Context, id string) (e event.Event, err error) {
	data, err := w.traces.Get(ctx, id)
	if err != nil {
		return e, err
	}
	return e, json.Unmarshal(data, &e)
}

// requestBehind chooses the work on the server that says most about an error that came on its own: the last that failed
// shortly before it, or else the last before it. It is nil when there is none.
func (w *Web) requestBehind(ctx context.Context, o *issue.Occurrence) (*event.Event, error) {
	earlier, err := readMessages(w.traces.Before(ctx, o.Trace, o.Time, linkedAtMost))
	if err != nil || len(earlier) == 0 {
		return nil, err
	}
	at := slices.IndexFunc(earlier, func(e event.Event) bool {
		return (e.Outcome == event.Failed || len(e.Errors) > 0) && o.Time.Sub(time.UnixMilli(e.Time)) <= failedNear
	})
	e, err := w.message(ctx, earlier[max(at, 0)].ID)
	if errors.Is(err, trace.ErrNotFound) { // deleted in this moment
		return nil, nil
	}
	return &e, err
}

func (w *Web) behind(ctx context.Context, o *issue.Occurrence) (*work, error) {
	behind, err := w.requestBehind(ctx, o)
	if err != nil || behind == nil {
		return nil, err
	}
	e := *behind
	found := newWork("server-query-", e, firstError(e.Errors))
	found.When = between(o.Time, time.UnixMilli(e.Time))
	members, err := w.issues.OfMessage(ctx, e)
	if len(members) > 0 {
		found.Issue = memberAddress(members[0])
	}
	return &found, err
}

func isBrowser(o *issue.Occurrence) bool {
	return o.Kind == event.Failure && isBrowserSDK(o.App.SDK.Name)
}

// onServers are the SDKs of Sentry for JavaScript that do not run in a browser.
var onServers = []string{"node", "node-core", "nestjs", "bun", "deno", "cloudflare", "vercel-edge", "serverless",
	"aws-serverless", "google-cloud-serverless", "hono", "elysia"}

// isBrowserSDK: the message format does not say where an error happened. An SDK for both sides, such as nextjs, has one
// name for the two and counts as a browser.
func isBrowserSDK(name string) bool {
	kind, isJavaScript := strings.CutPrefix(name, "sentry.javascript.")
	return isJavaScript && !slices.Contains(onServers, kind)
}

// firstError is the one an issue is about. It is empty when there is none: a page must not fail for that.
func firstError(list []event.Error) event.Error {
	if len(list) == 0 {
		return event.Error{}
	}
	return list[0]
}
