package web

import (
	"cmp"
	"context"
	"encoding/json/v2"
	"fmt"
	"slices"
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

// relatedAnswer is what else has the trace of an error, for the page of its issue.
type relatedAnswer struct {
	Links []relatedLink `json:"links"`
	Note  string        `json:"note"`
}

type relatedLink struct {
	Title     string  `json:"title"`
	Text      string  `json:"text"`
	While     string  `json:"while"` // what an error happened in, such as GET /orders/{id}
	When      string  `json:"when"`
	InBrowser bool    `json:"in_browser"`
	Issue     *int64  `json:"issue_id"` // null: it is work without an error
	Batch     *string `json:"batch_id"`
	IsBehind  bool    `json:"is_behind"` // for an error in a browser: the request that says most about it
}

// relatedTo finds the browser's error for a request, the request for a browser's error, and the jobs of both. It leaves
// out the error itself and the work it happened in: the page leads there already.
func (w *Web) relatedTo(ctx context.Context, o issue.Occurrence) (a relatedAnswer, err error) {
	a.Links = []relatedLink{}
	if o.Trace == "" {
		a.Note = "It came without a trace, so nothing else can be linked to it."
		return a, nil
	}
	errors, err := w.issues.ByTrace(ctx, o.Trace, o.Time, linkedAtMost+1) // the error itself is mostly among them
	if err != nil {
		return a, err
	}
	messages, err := readMessages(w.traces.ByTrace(ctx, o.Trace, o.Time, linkedAtMost))
	if err != nil {
		return a, err
	}
	var behind *event.Event
	if o.Kind == event.Failure {
		if behind, err = w.requestBehind(ctx, &o); err != nil {
			return a, err
		}
	}
	isBehind := func(message string) bool { return behind != nil && message == behind.ID }
	work := func(e event.Event) relatedLink {
		return relatedLink{Title: e.Name, Text: result(e), When: between(o.Time, time.UnixMilli(e.Time)), Batch: orNil(e.ID), IsBehind: isBehind(e.ID)}
	}
	hasError := map[string]bool{o.MessageID: true}
	for _, other := range errors {
		hasError[other.MessageID] = true
		if other.ID != o.ID {
			first := firstError(other.Errors)
			a.Links = append(a.Links, relatedLink{Title: cmp.Or(first.Class, "(no name)"), Text: first.Message, While: other.Name, When: between(o.Time, other.Time),
				InBrowser: isBrowser(&other), Issue: &other.IssueID, Batch: orNil(other.MessageID), IsBehind: isBehind(other.MessageID)})
		}
	}
	for _, e := range messages {
		if !hasError[e.ID] {
			a.Links = append(a.Links, work(e))
		}
	}
	// A page that stays open can have many later requests, which are all nearer.
	if behind != nil && !slices.ContainsFunc(a.Links, func(l relatedLink) bool { return l.IsBehind }) {
		a.Links = slices.Insert(a.Links, 0, work(*behind))
	}
	if len(a.Links) == 0 {
		a.Note = "Nothing else that is kept has the same trace."
		return a, nil
	}
	a.Note, err = w.moreOfTrace(ctx, o.Trace, len(errors), len(messages))
	return a, err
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
