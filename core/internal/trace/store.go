package trace

import (
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"

	"lensd/internal/event"
)

// How much one step deletes and gives back.
const (
	stepMessages = 100
	stepPages    = 1000 // of 4 KB
)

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
	selectByTrace = "SELECT data FROM events WHERE trace = ? AND +" + ours + " ORDER BY time, id LIMIT ?"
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
// in a browser, and the jobs that request started. There is none when they were deleted because of their age.
func (t *Trace) ByTrace(ctx context.Context, trace string, limit int) ([][]byte, error) {
	rows, err := t.db.QueryContext(ctx, selectByTrace, trace, limit)
	if err != nil {
		return nil, fmt.Errorf("read trace %s: %w", trace, err)
	}
	defer rows.Close()
	var messages [][]byte
	for rows.Next() {
		var data []byte
		if err := rows.Scan(&data); err != nil {
			return nil, fmt.Errorf("read trace %s: %w", trace, err)
		}
		messages = append(messages, data)
	}
	if err := rows.Err(); err != nil {
		return nil, fmt.Errorf("read trace %s: %w", trace, err)
	}
	return messages, nil
}

func deleteSome(ctx context.Context, db *sql.DB, before int64) (some bool, err error) {
	result, err := db.ExecContext(ctx, "DELETE FROM events WHERE id IN (SELECT id FROM events WHERE "+ours+" AND time < ? LIMIT ?)", before, stepMessages)
	if err != nil {
		return false, fmt.Errorf("delete old messages: %w", err)
	}
	n, err := result.RowsAffected()
	return n > 0, err
}

// freeSome makes the file smaller. SQLite keeps the space of deleted rows in the file until it is
// asked to give it back. It returns false when there is nothing left to give back.
func freeSome(ctx context.Context, db *sql.DB) (some bool, err error) {
	before, err := freePages(ctx, db)
	if err != nil || before == 0 {
		return false, err
	}
	// PRAGMA takes no parameters.
	if _, err := db.ExecContext(ctx, fmt.Sprintf("PRAGMA incremental_vacuum(%d)", stepPages)); err != nil {
		return false, fmt.Errorf("give back free space: %w", err)
	}
	after, err := freePages(ctx, db)
	return after < before, err
}

func freePages(ctx context.Context, db *sql.DB) (n int, err error) {
	if err := db.QueryRowContext(ctx, "PRAGMA freelist_count").Scan(&n); err != nil {
		return 0, fmt.Errorf("read the free space: %w", err)
	}
	return n, nil
}

// shrinkFiles moves what was done into the database's file. Until then the disk has no more room than
// before, and when storing waits for room nothing else would do this.
func shrinkFiles(ctx context.Context, db *sql.DB) error {
	if _, err := db.ExecContext(ctx, "PRAGMA wal_checkpoint(TRUNCATE)"); err != nil {
		return fmt.Errorf("make the database's files smaller: %w", err)
	}
	return nil
}
