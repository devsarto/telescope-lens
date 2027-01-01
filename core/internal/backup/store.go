package backup

import (
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"

	"lensd/internal/db"
	"lensd/internal/s3"
)

const (
	keyStorage = "backup.storage"
	keyUpload  = "backup.upload." // and the name of a copy that is being sent, or was cut
	inUploads  = "key > 'backup.upload.' AND key < 'backup.upload/'"
)

// owner is what the secrets are bound to. See the package secret.
const owner = "backup/storage"

// ErrNotSet is for a lensd without a storage.
var ErrNotSet = errors.New("no storage is set up: lensd backup set does that")

type stored struct {
	Place   s3.Place `json:"place"`
	Secrets []byte   `json:"secrets"` // encrypted JSON
}

type secrets struct {
	Storage  string `json:"storage"`
	Recovery []byte `json:"recovery"`
}

// read returns the settings too when only the secrets cannot be read.
func (b *Backups) read(ctx context.Context) (place s3.Place, recovery []byte, err error) {
	var row string
	err = b.db.QueryRowContext(ctx, "SELECT value FROM state WHERE key = ?", keyStorage).Scan(&row)
	if errors.Is(err, sql.ErrNoRows) {
		return place, nil, ErrNotSet
	}
	if err != nil {
		return place, nil, fmt.Errorf("read the settings of the backup: %w", err)
	}
	var s stored
	if err := json.Unmarshal([]byte(row), &s); err != nil {
		return place, nil, errors.New("the settings of the backup are damaged: enter them again")
	}
	text, err := b.key.Decrypt(s.Secrets, owner)
	if err != nil {
		return s.Place, nil, fmt.Errorf("the settings of the backup have to be entered again: %w", err)
	}
	var hidden secrets
	if err := json.Unmarshal(text, &hidden); err != nil || len(hidden.Recovery) != recoverySize {
		return s.Place, nil, errors.New("the settings of the backup have to be entered again: they are damaged") // the cause could repeat them
	}
	s.Place.Secret = hidden.Storage
	return s.Place, hidden.Recovery, nil
}

func (b *Backups) ensureKey(ctx context.Context) error {
	tx, err := b.db.BeginTx(ctx, nil)
	if err != nil {
		return fmt.Errorf("make the key for secrets: %w", err)
	}
	defer tx.Rollback()
	_, err = b.key.Ensure()
	return err
}

func (b *Backups) save(ctx context.Context, place s3.Place, recovery []byte) error {
	tx, err := b.db.BeginTx(ctx, nil)
	if err != nil {
		return fmt.Errorf("store the settings of the backup: %w", err)
	}
	defer tx.Rollback()
	text, err := json.Marshal(secrets{Storage: place.Secret, Recovery: recovery})
	if err != nil {
		return errors.New("the secrets cannot be written as JSON") // the cause could repeat them
	}
	s := stored{Place: place}
	if s.Secrets, err = b.key.Encrypt(text, owner); err != nil {
		return err
	}
	row, err := json.Marshal(s)
	if err != nil {
		return err
	}
	if _, err := tx.ExecContext(ctx, "INSERT INTO state VALUES (?, ?) ON CONFLICT DO UPDATE SET value = excluded.value", keyStorage, string(row)); err != nil {
		return fmt.Errorf("store the settings of the backup: %w", err)
	}
	return tx.Commit()
}

func (b *Backups) deleteSettings(ctx context.Context) error {
	_, err := b.db.ExecContext(ctx, "DELETE FROM state WHERE key = ? OR "+inUploads, keyStorage)
	if err != nil {
		return fmt.Errorf("delete the settings of the backup: %w", err)
	}
	return nil
}

func (b *Backups) noteUpload(ctx context.Context, name string) error {
	if _, err := b.db.ExecContext(ctx, "INSERT INTO state VALUES (?, 1)", keyUpload+name); err != nil {
		return fmt.Errorf("note the upload: %w", err)
	}
	return nil
}

func (b *Backups) forgetUpload(ctx context.Context, name string) error {
	if _, err := b.db.ExecContext(ctx, "DELETE FROM state WHERE key = ?", keyUpload+name); err != nil {
		return fmt.Errorf("forget the upload: %w", err)
	}
	return nil
}

// uploads are those that began and were not cleaned up.
func (b *Backups) uploads(ctx context.Context) ([]string, error) {
	names, err := db.ReadAll(ctx, b.db, func(rows *sql.Rows) (name string, err error) {
		err = rows.Scan(&name)
		return name, err
	}, "SELECT substr(key, ?) FROM state WHERE "+inUploads, len(keyUpload)+1)
	if err != nil {
		return nil, fmt.Errorf("read which uploads were cut: %w", err)
	}
	return names, nil
}
