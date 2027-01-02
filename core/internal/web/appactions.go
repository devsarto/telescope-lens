package web

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"net/http"
	"slices"
	"strings"
	"time"

	"lensd/internal/alert"
	"lensd/internal/event"
	"lensd/internal/trace"
	"lensd/internal/web/pest"
)

// What the buttons of an issue and of a batch do beyond the issue itself: write a test, make a task at another
// service, and fold issues into one.

func (w *Web) addActions(routes *http.ServeMux) {
	const one = apiPath + "/issues/{id}"
	routes.HandleFunc("GET "+one+"/test", w.answer(w.writeTest))
	routes.HandleFunc("POST "+one+"/ticket", w.answer(w.makeTicket))
	routes.HandleFunc("POST "+one+"/merge", w.answer(w.mergeIssues))
	routes.HandleFunc("POST "+one+"/unmerge", w.answer(w.splitIssue))
}

func (w *Web) writeTest(r *http.Request, _ visitor) (any, error) {
	id, err := issueID(r)
	if err != nil {
		return nil, err
	}
	i, err := w.issues.Get(r.Context(), id)
	if err != nil {
		return nil, err
	}
	kept, err := w.issues.Occurrences(r.Context(), id)
	if err != nil {
		return nil, err
	}
	if len(kept) > 0 && !strings.Contains(kept[0].App.SDK.Name, "laravel") {
		return nil, wrong("A test can be written only for an error of a Laravel application.")
	}
	var in *event.Event
	for _, o := range kept {
		if o.Kind == event.Failure {
			continue
		}
		e, err := w.message(r.Context(), o.MessageID)
		if err == nil {
			in = &e
			break
		}
		if !errors.Is(err, trace.ErrNotFound) && !errors.Is(err, errNoPage) {
			return nil, err
		}
	}
	return map[string]string{"source": pest.Write(i, in)}, nil
}

type trackerAnswer struct {
	ID    string `json:"id"`
	Label string `json:"label"`
}

type ticketAnswer struct {
	Label string `json:"label"`
	URL   string `json:"url"`
}

// addTickets: where a task is, where one can be made, and what went wrong.
func (w *Web) addTickets(ctx context.Context, d *issueDetail) error {
	tasks, err := w.tasksOf(ctx, d.ID)
	if err != nil {
		return err
	}
	slices.SortStableFunc(tasks, func(a, b issueTask) int { return b.Tried.Compare(a.Tried) })
	d.Trackers, d.Tickets, d.TicketNotes = []trackerAnswer{}, []ticketAnswer{}, []string{}
	for _, t := range tasks {
		switch {
		case t.State == alert.TaskMade && t.Link != "" && d.ExternalURL == nil:
			d.ExternalURL = &t.Link
		case t.State == alert.TaskMade && t.Link != "":
			d.Tickets = append(d.Tickets, ticketAnswer{"Open " + t.Key + " in " + t.Where, t.Link})
		case t.State != alert.TaskMade && !t.Gone:
			d.Trackers = append(d.Trackers, trackerAnswer{t.Connection, "Create a task in " + t.Where})
		}
		if note := noteOn(t); note != "" {
			d.TicketNotes = append(d.TicketNotes, note)
		}
	}
	return nil
}

func noteOn(t issueTask) string {
	switch {
	case t.State == alert.TaskMade && t.Link == "":
		return fmt.Sprintf("A task was created in %s, but it came back without an address that Lens can trust. Look for %s there.", t.Where, t.Mark)
	case t.State == alert.TaskMaking:
		return fmt.Sprintf("A task is being created in %s. Look again in a moment.", t.Where)
	case t.State == alert.TaskUnsure:
		note := fmt.Sprintf("It is not known whether a task was created in %s. %s", t.Where, sentence(cmp.Or(t.Reason, "Lens was stopped before the answer came")))
		if t.Mark != "" {
			note += fmt.Sprintf(" Look there first: the task has %s in its text.", t.Mark)
		}
		if t.Gone {
			return note + " Lens cannot look for it any more, because the connection was removed or cannot be used."
		}
		return note + " It can take some minutes until a new task is found. The button looks for it where the connection leads now, and creates one only when it finds none."
	case t.State != alert.TaskMade && t.Reason != "":
		return fmt.Sprintf("No task was created in %s. %s", t.Where, sentence(t.Reason))
	}
	return ""
}

