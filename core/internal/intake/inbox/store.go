package inbox

import (
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"

	"lensd/internal/db"
)

const (
	countRefused       = "refused"
	countDropped       = "dropped"
	countDroppedErrors = "dropped_errors"
)

// keyPosition begins a key in the table state. There is one for each of the two files.
const keyPosition = "inbox.position."

// position is how far a taken file was read. It can stay after the file is deleted: a new file has
// another name, so it begins at 0.
type position struct {
	File   string `json:"file"`
	Offset int64  `json:"offset"`
}

func readOffset(ctx context.Context, store *sql.DB, name, file string) (int64, error) {
	var data string
	err := store.QueryRowContext(ctx, "SELECT value FROM state WHERE key = ?", keyPosition+name).Scan(&data)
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

// Counts returns how many lines were refused, and how many messages without and with an error the SDK
// dropped, since the database was made.
func (i *Inbox) Counts(ctx context.Context) (map[string]int64, error) {
	return db.ReadCounts(ctx, i.db, countRefused, countDropped, countDroppedErrors)
}
