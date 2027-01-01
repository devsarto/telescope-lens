package trace

import (
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
)

// deleteAtOnce keeps each transaction short, so that storing goes on between them.
const deleteAtOnce = 100

// The kinds this package stores. Another feature has rows of other kinds in the same table.
const ours = "kind IN ('request', 'job', 'command', 'cron')"

var ErrNotFound = errors.New("no such message, or it was deleted because of its age")

func insert(ctx context.Context, tx *sql.Tx, e event.Event) error {
	// Fields without a value are left out, as the message format does.
	data, err := json.Marshal(e, json.OmitZeroStructFields(true))
	if err != nil {
		return fmt.Errorf("write %s %s as JSON: %w", e.Kind, e.ID, err)
	}
	_, err = tx.ExecContext(ctx, "INSERT INTO events (kind, message_id, trace, time, data) VALUES (?, ?, nullif(?, ''), ?, ?)",
		string(e.Kind), e.ID, e.Trace, e.Time, string(data))
	if err != nil {
		return fmt.Errorf("store %s %s: %w", e.Kind, e.ID, err)
	}
	return nil
}

const (
	selectByID = "SELECT data FROM events WHERE message_id = ? AND " + ours
	// The + keeps SQLite away from the index on kind and time: it would read every message there is.
	selectByTrace = withoutLists + "WHERE id IN (SELECT id FROM events WHERE trace = ? AND +" + ours + " ORDER BY abs(time - ?) LIMIT ?) ORDER BY time, id"
	selectBefore  = withoutLists + "WHERE id IN (SELECT id FROM events WHERE trace = ? AND +" + ours + " AND time <= ? ORDER BY time DESC, id DESC LIMIT ?) ORDER BY time DESC, id DESC"
	// Several messages at once are for a list, and these three can be most of a megabyte in each.
	withoutLists = "SELECT json_remove(data, '$.queries', '$.timeline', '$.input') FROM events "
)

// Get returns one message as JSON. A field that is not there is 0, false or empty.
func (t *Trace) Get(ctx context.Context, id string) ([]byte, error) {
	var data []byte
	err := t.db.QueryRowContext(ctx, selectByID, id).Scan(&data)
	if errors.Is(err, sql.ErrNoRows) {
		return nil, ErrNotFound
	}
	if err != nil {
		return nil, fmt.Errorf("read message %s: %w", id, err)
	}
	return data, nil
}

// ByTrace returns the messages of one trace as JSON, the first to begin first: the request behind an error
// in a browser, and the jobs that request started. There is none when they were deleted because of their age. When there
// are more than limit, those nearest to a time: a page that stays open has one trace for all it does. They come
// without queries, timeline and input; Get has them.
func (t *Trace) ByTrace(ctx context.Context, trace string, near time.Time, limit int) ([][]byte, error) {
	return t.readTrace(ctx, selectByTrace, trace, near, limit)
}

// Before is ByTrace for the messages that began up to a time, the last to begin first.
func (t *Trace) Before(ctx context.Context, trace string, at time.Time, limit int) ([][]byte, error) {
	return t.readTrace(ctx, selectBefore, trace, at, limit)
}

func (t *Trace) readTrace(ctx context.Context, query, trace string, at time.Time, limit int) ([][]byte, error) {
	messages, err := db.ReadAll(ctx, t.db, func(rows *sql.Rows) (data []byte, err error) {
		err = rows.Scan(&data)
		return data, err
	}, query, trace, at.UnixMilli(), limit)
	if err != nil {
		return nil, fmt.Errorf("read trace %s: %w", trace, err)
	}
	return messages, nil
}

// selectLast asks for each kind apart: for all together SQLite would read every message there is.
const selectLast = `SELECT coalesce(max((SELECT max(time) FROM events WHERE kind = kinds.column1)), 0)
	FROM (VALUES ('request'), ('job'), ('command'), ('cron')) AS kinds`

// Last returns when the newest message began. ok is false when there is none.
func (t *Trace) Last(ctx context.Context) (at time.Time, ok bool, err error) {
	var ms int64
	if err := t.db.QueryRowContext(ctx, selectLast).Scan(&ms); err != nil {
		return at, false, fmt.Errorf("read the time of the last message: %w", err)
	}
	return time.UnixMilli(ms), ms > 0, nil
}

// deleteOldest asks for each kind on its own: the index has them in order of time only within a kind.
const (
	olderOf      = "SELECT id, time FROM events WHERE time < ? AND kind = "
	deleteOldest = "DELETE FROM events WHERE id IN (SELECT id FROM (" +
		olderOf + "'request' UNION ALL " + olderOf + "'job' UNION ALL " + olderOf + "'command' UNION ALL " + olderOf + "'cron'" +
		" ORDER BY time LIMIT ?))"
)

// DeleteOld deletes some of the messages that began before a time, the oldest first. It returns false when there
// are none left.
func (t *Trace) DeleteOld(ctx context.Context, before time.Time) (some bool, err error) {
	limit := before.UnixMilli()
	result, err := t.db.ExecContext(ctx, deleteOldest, limit, limit, limit, limit, deleteAtOnce)
	if err != nil {
		return false, fmt.Errorf("delete old messages: %w", err)
	}
	n, err := result.RowsAffected()
	return n > 0, err
}
