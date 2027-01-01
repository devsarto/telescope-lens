package alert

import (
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"

	"lensd/internal/db"
)

const (
	keyAddress = "alert.webhook"

	// Each issue has one row at most, with its id at the end of the key.
	keyOutbox = "alert.outbox."
	inOutbox  = "key >= 'alert.outbox.' AND key < 'alert.outbox/'" // / comes after .

	sentCount    = "alerts_sent"
	givenUpCount = "alerts_given_up"
)

// note is one issue in the outbox.
type note struct {
	Since int64  `json:"since"` // unix milliseconds
	Issue Issue  `json:"issue"`
	row   string // as it was read
}

func (n note) key() string { return fmt.Sprint(keyOutbox, n.Issue.ID) }

// querier is the database or a transaction.
type querier interface {
	QueryRowContext(ctx context.Context, query string, values ...any) *sql.Row
}

func readAddress(ctx context.Context, from querier) (address string, err error) {
	err = from.QueryRowContext(ctx, "SELECT value FROM state WHERE key = ?", keyAddress).Scan(&address)
	if err != nil && !errors.Is(err, sql.ErrNoRows) {
		return "", fmt.Errorf("read where alerts go: %w", err)
	}
	return address, nil
}

// Address returns where notices go, or nothing when that is turned off.
func Address(ctx context.Context, store *sql.DB) (string, error) { return readAddress(ctx, store) }

// SetAddress works while lensd runs, from another process too. An empty one turns alerts off, and what waits is
// forgotten.
func SetAddress(ctx context.Context, store *sql.DB, address string) error {
	query, values := "INSERT INTO state VALUES (?, ?) ON CONFLICT DO UPDATE SET value = excluded.value", []any{keyAddress, address}
	if address == "" {
		query, values = "DELETE FROM state WHERE key = ? OR "+inOutbox, []any{keyAddress}
	}
	if _, err := store.ExecContext(ctx, query, values...); err != nil {
		return fmt.Errorf("store where alerts go: %w", err)
	}
	return nil
}

func countWaiting(ctx context.Context, from querier) (n int, err error) {
	if err := from.QueryRowContext(ctx, "SELECT count(*) FROM state WHERE "+inOutbox).Scan(&n); err != nil {
		return 0, fmt.Errorf("count the waiting alerts: %w", err)
	}
	return n, nil
}

// insert replaces what waits for the same issue: it was resolved and came back before anybody was told.
func insert(ctx context.Context, tx *sql.Tx, n note) error {
	row, err := json.Marshal(n)
	if err != nil {
		return fmt.Errorf("write an alert as JSON: %w", err)
	}
	_, err = tx.ExecContext(ctx, "INSERT INTO state VALUES (?, ?) ON CONFLICT DO UPDATE SET value = excluded.value", n.key(), string(row))
	if err != nil {
		return fmt.Errorf("store an alert: %w", err)
	}
	return nil
}

func countGivenUp(tx *sql.Tx, n int) error { return db.Count(tx, givenUpCount, n) }

// readOutbox returns what waits, the longest first.
func readOutbox(ctx context.Context, store *sql.DB) ([]note, error) {
	notes, err := db.ReadAll(ctx, store, func(rows *sql.Rows) (n note, err error) {
		if err := rows.Scan(&n.row); err != nil {
			return n, err
		}
		return n, json.Unmarshal([]byte(n.row), &n)
	}, "SELECT value FROM state WHERE "+inOutbox+" ORDER BY value->>'since', value->'issue'->>'id'")
	if err != nil {
		return nil, fmt.Errorf("read the waiting alerts: %w", err)
	}
	return notes, nil
}

// remove takes notes out of the outbox and counts them. A row that was replaced since it was read stays: that is news
// nobody was told yet.
func remove(ctx context.Context, store *sql.DB, notes []note, count string) error {
	tx, err := store.BeginTx(ctx, nil)
	if err != nil {
		return fmt.Errorf("begin: %w", err)
	}
	defer tx.Rollback()
	for _, n := range notes {
		if _, err := tx.ExecContext(ctx, "DELETE FROM state WHERE key = ? AND value = ?", n.key(), n.row); err != nil {
			return fmt.Errorf("delete an alert: %w", err)
		}
	}
	if err := db.Count(tx, count, len(notes)); err != nil {
		return err
	}
	return tx.Commit()
}

// Counts returns how many issues wait to be sent, and how many were sent and given up since the database was made.
func (a *Alerts) Counts(ctx context.Context) (map[string]int64, error) {
	counts, err := db.ReadCounts(ctx, a.db, sentCount, givenUpCount)
	if err != nil {
		return nil, err
	}
	waiting, err := countWaiting(ctx, a.db)
	counts["alerts_waiting"] = int64(waiting)
	return counts, err
}
