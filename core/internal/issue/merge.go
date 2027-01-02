package issue

import (
	"cmp"
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"
	"slices"
	"time"

	"lensd/internal/db"
)

// Somebody can fold issues that are one problem into one. What happens of a folded one later is counted there as well:
// for each of them a row of state, by its fingerprint, says where.

const (
	keyFolded   = "issue.folded."
	maxFolded   = 50 // at once
	maxTitle    = 255
	folded      = "FROM state WHERE key > 'issue.folded.' AND key < 'issue.folded/' AND value->>'issue' = ?" // / comes after .
	selectFolds = "SELECT substr(key, 14), value " + folded
	moveFolds   = "UPDATE state SET value = json_set(value, '$.issue', ?) WHERE key IN (SELECT key " + folded + ")"
	deleteFolds = "DELETE " + folded
	// Of all issues: the id that each folded one had, and where it is now.
	selectMerged = "SELECT coalesce(value->>'id', 0), value->>'issue' FROM state WHERE key > 'issue.folded.' AND key < 'issue.folded/'"

	selectTarget = "SELECT issues.fingerprint, issues.spot, issues.mixed FROM state JOIN issues ON issues.id = state.value->>'issue' WHERE state.key = ?"
)

// Fold is an issue that was folded into another one.
type Fold struct {
	Fingerprint string `json:"-"`
	ID          int64  `json:"id"` // it had this one
	Issue       int64  `json:"issue"`
	Title       string `json:"title"`
	At          int64  `json:"at"` // unix milliseconds
}

// Folds are those of an issue, the oldest first.
func (i *Issues) Folds(ctx context.Context, id int64) (list []Fold, err error) {
	rows, err := i.db.QueryContext(ctx, selectFolds, id)
	if err != nil {
		return nil, fmt.Errorf("read what was folded into issue %d: %w", id, err)
	}
	defer rows.Close()
	for rows.Next() {
		var f Fold
		var value string
		if err := rows.Scan(&f.Fingerprint, &value); err != nil {
			return nil, err
		}
		if err := json.Unmarshal([]byte(value), &f); err != nil {
			return nil, fmt.Errorf("read what was folded into issue %d: %w", id, err)
		}
		list = append(list, f)
	}
	slices.SortFunc(list, func(a, b Fold) int {
		return cmp.Or(cmp.Compare(a.At, b.At), cmp.Compare(a.Fingerprint, b.Fingerprint))
	})
	return list, rows.Err()
}

// follow turns a group into one of the issue that its own was folded into.
func (g *issueGroup) follow(ctx context.Context, tx *sql.Tx) (found bool, err error) {
	err = tx.QueryRowContext(ctx, selectTarget, keyFolded+g.fingerprint).Scan(&g.fingerprint, &g.spot, &g.mixed)
	if errors.Is(err, sql.ErrNoRows) {
		return false, nil
	}
	return err == nil, err
}

// Merge folds issues into another one, all or nothing, and says how many there were. Who is not there any more is left out.
func (i *Issues) Merge(ctx context.Context, into int64, ids []int64, by string, at time.Time) (merged int, err error) {
	ids = slices.Compact(slices.Sorted(slices.Values(ids)))
	tx, err := i.db.BeginTx(ctx, nil)
	if err != nil {
		return 0, fmt.Errorf("begin merging into issue %d: %w", into, err)
	}
	defer tx.Rollback()
	for _, id := range ids[:min(len(ids), maxFolded)] {
		if id == into {
			continue
		}
		err := i.fold(ctx, tx, into, id, by, at)
		if errors.Is(err, errNoSource) {
			continue
		}
		if err != nil {
			return 0, fmt.Errorf("merge issue %d into %d: %w", id, into, err)
		}
		merged++
	}
	if merged == 0 {
		return 0, nil
	}
	if err := deleteOccurrencesOverLimit(ctx, tx, into); err != nil {
		return 0, err
	}
	return merged, tx.Commit()
}

var errNoSource = errors.New("the issue to merge is not there")

