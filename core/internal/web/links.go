package web

import (
	"cmp"
	"context"
	"encoding/json/v2"
	"fmt"
	"strconv"
	"strings"
	"time"

	"lensd/internal/event"
	"lensd/internal/issue"
)

// linkedAtMost is how many errors and how many requests of one trace a page shows.
const linkedAtMost = 10

// countedAtMost is how far the errors of one trace are counted.
const countedAtMost = 1000

// sameTrace is what else has the trace of an error or of a piece of work.
type sameTrace struct {
	Links []link
	None  string // why there is none
	More  string // what of the trace is not among them
}

// link is another error, or a request, job, command or cron run without one.
type link struct {
	InBrowser bool
	Issue     int64  // of an error
	Message   string // where the error happened, or the work itself
	Address   string // of its issue, or its own page
	Title     string
	Text      string
	Time      time.Time
	When      string // from the time of what is shown
}

// sameTrace finds the browser's error for a request, the request for a browser's error, and the jobs of both. isShown
// says what the page has already: an error, or with nil a message.
func (w *Web) sameTrace(ctx context.Context, trace string, at time.Time, isShown func(o *issue.Occurrence, message string) bool) (s sameTrace, err error) {
	if trace == "" {
		s.None = "It came without a trace, so nothing else can be linked to it."
		return s, nil
	}
	errors, err := w.issues.ByTrace(ctx, trace, at, linkedAtMost+1) // what is shown is mostly among them
	if err != nil {
		return s, err
	}
	messages, err := readMessages(w.traces.ByTrace(ctx, trace, at, linkedAtMost))
	if err != nil {
		return s, err
	}
	hasError := map[string]bool{}
	for _, o := range errors {
		hasError[o.MessageID] = true
		if !isShown(&o, o.MessageID) {
			s.Links = append(s.Links, errorLink(o, at))
		}
	}
	for _, e := range messages {
		if !hasError[e.ID] && !isShown(nil, e.ID) {
			began := time.UnixMilli(e.Time)
			s.Links = append(s.Links, link{Message: e.ID, Address: pageOf(e), Title: e.Name, Text: result(e), Time: began, When: between(at, began)})
		}
	}
	if len(s.Links) == 0 {
		s.None = "Nothing else that is kept has the same trace."
	}
	s.More, err = w.moreOfTrace(ctx, trace, len(errors), len(messages))
	return s, err
}

func errorLink(o issue.Occurrence, at time.Time) link {
	return link{InBrowser: isBrowser(&o), Issue: o.IssueID, Message: o.MessageID, Address: errorAddress(o.IssueID, o.ID), Title: cmp.Or(firstError(o.Errors).Class, "(no name)"),
		Text: firstError(o.Errors).Message, Time: o.Time, When: between(at, o.Time)}
}

// relatedAnswer is what else has the trace of an error, for the page of its issue.
type relatedAnswer struct {
	Links []relatedLink `json:"links"`
	Note  string        `json:"note"`
}

type relatedLink struct {
	Title     string  `json:"title"`
	Text      string  `json:"text"`
	When      string  `json:"when"`
	InBrowser bool    `json:"in_browser"`
	Issue     *int64  `json:"issue_id"` // null: it is work without an error
	Batch     *string `json:"batch_id"`
	IsBehind  bool    `json:"is_behind"` // for an error in a browser: the request that says most about it
}

// relatedTo leaves out the work the error happened in: the page leads there already.
func (w *Web) relatedTo(ctx context.Context, o issue.Occurrence) (a relatedAnswer, err error) {
	found, err := w.sameTrace(ctx, o.Trace, o.Time, func(other *issue.Occurrence, message string) bool {
		return other != nil && other.ID == o.ID || other == nil && message == o.MessageID
	})
	if err != nil {
		return a, err
	}
	behind := ""
	if o.Kind == event.Failure && o.Trace != "" {
		e, err := w.requestBehind(ctx, &o)
		if err != nil {
			return a, err
		}
		if e != nil {
			behind = e.ID
		}
	}
	a.Links, a.Note = []relatedLink{}, cmp.Or(found.None, found.More)
	for _, l := range found.Links {
		a.Links = append(a.Links, relatedLink{Title: l.Title, Text: l.Text, When: l.When, InBrowser: l.InBrowser, Issue: orNil(l.Issue), Batch: orNil(l.Message),
			IsBehind: behind != "" && l.Message == behind})
	}
	return a, nil
}

// moreOfTrace says what a page leaves out.
func (w *Web) moreOfTrace(ctx context.Context, trace string, errors, messages int) (string, error) {
	var left []string
	if errors > linkedAtMost {
		all, err := w.issues.CountByTrace(ctx, trace, countedAtMost)
		if err != nil {
			return "", err
		}
		if more := all - errors; more > 0 {
			text := fmt.Sprintf("Errors of this trace that are not shown: %d", more)
			if all == countedAtMost {
				text += " or more"
			}
			left = append(left, text+".")
		}
	}
	if messages == linkedAtMost {
		left = append(left, fmt.Sprintf("Of its requests and jobs, only the %d nearest in time are looked at.", linkedAtMost))
	}
	return strings.Join(left, " "), nil
}

// readMessages takes what the trace package returns.
func readMessages(found [][]byte, err error) ([]event.Event, error) {
	if err != nil {
		return nil, err
	}
	messages := make([]event.Event, len(found))
	for i, data := range found {
		if err := json.Unmarshal(data, &messages[i]); err != nil {
			return nil, fmt.Errorf("read a message of a trace: %w", err)
		}
	}
	return messages, nil
}

// outcome is the status of a request, and a word for the others.
func outcome(e event.Event) string {
	switch {
	case e.Outcome == event.Skipped:
		return "did not run"
	case e.Status != 0:
		return strconv.Itoa(e.Status)
	}
	return string(e.Outcome)
}

func result(e event.Event) string {
	if e.Outcome == event.Skipped {
		return outcome(e)
	}
	return outcome(e) + " after " + took(e.Ms)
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
