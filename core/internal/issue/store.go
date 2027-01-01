package issue

import (
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"
	"math"
	"time"

	"lensd/internal/db"
)

var ErrNotFound = errors.New("no such issue")

// issueColumns are what scanIssue reads.
const issueColumns = "id, mixed, class, message, place, status, regressed, count, first_seen, last_seen"

// openAgain is for an error that began after the issue was resolved: messages can arrive late. A mixed issue has not
// regressed then: it can be another error.
const openAgain = `UPDATE issues SET status = 'open', regressed = NOT mixed
	WHERE fingerprint = ? AND status = 'resolved' AND resolved_at < ?`

// In DO UPDATE a name alone is the value from before this statement. The text changes only when this one is newer.
const upsertIssue = `INSERT INTO issues (fingerprint, spot, mixed, class, message, place, count, first_seen, last_seen)
	VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
	ON CONFLICT (fingerprint) DO UPDATE SET
		count      = count + excluded.count,
		message    = iif(excluded.last_seen >= last_seen, excluded.message, message),
		place      = iif(excluded.last_seen >= last_seen, excluded.place, place),
		first_seen = min(first_seen, excluded.first_seen),
		last_seen  = max(last_seen, excluded.last_seen)
	RETURNING ` + issueColumns

// selectRoom is true when the issue is there already, or can be added.
const selectRoom = `SELECT EXISTS (SELECT 1 FROM issues WHERE fingerprint = ?)
	OR (SELECT count(*) FROM issues WHERE spot = ?) < ?`

func hasRoom(ctx context.Context, tx *sql.Tx, g *issueGroup) (ok bool, err error) {
	if err := tx.QueryRowContext(ctx, selectRoom, g.fingerprint, g.spot, maxAtSpot).Scan(&ok); err != nil {
		return false, fmt.Errorf("look for the issue of message %s: %w", g.last().in.ID, err)
	}
	return ok, nil
}

// save also says whether the issue was resolved until now.
func save(ctx context.Context, tx *sql.Tx, g *issueGroup) (saved Issue, cameBack bool, err error) {
	last := g.last()
	e := last.errors[0]
	result, err := tx.ExecContext(ctx, openAgain, g.fingerprint, last.in.Time)
	if err != nil {
		return Issue{}, false, fmt.Errorf("open the issue of message %s again: %w", last.in.ID, err)
	}
	opened, err := result.RowsAffected()
	if err != nil {
		return Issue{}, false, err
	}
	saved, err = scanIssue(tx.QueryRowContext(ctx, upsertIssue, g.fingerprint, g.spot, g.mixed, e.Class, e.Message, place(e),
		len(g.happenings), g.first().in.Time, last.in.Time).Scan)
	if err != nil {
		return Issue{}, false, fmt.Errorf("store the issue of message %s: %w", last.in.ID, err)
	}
	return saved, opened > 0, nil
}

func insertOccurrence(ctx context.Context, tx *sql.Tx, issue int64, h happening) error {
	e := h.in
	// Fields without a value are left out, as the message format does.
	data, err := json.Marshal(h.occurrence(), json.OmitZeroStructFields(true))
	if err != nil {
		return fmt.Errorf("write an error of message %s as JSON: %w", e.ID, err)
	}
	_, err = tx.ExecContext(ctx, `INSERT INTO events (kind, message_id, trace, issue_id, time, data)
		VALUES ('occurrence', ?, nullif(?, ''), ?, ?, ?)`, e.ID, e.Trace, issue, e.Time, string(data))
	if err != nil {
		return fmt.Errorf("store an error of message %s: %w", e.ID, err)
	}
	return nil
}

const deleteOverLimit = `DELETE FROM events WHERE id IN
	(SELECT id FROM events WHERE issue_id = ? ORDER BY time DESC, id DESC LIMIT -1 OFFSET ?)`

func deleteOccurrencesOverLimit(ctx context.Context, tx *sql.Tx, issue int64) error {
	if _, err := tx.ExecContext(ctx, deleteOverLimit, issue, keepOccurrences); err != nil {
		return fmt.Errorf("delete old occurrences of issue %d: %w", issue, err)
	}
	return nil
}

// The newest occurrence of an issue stays whatever its age, so that every issue can show one.
const deleteOldOnes = `DELETE FROM events WHERE id IN
	(SELECT id FROM events AS old WHERE kind = 'occurrence' AND time < ?
		AND EXISTS (SELECT 1 FROM events AS newer WHERE newer.issue_id = old.issue_id AND (newer.time, newer.id) > (old.time, old.id))
	ORDER BY time LIMIT ?)`