func (i *Issues) fold(ctx context.Context, tx *sql.Tx, into, id int64, by string, at time.Time) error {
	read := func(id int64) (one Issue, print string, users marks, err error) {
		if one, err = scanIssue(tx.QueryRowContext(ctx, selectIssue, id).Scan); err != nil {
			return one, "", nil, err
		}
		var packed []byte
		err = tx.QueryRowContext(ctx, "SELECT fingerprint, user_marks FROM issues WHERE id = ?", id).Scan(&print, &packed)
		return one, print, unpackMarks(packed), err
	}
	target, _, users, err := read(into)
	if errors.Is(err, sql.ErrNoRows) {
		return ErrNotFound
	}
	if err != nil {
		return err
	}
	source, print, more, err := read(id)
	if errors.Is(err, sql.ErrNoRows) {
		return errNoSource
	}
	if err != nil {
		return err
	}
	title := cut(source.Class+": "+source.Message, maxTitle)
	row, err := json.Marshal(Fold{ID: id, Issue: into, Title: title, At: at.UnixMilli()})
	if err != nil {
		return err
	}
	history, err := json.Marshal(inOrder(target.activity, source.activity))
	if err != nil {
		return err
	}
	users = users.and(more)
	for _, one := range []struct {
		do     string
		values []any
	}{
		{"UPDATE events SET issue_id = ? WHERE issue_id = ?", []any{into, id}},
		{moveFolds, []any{into, id}},
		{"INSERT INTO state VALUES (?, ?) ON CONFLICT DO UPDATE SET value = excluded.value", []any{keyFolded + print, string(row)}},
		{"DELETE FROM issues WHERE id = ?", []any{id}},
		{noteLast, []any{id}},
		{`UPDATE issues SET count = count + ?, first_seen = min(first_seen, ?), last_seen = max(last_seen, ?), users = ?, user_marks = ?, activity = ?,
			first_release = iif(? < first_seen, ?, first_release), last_release = iif(? > last_seen, ?, last_release) WHERE id = ?`,
			[]any{source.Count, source.FirstSeen.UnixMilli(), source.LastSeen.UnixMilli(), users.count(), users.pack(), string(history),
				source.FirstSeen.UnixMilli(), source.FirstRelease, source.LastSeen.UnixMilli(), source.LastRelease, into}},
	} {
		if _, err := tx.ExecContext(ctx, one.do, one.values...); err != nil {
			return err
		}
	}
	if i.Merged != nil {
		if err := i.Merged(ctx, tx, id, into); err != nil {
			return err
		}
	}
	return edit(ctx, tx, into, at, func(*Issue) Entry {
		return Entry{Actor: by, Action: "merged", Data: map[string]any{"from": title, "occurrences": source.Count}}
	})
}

// inOrder is what was done with two issues, the oldest first, with new numbers.
func inOrder(one, other []Entry) []Entry {
	all := slices.Concat(one, other)
	slices.SortStableFunc(all, func(a, b Entry) int { return cmp.Compare(a.At, b.At) })
	for n := range all {
		all[n].ID = int64(n + 1)
	}
	return all
}

// SplitOff takes an issue out again. What it had stays; when it happens again, it is an issue of its own.
func (i *Issues) SplitOff(ctx context.Context, id int64, fingerprint, by string, at time.Time) error {
	tx, err := i.db.BeginTx(ctx, nil)
	if err != nil {
		return fmt.Errorf("begin splitting issue %d: %w", id, err)
	}
	defer tx.Rollback()
	title, err := readFold(ctx, tx, id, fingerprint)
	if err != nil {
		return err
	}
	if _, err := tx.ExecContext(ctx, "DELETE FROM state WHERE key = ?", keyFolded+fingerprint); err != nil {
		return fmt.Errorf("split issue %d: %w", id, err)
	}
	if err := edit(ctx, tx, id, at, func(*Issue) Entry {
		return Entry{Actor: by, Action: "unmerged", Data: map[string]any{"from": title}}
	}); err != nil {
		return err
	}
	return tx.Commit()
}

func readFold(ctx context.Context, from db.Querier, id int64, fingerprint string) (title string, err error) {
	err = from.QueryRowContext(ctx, "SELECT value->>'title' FROM state WHERE key = ? AND value->>'issue' = ?", keyFolded+fingerprint, id).Scan(&title)
	if errors.Is(err, sql.ErrNoRows) {
		return "", ErrNotFound
	}
	return title, err
}