// makeTicket waits for the service, and no writing waits for it. When nobody knows whether the service has made one, a person decides.
func (w *Web) makeTicket(r *http.Request, who visitor) (any, error) {
	var sent struct {
		Target string `json:"target"`
		Again  bool   `json:"again"`
	}
	if err := bodyOf(r, &sent); err != nil {
		return nil, err
	}
	id, err := issueID(r)
	if err != nil {
		return nil, err
	}
	task, err := w.newTask(r.Context(), id)
	if err != nil {
		return nil, err
	}
	if wait := take(w.tasks, w.allTasks, sessionOf(r)); wait > 0 {
		return nil, wrong(fmt.Sprintf("That were many tasks in a short time. Try again in %d s.", int(wait/time.Second)+1))
	}
	waits, cancel := context.WithTimeout(context.WithoutCancel(r.Context()), w.testTimeout)
	defer cancel()
	err = w.setUp.MakeTask(waits, sent.Target, task, sent.Again)
	if errors.Is(err, alert.ErrNoConnection) {
		return nil, wrong("This connection is not there any more.")
	}
	if err != nil {
		return nil, err
	}
	ctx, cancel := limited(r) // the service can have used up all of the other time
	defer cancel()
	tasks, err := w.setUp.Tasks(ctx, id)
	if err != nil {
		return nil, err
	}
	at := slices.IndexFunc(tasks, func(t alert.IssueTask) bool { return t.Connection == sent.Target })
	if at < 0 {
		return nil, wrong("This connection is not there any more.")
	}
	switch t := tasks[at]; t.State {
	case alert.TaskMade:
		return map[string]any{"url": orNil(t.Link)}, w.changes.Link(ctx, id, who.User, t.Service, t.Link, time.Now())
	case alert.TaskUnsure:
		return map[string]any{"unsure": fmt.Sprintf("Nobody knows whether %s has made the task: %s. Look there for %s first.", t.Service, cmp.Or(t.Reason, "its answer got lost"), t.Mark)}, nil
	case alert.TaskMaking:
		return nil, wrong("Somebody else is making this task just now.")
	default:
		return nil, wrong(fmt.Sprintf("%s has made no task: %s", t.Service, cmp.Or(t.Reason, "it did not say why")))
	}
}

type foldAnswer struct {
	Fingerprint string  `json:"fingerprint"`
	Title       string  `json:"title"`
	MergedAt    *string `json:"merged_at"`
}

func (w *Web) foldsOf(ctx context.Context, id int64) ([]foldAnswer, error) {
	folds, err := w.changes.Folds(ctx, id)
	list := make([]foldAnswer, len(folds))
	for n, f := range folds {
		list[n] = foldAnswer{f.Fingerprint, f.Title, isoTime(time.UnixMilli(f.At))}
	}
	return list, err
}

type mergedAnswer struct {
	issueDetail
	Count int `json:"merged_count"`
}

func (w *Web) mergeIssues(r *http.Request, who visitor) (any, error) {
	var sent struct {
		IDs []int64 `json:"ids"`
	}
	if err := bodyOf(r, &sent); err != nil {
		return nil, err
	}
	id, err := issueID(r)
	if err != nil {
		return nil, err
	}
	n, err := w.changes.Merge(r.Context(), id, sent.IDs, who.User, time.Now())
	if err != nil {
		return nil, err
	}
	if n == 0 {
		return nil, wrong("Nothing was merged: none of these issues is there.")
	}
	d, err := w.issueDetail(r.Context(), id)
	return mergedAnswer{d, n}, err
}

func (w *Web) splitIssue(r *http.Request, who visitor) (any, error) {
	var sent struct {
		Fingerprint string `json:"fingerprint"`
	}
	if err := bodyOf(r, &sent); err != nil {
		return nil, err
	}
	id, err := issueID(r)
	if err != nil {
		return nil, err
	}
	if err := w.changes.SplitOff(r.Context(), id, sent.Fingerprint, who.User, time.Now()); err != nil {
		return nil, err
	}
	return w.issueDetail(r.Context(), id)
}
