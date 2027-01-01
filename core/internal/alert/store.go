package alert

import (
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"

	"lensd/internal/db"
)

// The names in the table state: "alert.connection." and its id; "alert.outbox.", the id of the connection, "." and the
// id of the issue, so that each issue waits once at most for each connection.
const (
	keyConnection = "alert.connection."
	inConnections = "key > 'alert.connection.' AND key < 'alert.connection/'" // / comes after .

	keyOutbox   = "alert.outbox."
	inAnyOutbox = "key > 'alert.outbox.' AND key < 'alert.outbox/'"
	inOutbox    = "key > 'alert.outbox.' || ?1 || '.' AND key < 'alert.outbox.' || ?1 || '/'"

	upsert = "INSERT INTO state VALUES (?, ?) ON CONFLICT DO UPDATE SET value = excluded.value"

	sentCount    = "alerts_sent"
	givenUpCount = "alerts_given_up"
)

func inTransaction(ctx context.Context, store *sql.DB, do func(tx *sql.Tx) error) error {
	tx, err := store.BeginTx(ctx, nil)
	if err != nil {
		return fmt.Errorf("begin: %w", err)
	}
	defer tx.Rollback()
	if err := do(tx); err != nil {
		return err
	}
	return tx.Commit()
}

func readConnections(ctx context.Context, from db.Querier) ([]stored, error) {
	all, err := db.ReadAll(ctx, from, func(rows *sql.Rows) (c stored, err error) {
		if err := rows.Scan(&c.row); err != nil {
			return c, err
		}
		return c, json.Unmarshal([]byte(c.row), &c)
	}, "SELECT value FROM state WHERE "+inConnections+" ORDER BY value->>'name', key")
	if err != nil {
		return nil, fmt.Errorf("read the connections: %w", err)
	}
	return all, nil
}

func readConnection(ctx context.Context, from db.Querier, id string) (c stored, err error) {
	err = from.QueryRowContext(ctx, "SELECT value FROM state WHERE key = ?", keyConnection+id).Scan(&c.row)
	if errors.Is(err, sql.ErrNoRows) {
		return c, ErrNoConnection
	}
	if err == nil {
		err = json.Unmarshal([]byte(c.row), &c)
	}
	if err != nil {
		return c, fmt.Errorf("read a connection: %w", err)
	}
	return c, nil
}

func storeConnection(ctx context.Context, tx *sql.Tx, c stored) error {
	row, err := json.Marshal(c, json.Deterministic(true))
	if err != nil {
		return fmt.Errorf("write a connection as JSON: %w", err)
	}
	if _, err := tx.ExecContext(ctx, upsert, keyConnection+c.ID, string(row)); err != nil {
		return fmt.Errorf("store a connection: %w", err)
	}
	return nil
}

func deleteConnection(ctx context.Context, tx *sql.Tx, id string) error {
	result, err := tx.ExecContext(ctx, "DELETE FROM state WHERE key = ?", keyConnection+id)
	if err != nil {
		return fmt.Errorf("delete a connection: %w", err)
	}
	if n, err := result.RowsAffected(); err != nil || n == 0 {
		return errors.Join(ErrNoConnection, err)
	}
	if _, err := tx.ExecContext(ctx, "DELETE FROM state WHERE "+inOutbox, id); err != nil {
		return fmt.Errorf("delete what waits for a connection: %w", err)
	}
	return nil
}

// note is one issue in an outbox.
type note struct {
	Since int64  `json:"since"` // unix milliseconds
	Issue Issue  `json:"issue"`
	row   string // as it was read
}

func (n note) key(connection string) string {
	return fmt.Sprint(keyOutbox, connection, ".", n.Issue.ID)
}

func countWaitingFor(ctx context.Context, from db.Querier, connection string) (int, error) {
	return count(ctx, from, "SELECT count(*) FROM state WHERE "+inOutbox, connection)
}

func count(ctx context.Context, from db.Querier, query string, values ...any) (n int, err error) {
	if err := from.QueryRowContext(ctx, query, values...).Scan(&n); err != nil {
		return 0, fmt.Errorf("count the waiting alerts: %w", err)
	}
	return n, nil
}

// insert replaces what waits for the same issue: it was resolved and came back before anybody was told.
func insert(ctx context.Context, tx *sql.Tx, connection string, n note) error {
	row, err := json.Marshal(n)
	if err != nil {
		return fmt.Errorf("write an alert as JSON: %w", err)
	}
	if _, err := tx.ExecContext(ctx, upsert, n.key(connection), string(row)); err != nil {
		return fmt.Errorf("store an alert: %w", err)
	}
	return nil
}

func countGivenUp(tx *sql.Tx, n int) error { return db.Count(tx, givenUpCount, n) }

// readOutbox returns what waits for a connection, the longest first.
func readOutbox(ctx context.Context, store *sql.DB, connection string) ([]note, error) {
	notes, err := db.ReadAll(ctx, store, func(rows *sql.Rows) (n note, err error) {
		if err := rows.Scan(&n.row); err != nil {
			return n, err
		}
		return n, json.Unmarshal([]byte(n.row), &n)
	}, "SELECT value FROM state WHERE "+inOutbox+" ORDER BY value->>'since', value->'issue'->>'id'", connection)
	if err != nil {
		return nil, fmt.Errorf("read the waiting alerts: %w", err)
	}
	return notes, nil
}

// remove takes notes out of an outbox and counts them. A row that was replaced since it was read stays: that is news
// nobody was told yet.
func remove(ctx context.Context, store *sql.DB, connection string, notes []note, count string) error {
	return inTransaction(ctx, store, func(tx *sql.Tx) error {
		for _, n := range notes {
			if _, err := tx.ExecContext(ctx, "DELETE FROM state WHERE key = ? AND value = ?", n.key(connection), n.row); err != nil {
				return fmt.Errorf("delete an alert: %w", err)
			}
		}
		return db.Count(tx, count, len(notes))
	})
}

// Counts returns how many issues wait to be sent, and how many were sent and given up since the database was made. An
// issue counts once for each connection.
func (a *Alerts) Counts(ctx context.Context) (map[string]int64, error) {
	counts, err := db.ReadCounts(ctx, a.db, sentCount, givenUpCount)
	if err != nil {
		return nil, err
	}
	waiting, err := count(ctx, a.db, "SELECT count(*) FROM state WHERE "+inAnyOutbox)
	counts["alerts_waiting"] = int64(waiting)
	return counts, err
}
