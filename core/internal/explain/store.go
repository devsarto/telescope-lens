package explain

import (
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"

	"lensd/internal/db"
)

// The names in the table state: who is asked, how the last test went, who asked in the last hour, and "explain.issue." with
// the id of an issue for its explanation.
const (
	keyProvider = "explain.provider"
	keyTry      = "explain.try"
	keyAsked    = "explain.asked"
	keyIssue    = "explain.issue."
	keyRun      = "explain.run." // and the id of its message

	upsert = "INSERT INTO state VALUES (?, ?) ON CONFLICT DO UPDATE SET value = excluded.value"

	deleteLeft = "DELETE FROM state WHERE key > 'explain.issue.' AND key < 'explain.issue/' " + // / comes after .
		"AND CAST(substr(key, 15) AS INTEGER) NOT IN (SELECT id FROM issues)"
	deleteLeftRuns = "DELETE FROM state WHERE key > 'explain.run.' AND key < 'explain.run/' " +
		"AND NOT EXISTS (SELECT 1 FROM events WHERE message_id = substr(state.key, 13))"
)

// stored is a row about an issue, or about the test. A new question leaves the answer before it until it has its own.
type stored struct {
	Answer *answer `json:"answer,omitempty"`
	Try    *try    `json:"try,omitempty"`
}

type answer struct {
	Text  string `json:"text"`
	Model string `json:"model"`
	To    string `json:"to"` // the name of the server
	Asked int64  `json:"asked"`
	About about  `json:"about,omitzero"`
	Cut   bool   `json:"cut,omitzero"`
	In    int64  `json:"in,omitzero"`
	Out   int64  `json:"out,omitzero"`
}

// try is the last question, until it has an answer.
type try struct {
	ID     string `json:"id"`
	By     string `json:"by"` // the run of lensd that asks: see Explainer.run
	To     string `json:"to"`
	Asked  int64  `json:"asked"`
	Failed bool   `json:"failed,omitzero"`
	Reason string `json:"reason,omitzero"`
}

// about says which error was asked about. Times are unix milliseconds.
type about struct {
	Error    int64 `json:"error,omitzero"`     // when it happened
	LastSeen int64 `json:"last_seen,omitzero"` // when the issue had happened last
}

// asked is one question of the last hour.
type asked struct {
	Who string `json:"who"`
	At  int64  `json:"at"`
}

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

// readInto takes a damaged row for none: the next question or setting replaces it.
func readInto(ctx context.Context, from db.Querier, key string, into any) (ok bool, err error) {
	var row string
	err = from.QueryRowContext(ctx, "SELECT value FROM state WHERE key = ?", key).Scan(&row)
	if errors.Is(err, sql.ErrNoRows) {
		return false, nil
	}
	if err != nil {
		return false, fmt.Errorf("read %s: %w", key, err)
	}
	return json.Unmarshal([]byte(row), into) == nil, nil
}

func readProvider(ctx context.Context, from db.Querier) (p provider, isSet bool, err error) {
	if isSet, err = readInto(ctx, from, keyProvider, &p); !isSet {
		p = provider{}
	}
	return p, isSet, err
}

func readRow(ctx context.Context, from db.Querier, key string) (stored, error) {
	var s stored
	if ok, err := readInto(ctx, from, key, &s); !ok {
		return stored{}, err
	}
	return s, nil
}

func store(ctx context.Context, tx *sql.Tx, key string, value any) error {
	row, err := json.Marshal(value)
	if err != nil {
		return fmt.Errorf("write %s as JSON: %w", key, err)
	}
	if _, err := tx.ExecContext(ctx, upsert, key, string(row)); err != nil {
		return fmt.Errorf("store %s: %w", key, err)
	}
	return nil
}

func remove(ctx context.Context, tx *sql.Tx, keys ...string) error {
	for _, key := range keys {
		if _, err := tx.ExecContext(ctx, "DELETE FROM state WHERE key = ?", key); err != nil {
			return fmt.Errorf("delete %s: %w", key, err)
		}
	}
	return nil
}
