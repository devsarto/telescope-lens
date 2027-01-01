package alert

import (
	"context"
	"crypto/rand"
	"database/sql"
	"errors"
	"fmt"
	"maps"
	"net/url"
	"slices"
	"strings"
	"time"
)

const (
	// taskTimeout is for all that one press of the button asks a service. tryEnds must be well after it: then the try is
	// over, or lensd was stopped in the middle of it.
	taskTimeout = 30 * time.Second
	tryEnds     = time.Minute
)

// Tasks is a service in which a person can have a task made for an issue. Its errors must not contain a secret.
type Tasks interface {
	// Check looks whether the login works and the place for the tasks is there. It makes nothing.
	Check(ctx context.Context) error
	// Make returns the address of the new task, or none when the service gave one that cannot be trusted. After an error
	// that is no NotDoneError nobody knows whether there is a task.
	Make(ctx context.Context, t Task) (address string, err error)
	// Find looks for the task with a mark that was made at some time after since.
	Find(ctx context.Context, mark string, since time.Time) (address string, found bool, err error)
}

// Task is what a person wants to have made.
type Task struct {
	Issue    Issue
	LastSeen time.Time
	// Mark is a word that no other task has, and has to be in the text of this one: Find looks for it. Neither Jira nor
	// ClickUp has a way to say that two requests are the same one.
	Mark string
}

// NotDoneError is for what a service has surely not done, because it refused or was never reached.
type NotDoneError struct{ Err error }

func (e *NotDoneError) Error() string { return e.Err.Error() }
func (e *NotDoneError) Unwrap() error { return e.Err }

type TaskState string

const (
	TaskNone   TaskState = ""
	TaskMaking TaskState = "making"
	TaskMade   TaskState = "made"
	TaskUnsure TaskState = "unsure" // the answer got lost
)

// IssueTask is the task of an issue in one connection, or that there is none.
type IssueTask struct {
	Connection string // its id
	Name       string // of the connection
	Service    string // as people know it
	Gone       bool   // the connection was removed or cannot be used
	State      TaskState
	Link       string    // empty when the service gave none that can be trusted
	Mark       string    // the word that is in the text of the task
	Reason     string    // why the last try made none, or why nobody knows
	Tried      time.Time // the last time
}

// storedTask is a row in the database. No row: nobody has asked for a task.
type storedTask struct {
	State   TaskState `json:"state,omitzero"`
	Mark    string    `json:"mark"`
	Since   int64     `json:"since"` // of the first try with this mark, in unix milliseconds
	Tried   int64     `json:"tried"` // of the last one
	Link    string    `json:"link,omitzero"`
	Reason  string    `json:"reason,omitzero"`
	Name    string    `json:"name"` // these two are for when the connection is removed
	Service string    `json:"service"`
}

// now is the state after some time: a try that lensd did not live to end is one whose answer got lost.
func (s storedTask) now() TaskState {
	passed := time.Since(time.UnixMilli(s.Tried))
	if s.State == TaskMaking && (passed >= tryEnds || passed < 0) { // below 0: the clock was put back
		return TaskUnsure
	}
	return s.State
}

func (s storedTask) shown(connection string) IssueTask {
	return IssueTask{Connection: connection, Name: s.Name, Service: s.Service, State: s.now(), Link: s.Link, Mark: s.Mark, Reason: s.Reason, Tried: timeOf(s.Tried)}
}

// Tasks lists what each connection that makes tasks has for an issue. Tasks of a connection that was removed are still
// there, or can be, so they are in the list too.
func (a *Alerts) Tasks(ctx context.Context, issue int64) ([]IssueTask, error) {
	connections, err := readConnections(ctx, a.db)
	if err != nil {
		return nil, err
	}
	rows, err := readTasks(ctx, a.db, issue)
	if err != nil {
		return nil, err
	}
	var list []IssueTask
	for _, c := range connections {
		if kind, err := a.kindOf(c); err == nil && kind.MakesTasks() {
			task := rows[c.ID]
			task.Name, task.Service = c.Name, kind.Title
			list = append(list, task.shown(c.ID))
			delete(rows, c.ID)
		}
	}
	for _, id := range slices.Sorted(maps.Keys(rows)) {
		if task := rows[id].shown(id); task.State != TaskNone {
			task.Gone = true
			list = append(list, task)
		}
	}
	return list, nil
}

