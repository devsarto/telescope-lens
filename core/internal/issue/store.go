package issue

import (
	"cmp"
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"
	"math"
	"slices"
	"strings"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
)

var ErrNotFound = errors.New("no such issue")

// issueColumns are what scanIssue reads.
const issueColumns = `id, mixed, class, message, place, status, regressed, count, first_seen, last_seen,
	level, culprit, source, handled, environment, last_release, first_release, users, coalesce(regressed_at, 0), regressions,
	coalesce(resolved_at, 0), resolved_by, resolved_in, next_release, assignee, snooze, activity`

// openAgain is for an error that began after the issue was resolved: messages can arrive late. A mixed issue has not
// regressed then: it can be another error. Its environments begin again, so that it is news in each of them once more.
// One that was resolved for the next release stays so in the release that had it.
const openAgain = `UPDATE issues SET status = 'open', regressed = NOT mixed, environments = '[]', next_release = 0,
		regressed_at = iif(mixed, regressed_at, ?), regressed_in = iif(mixed, regressed_in, ?), regressions = regressions + NOT mixed
	WHERE fingerprint = ? AND status = 'resolved' AND resolved_at < ? AND NOT (next_release AND resolved_in = ?)`

// In DO UPDATE a name alone is the value from before this statement. The text changes only when this one is newer. The
// environments stay as they were and come back, so that looking whether there is another one takes no query.
// An id is never used twice, also not when the issue with the highest one was deleted: numbers, explanations, tasks and
// links belong to it.
const upsertIssue = `INSERT INTO issues (id, fingerprint, spot, mixed, class, message, place, count, first_seen, last_seen, environments,
		level, culprit, source, handled, environment, last_release, first_release)
	VALUES (1 + max((SELECT coalesce(max(id), 0) FROM issues), coalesce((SELECT value FROM state WHERE key = '` + keyLast + `'), 0)),
		?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
	ON CONFLICT (fingerprint) DO UPDATE SET
		count      = count + excluded.count,
		message    = iif(excluded.last_seen >= last_seen, excluded.message, message),
		place      = iif(excluded.last_seen >= last_seen, excluded.place, place),
		culprit      = iif(excluded.last_seen >= last_seen, excluded.culprit, culprit),
		source       = iif(excluded.last_seen >= last_seen, excluded.source, source),
		handled      = iif(excluded.last_seen >= last_seen, excluded.handled, handled),
		environment  = iif(excluded.last_seen >= last_seen, excluded.environment, environment),
		last_release = iif(excluded.last_seen >= last_seen, excluded.last_release, last_release),
		first_release = iif(excluded.first_seen < first_seen, excluded.first_release, first_release),
		first_seen = min(first_seen, excluded.first_seen),
		last_seen  = max(last_seen, excluded.last_seen)
	RETURNING ` + issueColumns + ", environments"

// selectRoom says whether the issue is there already, and whether its spot has room for one more.
const selectRoom = `SELECT EXISTS (SELECT 1 FROM issues WHERE fingerprint = ?), (SELECT count(*) FROM issues WHERE spot = ?) < ?`

func roomFor(ctx context.Context, tx *sql.Tx, g *issueGroup) (isThere, hasRoom bool, err error) {
	if err := tx.QueryRowContext(ctx, selectRoom, g.fingerprint, g.spot, maxAtSpot).Scan(&isThere, &hasRoom); err != nil {
		return false, false, fmt.Errorf("look for the issue of message %s: %w", g.last().in.ID, err)
	}
	return isThere, hasRoom, nil
}

// saved is an issue after a batch was added to it.
type saved struct {
	Issue
	cameBack bool     // it was resolved until now
	resolved int64    // when that was the last time, in unix milliseconds; 0: never, or a person took it back
	before   []string // see News
}

