package backup

import (
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"
	"time"

	"lensd/internal/db"
	"lensd/internal/s3"
)

const (
	keyStorage  = "backup.storage"
	keyPlan     = "backup.plan"
	keyHistory  = "backup.history"
	keyRestored = "backup.restored" // it is there until somebody has said where the copies go now: see ErrRestored
	// keyUpload and the name of a copy: 1 before it is sent, 2 when it was checked. It goes when no parts of it can be left,
	// and there is no file that nobody has checked.
	keyUpload = "backup.upload."
	inUploads = "key > 'backup.upload.' AND key < 'backup.upload/'"
	ofBackup  = "key > 'backup.' AND key < 'backup/'" // all of them

	upsert = "INSERT INTO state VALUES (?, ?) ON CONFLICT DO UPDATE SET value = excluded.value"
)

// owner is what the secrets are bound to. See the package secret.
const owner = "backup/storage"

// ErrNotSet is for a lensd without a storage.
var ErrNotSet = errors.New("no storage is set up: lensd backup set does that")

type stored struct {
	Place    s3.Place `json:"place"`
	FromPage bool     `json:"from_page,omitzero"` // entered on the dashboard: it may not reach this machine and private networks
	Secrets  []byte   `json:"secrets"`            // encrypted JSON
}

type secrets struct {
	Storage  string `json:"storage"`
	Recovery []byte `json:"recovery"`
}

// settings are those of the storage, with its secret.
type settings struct {
	Place    s3.Place
	FromPage bool
	Recovery []byte
}

// read returns the place too when only the secrets cannot be read.
func (b *Backups) read(ctx context.Context, from db.Querier) (set settings, err error) {
	var s stored
	ok, err := readInto(ctx, from, keyStorage, &s)
	if err != nil {
		return set, err
	}
	if !ok {
		some, err := has(ctx, from, keyStorage)
		if err == nil && some {
			return set, errors.New("the settings of the backup are damaged: enter them again")
		}
		return set, errors.Join(ErrNotSet, err)
	}
	set.Place, set.FromPage = s.Place, s.FromPage
	text, err := b.key.Decrypt(s.Secrets, owner)
	if err != nil {
		return set, fmt.Errorf("the settings of the backup have to be entered again: %w", err)
	}
	var hidden secrets
	if err := json.Unmarshal(text, &hidden); err != nil || len(hidden.Recovery) != recoverySize {
		return set, errors.New("the settings of the backup have to be entered again: they are damaged") // the cause could repeat them
	}
	set.Place.Secret, set.Recovery = hidden.Storage, hidden.Recovery
	return set, nil
}

// readInto returns false for a row that is not there or cannot be read.
func readInto(ctx context.Context, from db.Querier, key string, into any) (ok bool, err error) {
	var row string
	err = from.QueryRowContext(ctx, "SELECT value FROM state WHERE key = ?", key).Scan(&row)
	if errors.Is(err, sql.ErrNoRows) {
		return false, nil
	}
	if err != nil {
		return false, fmt.Errorf("read the settings of the backup: %w", err)
	}
	return json.Unmarshal([]byte(row), into) == nil, nil
}

func has(ctx context.Context, from db.Querier, key string) (some bool, err error) {
	if err := from.QueryRowContext(ctx, "SELECT EXISTS (SELECT 1 FROM state WHERE key = ?)", key).Scan(&some); err != nil {
		return false, fmt.Errorf("read the settings of the backup: %w", err)
	}
	return some, nil
}