// MakeTask has a connection make the task of an issue, when there is none. Tasks says how that ended: an error here is
// only one of the database, or ErrNoConnection. When nobody knows whether a task is there, it does nothing without
// again, and with it looks for the task first.
//
// The row is written before the service is asked and no transaction is open meanwhile: who presses at the same time
// sees that row, and storing goes on.
func (a *Alerts) MakeTask(ctx context.Context, connection string, t Task, again bool) error {
	c, err := readConnection(ctx, a.db, connection)
	if err != nil {
		return err
	}
	kind, err := a.kindOf(c)
	if err != nil || !kind.MakesTasks() {
		return ErrNoConnection
	}
	row, before, isOurs, err := a.beginTask(ctx, c, kind, t.Issue.ID, again)
	if err != nil || !isOurs {
		return err
	}
	t.Issue, t.Mark = t.Issue.shortened(), row.Mark
	t.Issue.Link = a.link(fmt.Sprint("/", t.Issue.ID))
	link, failure := a.askForTask(ctx, c, t, before, time.UnixMilli(row.Since))
	switch {
	case failure == nil:
		row.State, row.Link = TaskMade, onlyHTTPS(link)
	case isNotDone(failure):
		row.State = before // what was not known from an earlier try is not known still
	default:
		row.State = TaskUnsure
	}
	if failure != nil {
		row.Reason = shorten(Reason(failure), maxMessage)
	}
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 5*time.Second)
	defer cancel()
	return inTransaction(ctx, a.db, func(tx *sql.Tx) error { return storeTask(ctx, tx, t.Issue.ID, c.ID, row) })
}

// beginTask keeps the task for this try, unless there is one, or another try goes on. before is how it was until now.
func (a *Alerts) beginTask(ctx context.Context, c stored, kind Kind, issue int64, again bool) (row storedTask, before TaskState, isOurs bool, err error) {
	err = inTransaction(ctx, a.db, func(tx *sql.Tx) error {
		rows, err := readTasks(ctx, tx, issue)
		if err != nil {
			return err
		}
		row, before = rows[c.ID], rows[c.ID].now()
		if before == TaskMade || before == TaskMaking || before == TaskUnsure && !again {
			return nil
		}
		now := time.Now().UnixMilli()
		if before == TaskNone || row.Mark == "" {
			row = storedTask{Mark: "lens" + strings.ToLower(rand.Text()[:16]), Since: now}
		}
		row.State, row.Tried, row.Reason, row.Name, row.Service = TaskMaking, now, "", c.Name, kind.Title
		isOurs = true
		return storeTask(ctx, tx, issue, c.ID, row)
	})
	return row, before, isOurs, err
}

func (a *Alerts) askForTask(ctx context.Context, c stored, t Task, before TaskState, since time.Time) (address string, err error) {
	ctx, cancel := context.WithTimeout(ctx, taskTimeout)
	defer cancel()
	kind, settings, err := a.opened(c)
	if err != nil {
		return "", &NotDoneError{err}
	}
	service := kind.Tasks(settings, c.Near)
	if before == TaskUnsure {
		address, found, err := service.Find(ctx, t.Mark, since)
		if err != nil {
			return "", &NotDoneError{fmt.Errorf("it could not be looked for, so none was created now: %w", err)}
		}
		if found {
			return address, nil
		}
	}
	return service.Make(ctx, t)
}

func isNotDone(err error) bool {
	_, ok := errors.AsType[*NotDoneError](err)
	return ok
}

// onlyHTTPS is the last look at an address that came from a service, before it is a link for everybody. Each service
// has checked the name of the server.
func onlyHTTPS(address string) string {
	if u, err := url.Parse(address); err != nil || u.Scheme != "https" || u.Host == "" {
		return ""
	}
	return address
}
