package web

import (
	"context"
	"database/sql"
	"encoding/base64"
	"encoding/json/v2"
	"errors"
	"fmt"
	"time"
)

// The names in the table state: "user." and the e-mail, "session." and the SHA-256 of the number in the cookie.
const (
	userPrefix    = "user."
	sessionPrefix = "session."
)

type session struct {
	Email string `json:"email"`
	Ends  int64  `json:"ends"` // unix milliseconds
}

// A / comes right after the dot, so these find all names that begin with the prefix.
const (
	selectUser        = "SELECT value FROM state WHERE key = ?"
	selectHasUsers    = "SELECT EXISTS (SELECT 1 FROM state WHERE key > 'user.' AND key < 'user/')"
	upsertUser        = "INSERT INTO state (key, value) VALUES (?, ?) ON CONFLICT DO UPDATE SET value = excluded.value"
	deleteSessionsOf  = "DELETE FROM state WHERE key > 'session.' AND key < 'session/' AND value->>'email' = ?"
	deleteOldSessions = "DELETE FROM state WHERE key > 'session.' AND key < 'session/' AND value->>'ends' <= ?"
	// insertSession does nothing when the user has another password by now.
	insertSession = "INSERT INTO state (key, value) SELECT ?, ? WHERE EXISTS (SELECT 1 FROM state WHERE key = ? AND value->>'hash' = ?)"
	selectSession = "SELECT value FROM state WHERE key = ?"
)

// readUser returns nobody when there is no such user.
func readUser(ctx context.Context, reader *sql.DB, email string) (user, error) {
	var data []byte
	err := reader.QueryRowContext(ctx, selectUser, userPrefix+email).Scan(&data)
	if errors.Is(err, sql.ErrNoRows) {
		return nobody(), nil
	}
	var u user
	if err == nil {
		err = json.Unmarshal(data, &u)
	}
	if err != nil {
		return user{}, fmt.Errorf("read a user: %w", err)
	}
	return u, nil
}

func hasUsers(ctx context.Context, reader *sql.DB) (some bool, err error) {
	if err := reader.QueryRowContext(ctx, selectHasUsers).Scan(&some); err != nil {
		return false, fmt.Errorf("look for a user: %w", err)
	}
	return some, nil
}

// saveUser also ends the user's sessions.
func saveUser(ctx context.Context, store *sql.DB, u user) (isNew bool, err error) {
	data, err := json.Marshal(u)
	if err != nil {
		return false, fmt.Errorf("write a user as JSON: %w", err)
	}
	err = inTransaction(ctx, store, func(tx *sql.Tx) error {
		if err := tx.QueryRowContext(ctx, "SELECT NOT EXISTS ("+selectUser+")", userPrefix+u.Email).Scan(&isNew); err != nil {
			return err
		}
		if _, err := tx.ExecContext(ctx, upsertUser, userPrefix+u.Email, string(data)); err != nil {
			return err
		}
		_, err := tx.ExecContext(ctx, deleteSessionsOf, u.Email)
		return err
	})
	if err != nil {
		return false, fmt.Errorf("store a user: %w", err)
	}
	return isNew, nil
}

// saveSession also deletes the old ones. It returns false when the password was changed since u was read.
func saveSession(ctx context.Context, writer *sql.DB, hash string, s session, u user, now time.Time) (saved bool, err error) {
	data, err := json.Marshal(s)
	if err != nil {
		return false, fmt.Errorf("write a session as JSON: %w", err)
	}
	err = inTransaction(ctx, writer, func(tx *sql.Tx) error {
		if _, err := tx.ExecContext(ctx, deleteOldSessions, now.UnixMilli()); err != nil {
			return err
		}
		result, err := tx.ExecContext(ctx, insertSession, sessionPrefix+hash, string(data), userPrefix+u.Email, base64.StdEncoding.EncodeToString(u.Hash))
		if err != nil {
			return err
		}
		n, err := result.RowsAffected()
		saved = n == 1
		return err
	})
	if err != nil {
		return false, fmt.Errorf("store a session: %w", err)
	}
	return saved, nil
}

// readSession returns nothing for one that has ended or is not there.
func readSession(ctx context.Context, reader *sql.DB, hash string, now time.Time) (email string, err error) {
	var data []byte
	err = reader.QueryRowContext(ctx, selectSession, sessionPrefix+hash).Scan(&data)
	if errors.Is(err, sql.ErrNoRows) {
		return "", nil
	}
	var s session
	if err == nil {
		err = json.Unmarshal(data, &s)
	}
	if err != nil {
		return "", fmt.Errorf("read a session: %w", err)
	}
	if now.UnixMilli() >= s.Ends {
		return "", nil
	}
	return s.Email, nil
}

func deleteSession(ctx context.Context, writer *sql.DB, hash string) error {
	if _, err := writer.ExecContext(ctx, "DELETE FROM state WHERE key = ?", sessionPrefix+hash); err != nil {
		return fmt.Errorf("end a session: %w", err)
	}
	return nil
}

// EndSessions is for a database that comes from a backup: a session that somebody has ended since then would be there
// again.
func EndSessions(ctx context.Context, store *sql.DB) error {
	if _, err := store.ExecContext(ctx, "DELETE FROM state WHERE key > 'session.' AND key < 'session/'"); err != nil {
		return fmt.Errorf("end all sessions: %w", err)
	}
	return nil
}

func inTransaction(ctx context.Context, store *sql.DB, do func(*sql.Tx) error) error {
	tx, err := store.BeginTx(ctx, nil)
	if err != nil {
		return err
	}
	defer tx.Rollback() // does nothing after Commit
	if err := do(tx); err != nil {
		return err
	}
	return tx.Commit()
}