func save(ctx context.Context, tx *sql.Tx, g *issueGroup) (s saved, err error) {
	last := g.last()
	e := last.errors[0]
	result, err := tx.ExecContext(ctx, openAgain, last.in.Time, last.in.App.Release, g.fingerprint, last.in.Time, last.in.App.Release)
	if err != nil {
		return s, fmt.Errorf("open the issue of message %s again: %w", last.in.ID, err)
	}
	opened, err := result.RowsAffected()
	if err != nil {
		return s, err
	}
	s.cameBack = opened > 0
	these, err := json.Marshal(withEnvironments(nil, g.happenings))
	if err != nil {
		return s, fmt.Errorf("write the environments of message %s as JSON: %w", last.in.ID, err)
	}
	row := tx.QueryRowContext(ctx, upsertIssue, g.fingerprint, g.spot, g.mixed, e.Class, e.Message, place(e),
		len(g.happenings), g.first().in.Time, last.in.Time, string(these),
		levelOf(e), last.in.Name, last.source(), last.isHandled(), last.in.App.Environment, last.in.App.Release, g.first().in.App.Release)
	var noted sql.NullString
	s.Issue, err = scanIssue(func(into ...any) error { return row.Scan(append(into, &noted)...) })
	if err != nil {
		return s, fmt.Errorf("store the issue of message %s: %w", last.in.ID, err)
	}
	if !s.ResolvedAt.IsZero() {
		s.resolved = s.ResolvedAt.UnixMilli()
	}
	if s.cameBack && s.Regressed {
		if err := noteReturn(ctx, tx, s.ID, last.in); err != nil {
			return s, err
		}
	}
	if noted.Valid && noted.String != string(these) {
		s.before, err = noteEnvironments(ctx, tx, s.ID, noted.String, g.after(s.resolved))
	}
	return s, err
}

func noteReturn(ctx context.Context, tx *sql.Tx, id int64, in *event.Event) error {
	return edit(ctx, tx, id, time.UnixMilli(in.Time), func(*Issue) Entry {
		return Entry{Action: "regressed", Data: map[string]any{"release": in.App.Release}}
	})
}

// noteEnvironments adds those of the list to the noted ones of an issue, and returns what was noted when one is added.
func noteEnvironments(ctx context.Context, tx *sql.Tx, issue int64, noted string, list []happening) (before []string, err error) {
	if json.Unmarshal([]byte(noted), &before) != nil {
		return nil, nil // damaged, so as for one that has none: it must not stop an error from being stored
	}
	all := withEnvironments(slices.Clone(before), list)
	if len(all) == len(before) {
		return nil, nil
	}
	row, err := json.Marshal(all)
	if err != nil {
		return nil, fmt.Errorf("write the environments of issue %d as JSON: %w", issue, err)
	}
	if _, err := tx.ExecContext(ctx, "UPDATE issues SET environments = ? WHERE id = ?", string(row), issue); err != nil {
		return nil, fmt.Errorf("note the environments of issue %d: %w", issue, err)
	}
	return before, nil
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
	issueFields  = "SELECT " + issueColumns + " FROM issues "
	selectIssue  = issueFields + "WHERE id = ?"
	selectIssues = issueFields + "WHERE status = ? AND (last_seen, id) < (?, ?) ORDER BY last_seen DESC, id DESC LIMIT ?"

	occurrenceFields  = "SELECT id, issue_id, message_id, coalesce(trace, ''), time, data FROM events "
	selectOccurrences = occurrenceFields + "WHERE issue_id = ? ORDER BY time DESC, id DESC"
	selectOccurrence  = occurrenceFields + "WHERE id = ? AND issue_id = ?"
	isError           = "(SELECT source FROM issues WHERE issues.id = issue_id) IS NOT 'performance'"
	// The + keeps SQLite away from the index on kind and time, which has far more rows than one trace.
	selectByTrace   = occurrenceFields + "WHERE id IN (SELECT id FROM events WHERE trace = ? AND +kind = 'occurrence' AND " + isError + " ORDER BY abs(time - ?) LIMIT ?) ORDER BY time, id"
	selectByMessage = occurrenceFields + "WHERE message_id = ? AND +issue_id IS NOT NULL ORDER BY id"
	countByTrace    = "SELECT count(*) FROM (SELECT 1 FROM events WHERE trace = ? AND +kind = 'occurrence' AND " + isError + " LIMIT ?)"
	selectKept      = "SELECT id FROM events WHERE issue_id = ? ORDER BY time DESC, id DESC LIMIT ?"
)

