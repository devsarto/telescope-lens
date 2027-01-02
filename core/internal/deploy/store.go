package deploy

import (
	"cmp"
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"
	"slices"
	"strings"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
)

const (
	keyEnvironment = "deploy.env."
	keyIssue       = "deploy.issue."

	maxEnvironments = 20
	maxIssues       = 10_000

	selectValue = "SELECT value FROM state WHERE key = ?"
	upsertValue = "INSERT INTO state VALUES (?, ?) ON CONFLICT DO UPDATE SET value = excluded.value"
	// deleteOldest makes room for one more environment: those go that have not been heard of for the longest time.
	deleteOldest = `DELETE FROM state WHERE key IN (SELECT key FROM state WHERE key >= '` + keyEnvironment + `' AND key < 'deploy.env/'
		ORDER BY iif(json_valid(value), value->>'$[#-1].to', 0) DESC, key LIMIT -1 OFFSET ?)`
)

type Deploys struct {
	db  *sql.DB
	now func() time.Time
	// known has what is stored, by the key of an environment, so that a batch with nothing new needs no query. It is never
	// from the transaction that wrote last: that one can still be undone.
	known map[string]history
	wrote *sql.Tx
}

func New(db *sql.DB) *Deploys { return &Deploys{db: db, now: time.Now, known: map[string]history{}} }

// Process notes the versions of a batch.
func (d *Deploys) Process(ctx context.Context, tx *sql.Tx, batch []event.Event) error {
	now := d.now().UnixMilli()
	type noted struct {
		key     string
		history history
		isNew   bool
		changed bool
	}
	var all []*noted // few: a server has one environment
	find := func(key string) (*noted, error) {
		for _, one := range all {
			if one.key == key {
				return one, nil
			}
		}
		h, err := d.history(ctx, tx, key)
		all = append(all, &noted{key: key, history: h, isNew: len(h) == 0})
		return all[len(all)-1], err
	}
	for i := range batch {
		e := &batch[i]
		v := VersionOf(e.App)
		if e.Kind == event.Failure || v == (Version{}) {
			continue
		}
		one, err := find(keyOf(e.App.Environment))
		if err != nil {
			return err
		}
		if one.history.add(v, min(e.Time, now)) { // a clock that is ahead must not hide what comes after
			one.changed = true
			d.wrote = tx
			clear(d.known) // also the others: one of them can be deleted, to make room
		}
	}
	for _, one := range all {
		if !one.changed {
			continue
		}
		if one.isNew {
			if _, err := tx.ExecContext(ctx, deleteOldest, maxEnvironments-1); err != nil {
				return fmt.Errorf("make room for the versions of another environment: %w", err)
			}
		}
		if err := write(ctx, tx, one.key, one.history); err != nil {
			return err
		}
	}
	return nil
}

func (d *Deploys) history(ctx context.Context, tx *sql.Tx, key string) (history, error) {
	if h, ok := d.known[key]; ok {
		return h, nil
	}
	h, err := read[history](ctx, tx, key)
	if err == nil && len(h) > 0 && tx != d.wrote {
		d.known[key] = h
	}
	return h, err
}

// keyOf takes Production and production for the same, as issues do.
func keyOf(environment string) string { return keyEnvironment + strings.ToLower(environment) }

// Beginning is the first error of an issue, or the first after it was resolved.
type Beginning struct {
	Version
	Environment string `json:"environment"`
	At          int64  `json:"at"` // unix milliseconds
	Back        bool   `json:"back,omitzero"`
	Alone       bool   `json:"alone,omitzero"` // it came on its own, as from a browser
}

// NoteIssue keeps the newest beginning of an issue.
func (d *Deploys) NoteIssue(ctx context.Context, tx *sql.Tx, issue int64, b Beginning) error {
	b.At = min(b.At, d.now().UnixMilli()) // a clock can be ahead
	if _, err := tx.ExecContext(ctx, "DELETE FROM state WHERE key = ?", fmt.Sprint(keyIssue, issue-maxIssues)); err != nil {
		return fmt.Errorf("make room for the beginning of issue %d: %w", issue, err)
	}
	return write(ctx, tx, fmt.Sprint(keyIssue, issue), b)
}

// Began is false for an issue from before this was noted.
func (d *Deploys) Began(ctx context.Context, issue int64) (b Beginning, noted bool, err error) {
	b, err = read[Beginning](ctx, d.db, fmt.Sprint(keyIssue, issue))
	return b, b.At != 0, err
}

// Around says what ran in an environment around the time when a version did.
func (d *Deploys) Around(ctx context.Context, environment string, v Version, at time.Time) (Around, error) {
	h, err := read[history](ctx, d.db, keyOf(environment))
	return h.around(v, at.UnixMilli()), err
}

// read returns nothing for a damaged value: it must not stop a message from being stored, and the next one writes it anew.
func read[T any](ctx context.Context, from db.Querier, key string) (value T, err error) {
	var text string
	err = from.QueryRowContext(ctx, selectValue, key).Scan(&text)
	if errors.Is(err, sql.ErrNoRows) {
		return value, nil
	}
	if err != nil {
		return value, fmt.Errorf("read %s: %w", key, err)
	}
	if err := json.Unmarshal([]byte(text), &value); err != nil {
		var nothing T
		return nothing, nil
	}
	return value, nil
}

func write(ctx context.Context, tx *sql.Tx, key string, value any) error {
	text, err := json.Marshal(value)
	if err != nil {
		return fmt.Errorf("write %s as JSON: %w", key, err)
	}
	if _, err := tx.ExecContext(ctx, upsertValue, key, string(text)); err != nil {
		return fmt.Errorf("write %s: %w", key, err)
	}
	return nil
}

// Release is a version in one environment, in unix milliseconds.
type Release struct {
	Version
	Environment string // in small letters
	First, Last int64
}

const selectEnvironments = "SELECT substr(key, length('" + keyEnvironment + "') + 1), value FROM state WHERE key >= '" + keyEnvironment + "' AND key < 'deploy.env/'"

// Releases returns the noted versions of every environment, the one that ran last first.
func (d *Deploys) Releases(ctx context.Context) ([]Release, error) {
	type noted struct {
		environment string
		history     history
	}
	all, err := db.ReadAll(ctx, d.db, func(rows *sql.Rows) (n noted, err error) {
		var value []byte
		err = rows.Scan(&n.environment, &value)
		_ = json.Unmarshal(value, &n.history) // what is damaged has no versions
		return n, err
	}, selectEnvironments)
	if err != nil {
		return nil, fmt.Errorf("read the versions of every environment: %w", err)
	}
	var list []Release
	for _, n := range all {
		for _, s := range n.history {
			i := slices.IndexFunc(list, func(r Release) bool { return r.Environment == n.environment && r.is(s.Version) })
			if i < 0 {
				list = append(list, Release{s.Version, n.environment, s.From, s.To})
				continue
			}
			list[i].First, list[i].Last = min(list[i].First, s.From), max(list[i].Last, s.To)
		}
	}
	slices.SortStableFunc(list, func(a, b Release) int { return cmp.Or(cmp.Compare(b.Last, a.Last), cmp.Compare(b.First, a.First)) })
	return list, nil
}