func write(ctx context.Context, tx *sql.Tx, key string, value any) error {
	row, err := json.Marshal(value)
	if err != nil {
		return fmt.Errorf("write the settings of the backup as JSON: %w", err)
	}
	if _, err := tx.ExecContext(ctx, upsert, key, string(row)); err != nil {
		return fmt.Errorf("store the settings of the backup: %w", err)
	}
	return nil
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

// readPlan returns false for one that is not there or damaged: then nothing is deleted.
func readPlan(ctx context.Context, from db.Querier) (p Plan, ok bool, err error) {
	if ok, err = readInto(ctx, from, keyPlan, &p); err != nil || !ok {
		return Plan{}, false, err
	}
	if _, err := p.checked(); err != nil {
		return Plan{}, false, nil
	}
	return p, true, nil
}

func isRestored(ctx context.Context, from db.Querier) (bool, error) {
	return has(ctx, from, keyRestored)
}

// history is how the backups went in this storage. Times are unix milliseconds, 0 for never.
type history struct {
	Good         int64    `json:"good,omitzero"` // when the last good copy was begun
	Name         string   `json:"name,omitzero"`
	Size         int64    `json:"size,omitzero"`
	Failed       int64    `json:"failed,omitzero"` // the last failure after that
	Reason       string   `json:"reason,omitzero"`
	Deleted      int      `json:"deleted,omitzero"` // after the last good copy
	DeletedNames []string `json:"deleted_names,omitempty"`
	NotDeleted   string   `json:"not_deleted,omitzero"`

	// Own are the names of the last good copies, at most 3. No other Lens writes there when all since From are ours.
	Own  []string `json:"own,omitempty"`
	From int64    `json:"from,omitzero"`

	Night int64 `json:"night,omitzero"` // the hour that the tries are for
	Tries int   `json:"tries,omitzero"`
	Tried int64 `json:"tried,omitzero"` // when the last of them began
}

// next is after another good copy.
func (h history) next(c Copy) history {
	next := history{Good: c.Time.UnixMilli(), Name: c.Name, Size: c.Size, Own: append(h.Own, c.Name), From: h.From}
	if more := len(next.Own) - 3; more >= 0 {
		next.Own = next.Own[more:]
		oldest, _ := timeOf(next.Own[0])
		next.From = oldest.UnixMilli()
	}
	return next
}

func (h history) triesOf(night time.Time) int {
	if h.Night != night.UnixMilli() {
		return 0
	}
	return h.Tries
}

// readHistory takes a damaged row for none: then a copy is made, which is never wrong.
func readHistory(ctx context.Context, from db.Querier) (h history, err error) {
	if ok, err := readInto(ctx, from, keyHistory, &h); err != nil || !ok {
		return history{}, err
	}
	return h, nil
}

func (b *Backups) changeHistory(ctx context.Context, change func(h *history)) error {
	return inTransaction(ctx, b.db, func(tx *sql.Tx) error {
		h, err := readHistory(ctx, tx)
		if err != nil {
			return err
		}
		change(&h)
		return write(ctx, tx, keyHistory, h)
	})
}

func (b *Backups) noteTry(ctx context.Context, night time.Time, tries int, now time.Time) error {
	return b.changeHistory(ctx, func(h *history) { h.Night, h.Tries, h.Tried = night.UnixMilli(), tries, now.UnixMilli() })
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

// save also lets a restored lensd make copies again.
func (b *Backups) save(ctx context.Context, set settings, plan Plan, isNew bool) error {
	return inTransaction(ctx, b.db, func(tx *sql.Tx) error {
		text, err := json.Marshal(secrets{Storage: set.Place.Secret, Recovery: set.Recovery})
		if err != nil {
			return errors.New("the secrets cannot be written as JSON") // the cause could repeat them
		}
		s := stored{Place: set.Place, FromPage: set.FromPage}
		if s.Secrets, err = b.key.Encrypt(text, owner); err != nil {
			return err
		}
		if err := write(ctx, tx, keyStorage, s); err != nil {
			return err
		}
		if err := write(ctx, tx, keyPlan, plan); err != nil {
			return err
		}
		if isNew { // what is known is about the copies in another place
			if err := write(ctx, tx, keyHistory, history{From: b.clock().UnixMilli()}); err != nil {
				return err
			}
		}
		if _, err := tx.ExecContext(ctx, "DELETE FROM state WHERE key = ?", keyRestored); err != nil {
			return fmt.Errorf("store the settings of the backup: %w", err)
		}
		return nil
	})
}

func (b *Backups) deleteSettings(ctx context.Context) error {
	if _, err := b.db.ExecContext(ctx, "DELETE FROM state WHERE "+ofBackup); err != nil {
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

// noteGood is for a copy that was checked.
func (b *Backups) noteGood(ctx context.Context, c Copy) error {
	return inTransaction(ctx, b.db, func(tx *sql.Tx) error {
		if _, err := tx.ExecContext(ctx, "UPDATE state SET value = 2 WHERE key = ?", keyUpload+c.Name); err != nil {
			return fmt.Errorf("note that the copy is good: %w", err)
		}
		h, err := readHistory(ctx, tx)
		if err != nil {
			return err
		}
		return write(ctx, tx, keyHistory, h.next(c))
	})
}

// upload is one that began and was not cleaned up.
type upload struct {
	name   string
	isGood bool // it ended, and the file was checked
}

func readUploads(ctx context.Context, from db.Querier) ([]upload, error) {
	all, err := db.ReadAll(ctx, from, func(rows *sql.Rows) (u upload, err error) {
		err = rows.Scan(&u.name, &u.isGood)
		return u, err
	}, "SELECT substr(key, ?), value = 2 FROM state WHERE "+inUploads, len(keyUpload)+1)
	if err != nil {
		return nil, fmt.Errorf("read which uploads were cut: %w", err)
	}
	return all, nil
}

// readUnchecked names the copies that can be in the storage without that anybody knows whether they are good.
func readUnchecked(ctx context.Context, from db.Querier) (names []string, err error) {
	uploads, err := readUploads(ctx, from)
	for _, u := range uploads {
		if !u.isGood {
			names = append(names, u.name)
		}
	}
	return names, err
}
