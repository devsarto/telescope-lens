package web

import (
	"cmp"
	"context"
	"fmt"
	"net/http"
	"path"
	"strconv"
	"time"

	"lensd/internal/alert"
	"lensd/internal/issue"
)

// issueTask is the task of an issue as its page shows it.
type issueTask struct {
	alert.IssueTask
	Where string // the service, with the name of the connection when that says more
	Key   string // what the service calls the task
}

func (w *Web) tasksOf(ctx context.Context, issue int64) ([]issueTask, error) {
	all, err := w.alerts.Tasks(ctx, issue)
	if err != nil {
		return nil, err
	}
	var shown []issueTask
	for _, t := range all {
		one := issueTask{IssueTask: t, Where: cmp.Or(t.Service, "a service that is not known any more")}
		if t.Name != t.Service {
			one.Where += " (" + t.Name + ")"
		}
		if t.Link != "" {
			one.Key = path.Base(t.Link)
		}
		shown = append(shown, one)
	}
	return shown, nil
}

// makeTask waits for the service as testConnection does. How it ended is on the page of the issue, for everybody, so
// loading that again does not press the button again.
func (w *Web) makeTask(rw http.ResponseWriter, r *http.Request, who visitor) error {
	if err := readForm(r); err != nil {
		return errNoPage // our own form is never that large
	}
	id, err := issueID(r)
	if err != nil {
		return err
	}
	task, err := w.newTask(r.Context(), id)
	if err != nil {
		return err
	}
	if wait := take(w.tasks, w.allTasks, sessionOf(r)); wait > 0 {
		v, err := w.showIssue(r)
		if err != nil {
			return err
		}
		p := v.Data.(issuePage)
		p.TaskLater = true
		v.Data = p
		rw.Header().Set("Retry-After", strconv.Itoa(int(wait/time.Second)+1))
		w.show(rw, http.StatusTooManyRequests, who, v)
		return nil
	}
	ctx, cancel := context.WithTimeout(context.WithoutCancel(r.Context()), w.testTimeout)
	defer cancel()
	if err := w.setUp.MakeTask(ctx, r.PathValue("connection"), task, r.PostFormValue("again") != ""); err != nil {
		return err
	}
	http.Redirect(rw, r, fmt.Sprintf("/issues/%d", id), http.StatusSeeOther)
	return nil
}

// newTask has the environment and the release of the newest error that is kept.
func (w *Web) newTask(ctx context.Context, id int64) (alert.Task, error) {
	i, err := w.issues.Get(ctx, id)
	if err != nil {
		return alert.Task{}, err
	}
	t := alert.Task{LastSeen: i.LastSeen, Issue: alert.Issue{ID: i.ID, Class: i.Class, Message: i.Message, Place: i.Place, FirstSeen: i.FirstSeen, Count: i.Count}}
	kept, err := w.issues.Kept(ctx, id)
	if err != nil || len(kept) == 0 {
		return t, err
	}
	var newest issue.Occurrence
	if newest, err = w.issues.Occurrence(ctx, id, kept[0]); err == nil {
		t.Issue.Environment, t.Issue.Release = newest.App.Environment, newest.App.Release
	}
	return t, err
}
