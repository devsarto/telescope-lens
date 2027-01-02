package alert

import (
	"context"
	"database/sql"
	"encoding/json/v2"
	"fmt"
	"time"

	"lensd/internal/db"
)

// Sent is one try to tell somebody something, as people look it up later. They are rows in the table events, and are
// deleted with everything else that gets old. Of several failures in a row only the first has one.
type Sent struct {
	ID         int64     `json:"-"`
	At         time.Time `json:"-"`
	Connection string    `json:"connection"` // its name
	Kind       string    `json:"kind"`
	Issue      int64     `json:"issue"` // 0 for what is about no issue
	Reason     string    `json:"reason"`
	Headline   string    `json:"headline"`
	Error      string    `json:"error"` // empty when it arrived
}

// The reasons. The page has words for them.
const (
	reasonNew      = "new"
	reasonBack     = "regression"
	reasonAnother  = "another environment"
	reasonMessage  = "message"
	eventKind      = "alert"
	maxInHistory   = 20 // issues of one notice
	maxHeadline    = 255
	deleteSentEach = 100
)

func sentOf(c stored, notes []note, failure error) (list []Sent) {
	for _, n := range notes[:min(len(notes), maxInHistory)] {
		s := Sent{Connection: c.Name, Kind: c.Kind}
		if failure != nil {
			s.Error = shorten(Reason(failure), maxMessage)
		}
		switch {
		case n.Message != nil:
			s.Reason, s.Headline = reasonMessage, n.Message.Title
		case len(n.Issue.Before) > 0:
			s.Reason = reasonAnother
		case n.Issue.CameBack:
			s.Reason = reasonBack
		default:
			s.Reason = reasonNew
		}
		if n.Message == nil {
			s.Issue, s.Headline = n.Issue.ID, n.Issue.Class+": "+n.Issue.Message
		}
		s.Headline = shorten(s.Headline, maxHeadline)
		list = append(list, s)
	}
	return list
}

func storeSent(ctx context.Context, tx *sql.Tx, now time.Time, list []Sent) error {
	for _, s := range list {
		row, err := json.Marshal(s)
		if err != nil {
			return fmt.Errorf("write a sent alert as JSON: %w", err)
		}
		if _, err := tx.ExecContext(ctx, "INSERT INTO events (kind, message_id, time, data) VALUES (?, '', ?, ?)", eventKind, now.UnixMilli(), string(row)); err != nil {
			return fmt.Errorf("store a sent alert: %w", err)
		}
	}
	return nil
}

// History returns what was sent since a time, the newest first.
func (a *Alerts) History(ctx context.Context, since time.Time, limit int) ([]Sent, error) {
	list, err := db.ReadAll(ctx, a.db, func(rows *sql.Rows) (s Sent, err error) {
		var at int64
		var data []byte
		if err := rows.Scan(&s.ID, &at, &data); err != nil {
			return s, err
		}
		s.At = time.UnixMilli(at)
		return s, json.Unmarshal(data, &s)
	}, "SELECT id, time, data FROM events WHERE kind = ? AND time >= ? ORDER BY time DESC, id DESC LIMIT ?", eventKind, since.UnixMilli(), limit)
	if err != nil {
		return nil, fmt.Errorf("read the sent alerts: %w", err)
	}
	return list, nil
}

// DeleteOld deletes some of the history that is older than a time. It returns false when there is none left.
func (a *Alerts) DeleteOld(ctx context.Context, before time.Time) (some bool, err error) {
	result, err := a.db.ExecContext(ctx, "DELETE FROM events WHERE id IN (SELECT id FROM events WHERE kind = ? AND time < ? ORDER BY time LIMIT ?)",
		eventKind, before.UnixMilli(), deleteSentEach)
	if err != nil {
		return false, fmt.Errorf("delete old sent alerts: %w", err)
	}
	n, err := result.RowsAffected()
	return n > 0, err
}
