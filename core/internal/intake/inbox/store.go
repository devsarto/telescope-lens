package inbox

import (
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"
)

// The keys in the table state. A position is kept for each of the two files.
const (
	keyRefused       = "inbox.refused"
	keyDropped       = "inbox.dropped"
	keyDroppedErrors = "inbox.dropped_errors"
	keyPosition      = "inbox.position."
)

// position is how far a taken file was read. It can stay after the file is deleted: a new file has
// another name, so it begins at 0.
type position struct {
	File   string `json:"file"`
	Offset int64  `json:"offset"`
}

func readOffset(ctx context.Context, db *sql.DB, name, file string) (int64, error) {
	var data string
	err := db.QueryRowContext(ctx, "SELECT value FROM state WHERE key = ?", keyPosition+name).Scan(&data)
	if errors.Is(err, sql.ErrNoRows) {
		return 0, nil
	}
	if err != nil {
		return 0, fmt.Errorf("read the position in %s: %w", name, err)
	}
	var p position
	if err := json.Unmarshal([]byte(data), &p); err != nil {
		return 0, fmt.Errorf("read the position in %s: %w", name, err)
	}
	if p.File != file {
		return 0, nil
	}
	return p.Offset, nil
}

func saveOffset(tx *sql.Tx, name, file string, offset int64) error {
	data, err := json.Marshal(position{file, offset})
	if err != nil {
		return err
	}
	_, err = tx.Exec("INSERT INTO state VALUES (?, ?) ON CONFLICT DO UPDATE SET value = excluded.value", keyPosition+name, string(data))
	if err != nil {
		return fmt.Errorf("save the position in %s: %w", name, err)
	}
	return nil
}

func add(tx *sql.Tx, key string, n int64) error {
	if n == 0 {
		return nil
	}
	_, err := tx.Exec("INSERT INTO state VALUES (?, ?) ON CONFLICT DO UPDATE SET value = value + excluded.value", key, n)
	if err != nil {
		return fmt.Errorf("count %s: %w", key, err)
	}
	return nil
}

// Counts returns how many lines were refused, and how many messages without and with an error the SDK
// dropped, since the database was made.
func (i *Inbox) Counts(ctx context.Context) (map[string]int64, error) {
	var refused, dropped, droppedErrors int64
	err := i.db.QueryRowContext(ctx, `SELECT coalesce(sum(value) FILTER (WHERE key = ?1), 0),
		coalesce(sum(value) FILTER (WHERE key = ?2), 0), coalesce(sum(value) FILTER (WHERE key = ?3), 0)
		FROM state WHERE key IN (?1, ?2, ?3)`, keyRefused, keyDropped, keyDroppedErrors).Scan(&refused, &dropped, &droppedErrors)
	if err != nil {
		return nil, fmt.Errorf("read the inbox's counts: %w", err)
	}
	return map[string]int64{"refused": refused, "dropped": dropped, "dropped_errors": droppedErrors}, nil
}