// deleteAtOnce keeps each transaction short, so that storing goes on between them.
const deleteAtOnce = 100

// DeleteOld deletes some of the occurrences that began before a time, the oldest first. It returns false when there are none left.
func (i *Issues) DeleteOld(ctx context.Context, before time.Time) (some bool, err error) {
	result, err := i.db.ExecContext(ctx, deleteOldOnes, before.UnixMilli(), deleteAtOnce)
	if err != nil {
		return false, fmt.Errorf("delete old occurrences: %w", err)
	}
	n, err := result.RowsAffected()
	return n > 0, err
}

const (
	issueFields       = "SELECT " + issueColumns + " FROM issues "
	selectIssue       = issueFields + "WHERE id = ?"
	selectIssues      = issueFields + "WHERE status = ? AND (last_seen, id) < (?, ?) ORDER BY last_seen DESC, id DESC LIMIT ?"
	selectOccurrences = "SELECT message_id, coalesce(trace, ''), time, data FROM events WHERE issue_id = ? ORDER BY time DESC, id DESC"
)

// scanIssue takes a row's Scan, of one row or of several.
func scanIssue(scan func(...any) error) (i Issue, err error) {
	var first, last int64
	err = scan(&i.ID, &i.Mixed, &i.Class, &i.Message, &i.Place, &i.Status, &i.Regressed, &i.Count, &first, &last)
	i.FirstSeen, i.LastSeen = time.UnixMilli(first), time.UnixMilli(last)
	return i, err
}

func (i *Issues) Get(ctx context.Context, id int64) (Issue, error) {
	found, err := scanIssue(i.db.QueryRowContext(ctx, selectIssue, id).Scan)
	if errors.Is(err, sql.ErrNoRows) {
		return Issue{}, ErrNotFound
	}
	if err != nil {
		return Issue{}, fmt.Errorf("read issue %d: %w", id, err)
	}
	return found, nil
}

// Position is a place in the list of issues: that of the issue with these two. The empty one is before the first.
// An issue that happens again moves to the top, so a number of rows to pass over would leave some out.
type Position struct {
	LastSeen time.Time
	ID       int64
}

func (i Issue) Position() Position { return Position{i.LastSeen, i.ID} }

// List returns the issues with a status that come after a place in the list, the one that happened last first.
func (i *Issues) List(ctx context.Context, status Status, after Position, limit int) ([]Issue, error) {
	seen, id := after.LastSeen.UnixMilli(), after.ID
	if after == (Position{}) {
		seen, id = math.MaxInt64, math.MaxInt64
	}
	list, err := db.ReadAll(ctx, i.db, func(rows *sql.Rows) (Issue, error) { return scanIssue(rows.Scan) }, selectIssues, status, seen, id, limit)
	if err != nil {
		return nil, fmt.Errorf("read the %s issues: %w", status, err)
	}
	return list, nil
}

// Occurrences returns those that are kept, the newest first.
func (i *Issues) Occurrences(ctx context.Context, issue int64) ([]Occurrence, error) {
	list, err := db.ReadAll(ctx, i.db, scanOccurrence, selectOccurrences, issue)
	if err != nil {
		return nil, fmt.Errorf("read the occurrences of issue %d: %w", issue, err)
	}
	return list, nil
}

func scanOccurrence(rows *sql.Rows) (o Occurrence, err error) {
	var at int64
	var data []byte
	if err := rows.Scan(&o.MessageID, &o.Trace, &at, &data); err != nil {
		return o, err
	}
	o.Time = time.UnixMilli(at)
	err = json.Unmarshal(data, &o)
	return o, err
}

// Resolve marks an issue as solved at a time. An occurrence that begins later opens it again.
func (i *Issues) Resolve(ctx context.Context, id int64, at time.Time) error {
	result, err := i.db.ExecContext(ctx, "UPDATE issues SET status = 'resolved', resolved_at = ?, regressed = 0 WHERE id = ?", at.UnixMilli(), id)
	if err != nil {
		return fmt.Errorf("resolve issue %d: %w", id, err)
	}
	if n, err := result.RowsAffected(); err != nil || n == 0 {
		return errors.Join(err, ErrNotFound)
	}
	return nil
}
