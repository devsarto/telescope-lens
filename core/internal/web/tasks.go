package web

import (
	"cmp"
	"context"
	"path"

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
