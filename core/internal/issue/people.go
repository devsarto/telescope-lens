package issue

import (
	"context"
	"database/sql"
	"encoding/json/jsontext"
	"encoding/json/v2"
	"errors"
	"fmt"
	"strings"
	"time"
)

// What people do with an issue, and what the issue then does on its own.

const (
	maxActivity = 200 // entries of one issue: the newest stay
	maxComment  = 5000
	maxAssignee = 150
)

// Entry is one thing that somebody did or wrote, or that happened to the issue.
type Entry struct {
	ID     int64          `json:"id"` // counts up within the issue
	Actor  string         `json:"actor"`
	Action string         `json:"action"` // comment, assigned, unassigned, resolved, ignored, reopened, regressed, snoozed, unsnoozed, merged, unmerged
	Body   string         `json:"body"`
	Data   map[string]any `json:"data"`
	At     int64          `json:"at"` // unix milliseconds
}

// Snooze says when an ignored issue opens again: at the first that comes true. What is 0 is not meant.
type Snooze struct {
	Until int64 `json:"until"` // unix milliseconds
	Count int64 `json:"count"` // when it has happened this often in all
	Users int64 `json:"users"` // when this many different users had it
}

func (s Snooze) wakes(i Issue, now time.Time) (why string) {
	switch {
	case s.Until > 0 && now.UnixMilli() >= s.Until:
		return "the snooze period ended"
	case s.Count > 0 && i.Count >= s.Count:
		return fmt.Sprintf("it has happened %d times", i.Count)
	case s.Users > 0 && i.Users >= s.Users:
		return fmt.Sprintf("%d users are affected", i.Users)
	}
	return ""
}

// edit reads an issue, lets a function change what people can change, and writes that with an entry, all or nothing.
func edit(ctx context.Context, tx *sql.Tx, id int64, at time.Time, change func(i *Issue) Entry) error {
	i, err := scanIssue(tx.QueryRowContext(ctx, selectIssue, id).Scan)
	if errors.Is(err, sql.ErrNoRows) {
		return ErrNotFound
	}
	if err != nil {
		return fmt.Errorf("read issue %d: %w", id, err)
	}
	entry := change(&i)
	entry.ID, entry.At = 1, at.UnixMilli()
	if n := len(i.activity); n > 0 {
		entry.ID = i.activity[n-1].ID + 1
	}
	list := append(i.activity, entry)
	activity, err := json.Marshal(list[max(0, len(list)-maxActivity):])
	if err != nil {
		return fmt.Errorf("write the activity of issue %d as JSON: %w", id, err)
	}
	snooze := ""
	if i.Snooze != (Snooze{}) {
		data, err := json.Marshal(i.Snooze)
		if err != nil {
			return err
		}
		snooze = string(data)
	}
	var resolved any
	if !i.ResolvedAt.IsZero() {
		resolved = i.ResolvedAt.UnixMilli()
	}
	_, err = tx.ExecContext(ctx, `UPDATE issues SET status = ?, resolved_at = ?, resolved_by = ?, resolved_in = ?, next_release = ?,
		assignee = ?, snooze = ?, activity = ? WHERE id = ?`,
		i.Status, resolved, i.ResolvedBy, i.ResolvedIn, i.NextRelease, i.Assignee, snooze, string(activity), id)
	if err != nil {
		return fmt.Errorf("change issue %d: %w", id, err)
	}
	return nil
}

func (i *Issues) edit(ctx context.Context, id int64, at time.Time, change func(i *Issue) Entry) error {
	tx, err := i.db.BeginTx(ctx, nil)
	if err != nil {
		return fmt.Errorf("begin changing issue %d: %w", id, err)
	}
	defer tx.Rollback()
	if err := edit(ctx, tx, id, at, change); err != nil {
		return err
	}
	if err := tx.Commit(); err != nil {
		return fmt.Errorf("change issue %d: %w", id, err)
	}
	return nil
}

// Resolve marks an issue as solved at a time. An occurrence that begins later opens it again; with inNext only one
// of another release does, when the issue has a release at all.
func (i *Issues) Resolve(ctx context.Context, id int64, by string, inNext bool, at time.Time) error {
	return i.edit(ctx, id, at, func(one *Issue) Entry {
		one.Status, one.ResolvedAt, one.ResolvedBy, one.ResolvedIn, one.Snooze = Resolved, at, by, one.LastRelease, Snooze{}
		one.NextRelease = inNext && one.LastRelease != ""
		e := Entry{Actor: by, Action: "resolved"}
		if one.NextRelease {
			e.Data = map[string]any{"in_next_release": true}
		}
		return e
	})
}

// Reopen takes back that it is resolved or ignored: nothing happened again, so it has regressed only when it had before.
func (i *Issues) Reopen(ctx context.Context, id int64, by string, at time.Time) error {
	return i.edit(ctx, id, at, func(one *Issue) Entry {
		one.open()
		return Entry{Actor: by, Action: "reopened"}
	})
}

// Ignore says nothing about the issue any more, until the snooze is over. Without one that is until somebody opens it.
// The counts of the snooze are how many more there have to be.
func (i *Issues) Ignore(ctx context.Context, id int64, by string, until Snooze, at time.Time) error {
	return i.edit(ctx, id, at, func(one *Issue) Entry {
		one.open()
		one.Status = Ignored
		e := Entry{Actor: by, Action: "ignored"}
		if until == (Snooze{}) {
			return e
		}
		e.Action, e.Data = "snoozed", map[string]any{}
		one.Snooze.Until = until.Until
		if until.Until > 0 {
			e.Data["until"] = time.UnixMilli(until.Until).UTC().Format(time.RFC3339)
		}
		if until.Count > 0 {
			one.Snooze.Count, e.Data["more_occurrences"] = one.Count+until.Count, until.Count
		}
		if until.Users > 0 {
			one.Snooze.Users, e.Data["more_users"] = one.Users+until.Users, until.Users
		}
		return e
	})
}

