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

// linkedAtMost is how many errors and how many requests of one trace a page shows.
const linkedAtMost = 10

// issuePage is one issue, with one of the errors that are kept of it.
type issuePage struct {
	Issue        issue.Issue
	Error        *issue.Occurrence // nil when none is kept
	InBrowser    bool              // where this error happened
	Number, Kept int               // the newest is 1
	Newer, Older string            // the addresses of the errors beside this one, or nothing
	Chain        []stack           // the error and what led to it
	Facts        []fact            // about the work it happened in
	Input        *input
	Own          activity // what happened during that work
	Server       *work    // for an error in a browser: the request of the same trace that says most about it
	Links        []link   // what else has the same trace
	NoLinks      string   // why there is none
	NoWork       string   // why Own has nothing, when the whole message is not there
}

// link is another error, or a request without one, of the same trace.
type link struct {
	InBrowser bool
	Address   string // of the error's issue; empty for a request
	Title     string
	Text      string
	When      string // from the error that is shown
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
	if err := w.chooseError(r, &p); err != nil {
		return view{}, err
	}
	if p.Error != nil {
		p.InBrowser = isBrowser(p.Error)
		p.Chain = stacks(p.Error.Errors)
		if err := w.addWork(r.Context(), &p); err != nil {
			return view{}, err
		}
		if err := w.addLinks(r.Context(), &p); err != nil {
			return view{}, err
		}
	}
	return view{Template: "issue.html", Title: splitClass(p.Issue.Class).End, Section: "issues", Data: p}, nil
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
	return fmt.Sprintf("/issues/%d", id), w.changes.Resolve(r.Context(), id, time.Now())
}

func (w *Web) reopenIssue(r *http.Request) (string, error) {
	id, err := issueID(r)
	if err != nil {
		return "", err
	}
	return fmt.Sprintf("/issues/%d", id), w.changes.Reopen(r.Context(), id)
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

func errorAddress(issue, occurrence int64) string {
	return fmt.Sprintf("/issues/%d?error=%d", issue, occurrence)
}

// addWork finds the request, job or other work the error happened in. An error that came on its own has its
// timeline itself.
func (w *Web) addWork(ctx context.Context, p *issuePage) error {
	o := p.Error
	if o.Kind == event.Failure {
		p.Facts = facts(event.Event{Kind: o.Kind, Path: o.Path, User: o.User, App: o.App})
		p.Own = newActivity("query-", o.Errors, o.Queries, o.Timeline, o.DetailsDropped, o.Errors[0])
		p.Own.NeedsNoQueries = true
		return nil
	}
	e, err := w.message(ctx, o.MessageID)
	if errors.Is(err, trace.ErrNotFound) {
		p.NoWork = fmt.Sprintf("The %s itself was deleted, because of its age or to keep the database small. Errors are kept longer.", nameOf(o.Kind))
		p.Facts = facts(event.Event{Kind: o.Kind, Name: o.Name, Path: o.Path, User: o.User, App: o.App})
		return nil
	}
	if err != nil {
		return err
	}
	p.Facts, p.Input = facts(e), newInput(e)
	p.Own = newActivity("query-", e.Errors, e.Queries, e.Timeline, e.DetailsDropped, o.Errors[0])
	return nil
}

func (w *Web) message(ctx context.Context, id string) (e event.Event, err error) {
	data, err := w.traces.Get(ctx, id)
	if err != nil {
		return e, err
	}
	return e, json.Unmarshal(data, &e)
}

// addLinks finds what else has the same trace: the browser's error for a request, the request for a browser's error.
func (w *Web) addLinks(ctx context.Context, p *issuePage) error {
	if p.Error.Trace == "" {
		p.NoLinks = "This error came without a trace, so nothing else can be linked to it."
		return nil
	}
	others, err := w.issues.ByTrace(ctx, p.Error.Trace, p.Error.Time, linkedAtMost+1) // this one is among them
	if err != nil {
		return err
	}
	others = slices.DeleteFunc(others, func(o issue.Occurrence) bool { return o.ID == p.Error.ID })
	messages, err := w.messagesOf(ctx, p.Error)
	if err != nil {
		return err
	}

	hasError := map[string]bool{p.Error.MessageID: true}
	for _, o := range others {
		hasError[o.MessageID] = true
		p.Links = append(p.Links, link{InBrowser: isBrowser(&o), Address: errorAddress(o.IssueID, o.ID),
			Title: o.Errors[0].Class, Text: o.Errors[0].Message, When: between(p.Error.Time, o.Time)})
	}
	for _, e := range messages {
		if !hasError[e.ID] {
			p.Links = append(p.Links, link{Title: e.Name, Text: result(e), When: between(p.Error.Time, time.UnixMilli(e.Time))})
		}
	}
	if len(p.Links) == 0 {
		p.NoLinks = "Nothing else that is kept has the same trace."
	}
	if p.Error.Kind == event.Failure {
		p.Server, err = w.behind(ctx, p.Error, others, messages)
	}
	return err
}

func (w *Web) messagesOf(ctx context.Context, o *issue.Occurrence) ([]event.Event, error) {
	found, err := w.traces.ByTrace(ctx, o.Trace, o.Time, linkedAtMost)
	if err != nil {
		return nil, err
	}
	messages := make([]event.Event, len(found))
	for i, data := range found {
		if err := json.Unmarshal(data, &messages[i]); err != nil {
			return nil, fmt.Errorf("read a message of trace %s: %w", o.Trace, err)
		}
	}
	return messages, nil
}

// behind chooses the work on the server that says most about an error that came on its own: the last that began before
// it and has an error, or else the last. It is nil when there is none.
func (w *Web) behind(ctx context.Context, o *issue.Occurrence, others []issue.Occurrence, messages []event.Event) (*work, error) {
	for _, other := range slices.Backward(others) {
		if other.Kind == event.Failure || other.Time.After(o.Time) {
			continue
		}
		e, err := w.message(ctx, other.MessageID)
		if errors.Is(err, trace.ErrNotFound) {
			continue
		}
		if err != nil {
			return nil, err
		}
		found := newWork(e, other.Errors[0])
		found.Issue = errorAddress(other.IssueID, other.ID)
		return &found, nil
	}
	for _, e := range slices.Backward(messages) {
		if e.Time <= o.Time.UnixMilli() {
			found := newWork(e, event.Error{})
			return &found, nil
		}
	}
	return nil, nil
}

// isBrowser: the message format does not say it, but a file with a web address is only in a browser, and an error
// without a stack has the name of its SDK.
func isBrowser(o *issue.Occurrence) bool {
	if o.Kind != event.Failure {
		return false
	}
	for _, f := range o.Errors[0].Frames {
		if strings.HasPrefix(f.File, "https://") || strings.HasPrefix(f.File, "http://") {
			return true
		}
	}
	return strings.Contains(o.App.SDK.Name, "browser")
}

func result(e event.Event) string {
	if e.Outcome == event.Skipped {
		return "did not run"
	}
	text := string(e.Outcome)
	if e.Status != 0 {
		text = strconv.Itoa(e.Status)
	}
	return text + " after " + took(e.Ms)
}

// between says when the other one happened, from this one.
func between(this, other time.Time) string {
	ms := other.Sub(this).Milliseconds()
	switch {
	case ms < 0:
		return took(float64(-ms)) + " before"
	case ms > 0:
		return took(float64(ms)) + " after"
	}
	return "at the same time"
}