// scanIssue takes a row's Scan, of one row or of several.
func scanIssue(scan func(...any) error) (i Issue, err error) {
	var first, last, regressed, resolved int64
	var snooze, activity []byte
	err = scan(&i.ID, &i.Mixed, &i.Class, &i.Message, &i.Place, &i.Status, &i.Regressed, &i.Count, &first, &last,
		&i.Level, &i.Culprit, &i.Source, &i.Handled, &i.Environment, &i.LastRelease, &i.FirstRelease, &i.Users, &regressed, &i.Regressions,
		&resolved, &i.ResolvedBy, &i.ResolvedIn, &i.NextRelease, &i.Assignee, &snooze, &activity)
	if err != nil {
		return i, err
	}
	i.FirstSeen, i.LastSeen, i.RegressedAt, i.ResolvedAt = time.UnixMilli(first), time.UnixMilli(last), timeOf(regressed), timeOf(resolved)
	i.readPeople(snooze, activity)
	return i, nil
}

func timeOf(milliseconds int64) (t time.Time) {
	if milliseconds > 0 {
		t = time.UnixMilli(milliseconds)
	}
	return t
}

var logLevels = []string{"debug", "info", "notice", "warning", "error", "critical", "alert", "emergency"}

// levelOf goes by the classes that PHP and Symfony give to what ends the process. A line in the log has its own level.
func levelOf(e event.Error) string {
	if level, ok := strings.CutPrefix(e.Class, classLogged); ok && slices.Contains(logLevels, level) {
		return level
	}
	if strings.HasPrefix(e.Class, classPrefix) {
		return "warning"
	}
	if strings.HasSuffix(e.Class, "FatalError") || strings.HasSuffix(e.Class, "OutOfMemoryError") || strings.HasSuffix(e.Class, "ParseError") {
		return "fatal"
	}
	return "error"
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

func (p Position) values() (seen, id int64) {
	if p == (Position{}) {
		return math.MaxInt64, math.MaxInt64
	}
	return p.LastSeen.UnixMilli(), p.ID
}

// List returns the issues with a status that come after a place in the list, the one that happened last first.
func (i *Issues) List(ctx context.Context, status Status, after Position, limit int) ([]Issue, error) {
	seen, id := after.values()
	list, err := db.ReadAll(ctx, i.db, func(rows *sql.Rows) (Issue, error) { return scanIssue(rows.Scan) }, selectIssues, status, seen, id, limit)
	if err != nil {
		return nil, fmt.Errorf("read the %s issues: %w", status, err)
	}
	return list, nil
}

// selectBoth has the issues of each status in the order of the index, and puts them together without sorting.
const (
	selectBoth  = selectAfter + "'open' UNION ALL " + selectAfter + "'resolved'" + newestFirst
	selectOne   = selectAfter + "?" + newestFirst
	selectAfter = "SELECT " + issueColumns + ", environments FROM issues WHERE (last_seen, id) < (?, ?) AND last_seen >= ? AND status = "
	newestFirst = " ORDER BY last_seen DESC, id DESC LIMIT ?"
)

// Search says which issues Find looks for. What is empty limits nothing.
type Search struct {
	Words       db.Words // in its class, message or place
	Status      Status
	Since       time.Time // it happened since then
	New         bool      // and never before
	Environment string    // it happened there since it was new or came back. Not found when Lens does not know where
	After       Position
	Limit       int
	Within      time.Duration
}

// Find returns open and resolved issues, the one that happened last first. Only status and time have an index, so it stops
// after maxLooked issues or some time.
func (i *Issues) Find(ctx context.Context, s Search) (db.Looked[Issue], error) {
	seen, id := s.After.values()
	query, values := selectBoth, []any{seen, id, s.Since.UnixMilli(), seen, id, s.Since.UnixMilli()}
	if s.Status != "" {
		query, values = selectOne, append(values[:3], s.Status)
	}
	found, err := db.Look(ctx, i.db, db.Stop{Found: s.Limit, Looked: maxLooked, Looking: s.Within}, func(rows *sql.Rows) (Issue, bool, error) {
		var noted sql.NullString
		one, err := scanIssue(func(into ...any) error { return rows.Scan(append(into, &noted)...) })
		matches := s.Words.In(one.Class, one.Message, one.Place) && !(s.New && one.FirstSeen.Before(s.Since)) && s.isIn(noted.String)
		return one, matches, err
	}, query, values...)
	if err != nil {
		return found, fmt.Errorf("look for issues: %w", err)
	}
	return found, nil
}

// isIn takes the noted environments of an issue.
func (s Search) isIn(noted string) bool {
	if s.Environment == "" {
		return true
	}
	var names []string
	return json.Unmarshal([]byte(noted), &names) == nil && hasName(names, s.Environment)
}

// Occurrences returns those that are kept, the newest first.
func (i *Issues) Occurrences(ctx context.Context, issue int64) ([]Occurrence, error) {
	list, err := db.ReadAll(ctx, i.db, scanOccurrences, selectOccurrences, issue)
	if err != nil {
		return nil, fmt.Errorf("read the occurrences of issue %d: %w", issue, err)
	}
	return list, nil
}

// Change is what was stored since there were fewer errors.
type Change struct {
	New, Open int64           // issues
	Most      []Often         // those that came most often, the first one most
	Counts    map[int64]int64 // how often each issue happened until now, by its id, for the next time
}

type Often struct {
	Issue Issue
	Times int64
}

// ChangeSince compares all issues with their counts of before. It goes by what was stored and not by when that happened,
// and needs no occurrences, of which only some are kept. An issue that was merged into another one since then took its
// count there, and what it had before is not new.
func ChangeSince(ctx context.Context, from db.Querier, before map[int64]int64, most int) (Change, error) {
	c := Change{Counts: map[int64]int64{}}
	type more struct{ id, times int64 }
	brought := map[int64]int64{}
	if _, err := db.ReadAll(ctx, from, func(rows *sql.Rows) (_ struct{}, err error) {
		var id, into int64
		err = rows.Scan(&id, &into)
		brought[into] += before[id]
		return struct{}{}, err
	}, selectMerged); err != nil {
		return c, fmt.Errorf("read which issues were merged: %w", err)
	}
	list, err := db.ReadAll(ctx, from, func(rows *sql.Rows) (m more, err error) {
		var count int64
		var open bool
		err = rows.Scan(&m.id, &count, &open)
		old, known := before[m.id]
		if !known {
			c.New++
		}
		if open {
			c.Open++
		}
		c.Counts[m.id], m.times = count, count-old-brought[m.id]
		return m, err
	}, "SELECT id, count, status = 'open' FROM issues")
	if err != nil {
		return c, fmt.Errorf("count all issues: %w", err)
	}
	slices.SortFunc(list, func(a, b more) int { return cmp.Or(cmp.Compare(b.times, a.times), cmp.Compare(b.id, a.id)) })
	for _, m := range list[:min(most, len(list))] {
		if m.times <= 0 {
			break
		}
		one, err := scanIssue(from.QueryRowContext(ctx, selectIssue, m.id).Scan)
		if err != nil {
			return c, fmt.Errorf("read issue %d: %w", m.id, err)
		}
		c.Most = append(c.Most, Often{one, m.times})
	}
	return c, nil
}

// Kept returns the ids of the occurrences that are kept, the newest first.
func (i *Issues) Kept(ctx context.Context, issue int64) ([]int64, error) {
	ids, err := db.ReadAll(ctx, i.db, func(rows *sql.Rows) (id int64, err error) {
		err = rows.Scan(&id)
		return id, err
	}, selectKept, issue, keepOccurrences)
	if err != nil {
		return nil, fmt.Errorf("read which occurrences of issue %d are kept: %w", issue, err)
	}
	return ids, nil
}

func (i *Issues) Occurrence(ctx context.Context, issue, id int64) (Occurrence, error) {
	o, err := scanOccurrence(i.db.QueryRowContext(ctx, selectOccurrence, id, issue).Scan)
	if errors.Is(err, sql.ErrNoRows) {
		return Occurrence{}, ErrNotFound
	}
	if err != nil {
		return Occurrence{}, fmt.Errorf("read occurrence %d: %w", id, err)
	}
	return o, nil
}

// ByTrace returns the errors of one trace, of any issue, in the order they happened. What was only slow is none. When there are more than
// limit, those nearest to a time: a page that stays open has one trace for all it does.
func (i *Issues) ByTrace(ctx context.Context, trace string, near time.Time, limit int) ([]Occurrence, error) {
	list, err := db.ReadAll(ctx, i.db, scanOccurrences, selectByTrace, trace, near.UnixMilli(), limit)
	if err != nil {
		return nil, fmt.Errorf("read the occurrences of trace %s: %w", trace, err)
	}
	return list, nil
}

// ByMessage returns the occurrences that came in one message, in its order.
func (i *Issues) ByMessage(ctx context.Context, message string) ([]Occurrence, error) {
	list, err := db.ReadAll(ctx, i.db, scanOccurrences, selectByMessage, message)
	if err != nil {
		return nil, fmt.Errorf("read the occurrences of message %s: %w", message, err)
	}
	return list, nil
}

// CountByTrace says how many a trace has of what ByTrace returns. It does not count further than atMost.
func (i *Issues) CountByTrace(ctx context.Context, trace string, atMost int) (n int, err error) {
	if err := i.db.QueryRowContext(ctx, countByTrace, trace, atMost).Scan(&n); err != nil {
		return 0, fmt.Errorf("count the occurrences of trace %s: %w", trace, err)
	}
	return n, nil
}

// selectOfError prefers the error's own issue: the mixed one of its spot takes only what had no room. The id of the
// occurrence is 0 when that is not kept any more.
const selectOfError = `SELECT id, coalesce((SELECT events.id FROM events WHERE message_id = ? AND +issue_id = issues.id LIMIT 1), 0)
	FROM issues WHERE fingerprint IN (?, ?) OR id = (SELECT value->>'issue' FROM state WHERE key = ?) ORDER BY mixed LIMIT 1`

// Member is an error of a message, with those that led to it, and where it was counted.
type Member struct {
	Errors     []event.Error
	IssueID    int64 // 0 when it has no issue
	Occurrence int64 // 0 when it is not kept: of an issue that happens often only the newest are
}

// OfMessage returns the errors of a message with their issues, in the order of the message.
func (i *Issues) OfMessage(ctx context.Context, e event.Event) ([]Member, error) {
	var members []Member
	for _, h := range happenings(&e) {
		m := Member{Errors: h.errors}
		print, spot := fingerprint(h.errors[0], withoutValues(h.errors[0].Message))
		err := i.db.QueryRowContext(ctx, selectOfError, e.ID, print, restOf(spot), keyFolded+print).Scan(&m.IssueID, &m.Occurrence)
		if err != nil && !errors.Is(err, sql.ErrNoRows) {
			return nil, fmt.Errorf("look for the issues of message %s: %w", e.ID, err)
		}
		members = append(members, m)
	}
	return members, nil
}

func scanOccurrences(rows *sql.Rows) (Occurrence, error) { return scanOccurrence(rows.Scan) }

// scanOccurrence takes a row's Scan, of one row or of several.
func scanOccurrence(scan func(...any) error) (o Occurrence, err error) {
	var at int64
	var data []byte
	if err := scan(&o.ID, &o.IssueID, &o.MessageID, &o.Trace, &at, &data); err != nil {
		return o, err
	}
	o.Time = time.UnixMilli(at)
	err = json.Unmarshal(data, &o)
	return o, err
}
