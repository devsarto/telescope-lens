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
	_, err = tx.ExecContext(ctx, "INSERT INTO events (kind, message_id, time, data) VALUES (?, ?, ?, ?)", string(e.Kind), e.ID, e.Time, string(data))
	if err != nil {
		return fmt.Errorf("store %s %s: %w", e.Kind, e.ID, err)
	}
	return nil
}

// Get returns one message as JSON. A field that is not there is 0, false or empty.
func (t *Trace) Get(ctx context.Context, id string) ([]byte, error) {
	var data []byte
	err := t.db.QueryRowContext(ctx, "SELECT data FROM events WHERE message_id = ? AND "+ours, id).Scan(&data)
	if errors.Is(err, sql.ErrNoRows) {
		return nil, ErrNotFound
	}
	if err != nil {
		return nil, fmt.Errorf("read message %s: %w", id, err)
	}
	return data, nil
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
// asked to give it back.
func freeSome(ctx context.Context, db *sql.DB) (some bool, err error) {
	var free int
	if err := db.QueryRowContext(ctx, "PRAGMA freelist_count").Scan(&free); err != nil {
		return false, fmt.Errorf("read the free space: %w", err)
	}
	if free == 0 {
		return false, nil
	}
	// PRAGMA takes no parameters.
	if _, err := db.ExecContext(ctx, fmt.Sprintf("PRAGMA incremental_vacuum(%d)", stepPages)); err != nil {
		return false, fmt.Errorf("give back free space: %w", err)
	}
	return true, nil
}