// Assign gives an issue to somebody, or to nobody.
func (i *Issues) Assign(ctx context.Context, id int64, by, to string, at time.Time) error {
	to = cut(strings.TrimSpace(to), maxAssignee)
	return i.edit(ctx, id, at, func(one *Issue) Entry {
		one.Assignee = to
		if to == "" {
			return Entry{Actor: by, Action: "unassigned"}
		}
		return Entry{Actor: by, Action: "assigned", Data: map[string]any{"assignee": to}}
	})
}

// Link notes that somebody had a task made for it at another service.
func (i *Issues) Link(ctx context.Context, id int64, by, service, address string, at time.Time) error {
	return i.edit(ctx, id, at, func(*Issue) Entry {
		return Entry{Actor: by, Action: "linked", Data: map[string]any{"target": service, "url": address}}
	})
}

// Comment adds what somebody wrote.
func (i *Issues) Comment(ctx context.Context, id int64, by, text string, at time.Time) error {
	return i.edit(ctx, id, at, func(*Issue) Entry {
		return Entry{Actor: by, Action: "comment", Body: cut(strings.TrimSpace(text), maxComment)}
	})
}

const (
	keyLast  = "issue.last" // the highest id that was deleted
	noteLast = "INSERT INTO state VALUES ('" + keyLast + "', ?) ON CONFLICT DO UPDATE SET value = max(value, excluded.value)"
)

// Delete forgets an issue and its occurrences. When it happens again, it is a new one.
func (i *Issues) Delete(ctx context.Context, id int64) error {
	tx, err := i.db.BeginTx(ctx, nil)
	if err != nil {
		return fmt.Errorf("begin deleting issue %d: %w", id, err)
	}
	defer tx.Rollback()
	result, err := tx.ExecContext(ctx, "DELETE FROM issues WHERE id = ?", id)
	if err != nil {
		return fmt.Errorf("delete issue %d: %w", id, err)
	}
	if _, err := tx.ExecContext(ctx, noteLast, id); err != nil {
		return fmt.Errorf("note the id of issue %d: %w", id, err)
	}
	if n, err := result.RowsAffected(); err != nil || n == 0 {
		return errors.Join(err, ErrNotFound)
	}
	if _, err := tx.ExecContext(ctx, "DELETE FROM events WHERE issue_id = ?", id); err != nil {
		return fmt.Errorf("delete the occurrences of issue %d: %w", id, err)
	}
	if _, err := tx.ExecContext(ctx, deleteFolds, id); err != nil {
		return fmt.Errorf("delete what was folded into issue %d: %w", id, err)
	}
	return tx.Commit()
}

func (i *Issue) open() {
	i.Status, i.ResolvedAt, i.ResolvedBy, i.ResolvedIn, i.NextRelease, i.Snooze = Open, time.Time{}, "", "", false, Snooze{}
}

// Activity is what was done with it, the newest first.
func (i Issue) Activity() []Entry {
	list := make([]Entry, 0, len(i.activity))
	for n := len(i.activity) - 1; n >= 0; n-- {
		list = append(list, i.activity[n])
	}
	return list
}

// wake opens an ignored issue when its snooze is over. That is news: somebody wanted to hear of it again then.
func wake(ctx context.Context, tx *sql.Tx, s *saved, now time.Time) error {
	if s.Status != Ignored {
		return nil
	}
	why := s.Snooze.wakes(s.Issue, now)
	if why == "" {
		return nil
	}
	return edit(ctx, tx, s.ID, now, func(one *Issue) Entry {
		one.open()
		s.open()
		s.cameBack = true
		return Entry{Action: "unsnoozed", Data: map[string]any{"reason": why}}
	})
}

const selectRested = "SELECT id FROM issues WHERE status = 'ignored' AND snooze != '' AND snooze->>'until' > 0 AND snooze->>'until' <= ? LIMIT 100"

// WakeRested opens the issues whose snooze has ended, also those that do not happen any more.
func (i *Issues) WakeRested(ctx context.Context, now time.Time) error {
	rows, err := i.db.QueryContext(ctx, selectRested, now.UnixMilli())
	if err != nil {
		return fmt.Errorf("look for snoozes that ended: %w", err)
	}
	var ids []int64
	for rows.Next() {
		var id int64
		if err := rows.Scan(&id); err != nil {
			rows.Close()
			return err
		}
		ids = append(ids, id)
	}
	if err := errors.Join(rows.Err(), rows.Close()); err != nil {
		return err
	}
	for _, id := range ids {
		err := i.edit(ctx, id, now, func(one *Issue) Entry {
			one.open()
			return Entry{Action: "unsnoozed", Data: map[string]any{"reason": "the snooze period ended"}}
		})
		if err != nil && !errors.Is(err, ErrNotFound) {
			return err
		}
	}
	return nil
}

// readPeople reads the two columns that are JSON. What is damaged counts as empty: the issue matters more.
func (i *Issue) readPeople(snooze, activity []byte) {
	if len(snooze) > 0 && json.Unmarshal(jsontext.Value(snooze), &i.Snooze) != nil {
		i.Snooze = Snooze{}
	}
	if json.Unmarshal(jsontext.Value(activity), &i.activity) != nil {
		i.activity = nil
	}
}

func cut(text string, most int) string {
	if letters := []rune(text); len(letters) > most {
		return string(letters[:most])
	}
	return text
}
