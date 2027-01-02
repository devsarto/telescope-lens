// Package schedule keeps how each scheduled task is doing: its last runs, and since when it fails. A task that runs once a
// day cannot be found among the messages when others ran ten thousand times since, so each has one row of state.
package schedule

import (
	"cmp"
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"
	"slices"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
)

const (
	keyTask   = "cron.task."
	maxRuns   = 50  // that are kept of a task
	maxTasks  = 300 // a name can have a value in it that is always another one
	maxError  = 500
	grace     = 5 * time.Minute // it can start that late
	goneAfter = 3 * 24 * time.Hour
	forgotten = 30 * 24 * time.Hour // a task that did not run for so long is not one any more

	selectTask  = "SELECT value FROM state WHERE key = ?"
	selectTasks = "SELECT value FROM state WHERE key > 'cron.task.' AND key < 'cron.task/'" // / comes after .
	upsertTask  = "INSERT INTO state VALUES (?, ?) ON CONFLICT DO UPDATE SET value = excluded.value"
	// Those that ran last stay.
	deleteTasks = `DELETE FROM state WHERE key IN (SELECT key FROM state WHERE key > 'cron.task.' AND key < 'cron.task/'
		ORDER BY iif(json_valid(value), value->>'heard', 0) DESC LIMIT -1 OFFSET ?)`
)

// Run is one time that a task ran.
type Run struct {
	At     int64   `json:"at"` // when it began, in unix milliseconds
	Ms     float64 `json:"ms"`
	Failed bool    `json:"failed,omitzero"`
}

// Task is a scheduled task, with its last runs, the newest last.
type Task struct {
	Name       string `json:"name"`
	Expression string `json:"expression"`
	Zone       string `json:"zone"`
	Last       int64  `json:"last"`  // when its newest run began; 0 when it never ran
	Heard      int64  `json:"heard"` // when it ran or was skipped last
	Runs       []Run  `json:"runs"`
	FailedRuns int    `json:"failed_runs,omitzero"` // one after the other until now, also more than are in Runs
	Since      int64  `json:"since,omitzero"`       // when the first of those began
	Error      string `json:"error,omitzero"`       // of the newest run

	Missed time.Time `json:"-"` // when it had to start and did not, or the zero time
}

type Schedule struct{ db *sql.DB }

func New(db *sql.DB) *Schedule { return &Schedule{db} }

// Process notes the runs of a batch. Of one that was skipped only that the scheduler came to it.
func (s *Schedule) Process(ctx context.Context, tx *sql.Tx, batch []event.Event) error {
	for n := range batch {
		if e := &batch[n]; e.Kind == event.Cron {
			if err := note(ctx, tx, e); err != nil {
				return fmt.Errorf("note a run of %q: %w", e.Name, err)
			}
		}
	}
	return nil
}

func note(ctx context.Context, tx *sql.Tx, e *event.Event) error {
	t, known, err := read(ctx, tx, e.Name)
	if err != nil {
		return err
	}
	t.add(e)
	row, err := json.Marshal(t)
	if err != nil {
		return err
	}
	if _, err := tx.ExecContext(ctx, upsertTask, keyTask+e.Name, string(row)); err != nil || known {
		return err
	}
	_, err = tx.ExecContext(ctx, deleteTasks, maxTasks)
	return err
}

func read(ctx context.Context, tx *sql.Tx, name string) (t Task, known bool, err error) {
	var row []byte
	err = tx.QueryRowContext(ctx, selectTask, keyTask+name).Scan(&row)
	if errors.Is(err, sql.ErrNoRows) {
		return Task{Name: name}, false, nil
	}
	if err != nil {
		return t, false, err
	}
	if json.Unmarshal(row, &t) != nil {
		return Task{Name: name}, true, nil // it begins again: a damaged row must not keep the whole batch out
	}
	return t, true, nil
}

// add takes one more run. One that arrives late, after a newer one, is only in the list.
func (t *Task) add(e *event.Event) {
	if e.Time >= t.Heard {
		t.Heard = e.Time
		if expression, zone := timesOf(e); expression != "" {
			t.Expression, t.Zone = expression, zone
		}
	}
	if e.Outcome == event.Skipped {
		return
	}
	run := Run{At: e.Time, Ms: e.Ms, Failed: e.Outcome == event.Failed}
	isNewest := run.At >= t.Last
	t.Runs = append(t.Runs, run)
	slices.SortStableFunc(t.Runs, func(a, b Run) int { return cmp.Compare(a.At, b.At) })
	t.Runs = t.Runs[max(0, len(t.Runs)-maxRuns):]
	if !isNewest {
		return
	}
	t.Last, t.Error = run.At, ""
	if !run.Failed {
		t.FailedRuns, t.Since = 0, 0
		return
	}
	if t.FailedRuns++; t.FailedRuns == 1 {
		t.Since = run.At
	}
	if len(e.Errors) > 0 {
		t.Error = e.Errors[0].Class + ": " + e.Errors[0].Message
		if letters := []rune(t.Error); len(letters) > maxError {
			t.Error = string(letters[:maxError])
		}
	}
}

func timesOf(e *event.Event) (expression, zone string) {
	facts, err := event.ReadFacts(e.Facts)
	if err != nil {
		return "", "" // then nobody knows when it has to run
	}
	for _, f := range facts {
		switch f.Name {
		case "expression":
			expression = f.Value
		case "time_zone":
			zone = f.Value
		}
	}
	return expression, zone
}

// missed is when the task had to start and did not. A run is heard of when it ends, so one that takes long gets twice the
// time of the longest that is kept. Nobody tells Lens which tasks there are, so one that was taken out of
// the schedule looks the same at first.
func (t Task) missed(now time.Time) time.Time {
	var longest float64
	for _, run := range t.Runs {
		longest = max(longest, run.Ms)
	}
	due, ok := lastDue(t.Expression, t.Zone, now.Add(-grace-time.Duration(2*longest)*time.Millisecond))
	if !ok || due.UnixMilli() <= t.Heard {
		return time.Time{}
	}
	return due
}

// isGone: others were started for days since the task had to.
func (t Task) isGone(newest int64) bool {
	due, ok := lastDue(t.Expression, t.Zone, time.UnixMilli(newest).Add(-goneAfter))
	return ok && due.UnixMilli() > t.Heard
}

// Tasks are those that are still in the schedule as far as one can tell: first the failing ones, then those that did not
// start, each by name.
func (s *Schedule) Tasks(ctx context.Context, now time.Time) ([]Task, error) {
	all, err := db.ReadAll(ctx, s.db, func(rows *sql.Rows) (t Task, err error) {
		var row []byte
		if err := rows.Scan(&row); err != nil {
			return t, err
		}
		if json.Unmarshal(row, &t) != nil {
			return Task{}, nil // it was never heard of, so it is left out below
		}
		return t, nil
	}, selectTasks)
	if err != nil {
		return nil, fmt.Errorf("read the scheduled tasks: %w", err)
	}
	var newest int64
	for _, t := range all {
		newest = max(newest, t.Heard)
	}
	all = slices.DeleteFunc(all, func(t Task) bool { return t.Heard < now.Add(-forgotten).UnixMilli() || t.isGone(newest) })
	for n := range all {
		all[n].Missed = all[n].missed(now)
	}
	slices.SortFunc(all, func(a, b Task) int {
		return cmp.Or(cmp.Compare(b.FailedRuns, a.FailedRuns), b.Missed.Compare(a.Missed), cmp.Compare(a.Name, b.Name))
	})
	return all, nil
}
