package trace

import (
	"cmp"
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"
	"math"
	"slices"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
)

// deleteAtOnce keeps each transaction short, so that storing goes on between them.
const deleteAtOnce = 100

// The kinds this package stores. Another feature has rows of other kinds in the same table.
const ours = "kind IN ('request', 'job', 'command', 'cron')"

var ErrNotFound = errors.New("no such message, or it was deleted because of its age")

func insert(ctx context.Context, tx *sql.Tx, e event.Event) error {
	// Fields without a value are left out, as the message format does.
	data, err := json.Marshal(e, json.OmitZeroStructFields(true))
	if err != nil {
		return fmt.Errorf("write %s %s as JSON: %w", e.Kind, e.ID, err)
	}
	_, err = tx.ExecContext(ctx, "INSERT INTO events (kind, message_id, trace, time, data) VALUES (?, ?, nullif(?, ''), ?, ?)",
		string(e.Kind), e.ID, e.Trace, e.Time, string(data))
	if err != nil {
		return fmt.Errorf("store %s %s: %w", e.Kind, e.ID, err)
	}
	return nil
}

const (
	selectByID = "SELECT data FROM events WHERE message_id = ? AND " + ours
	// The + keeps SQLite away from the index on kind and time: it would read every message there is.
	selectByTrace = withoutLists + "WHERE id IN (SELECT id FROM events WHERE trace = ? AND +" + ours + " ORDER BY abs(time - ?) LIMIT ?) ORDER BY time, id"
	selectBefore  = withoutLists + "WHERE id IN (SELECT id FROM events WHERE trace = ? AND +" + ours + " AND time <= ? ORDER BY time DESC, id DESC LIMIT ?) ORDER BY time DESC, id DESC"
	// Several messages at once are for a list, and these three can be most of a megabyte in each.
	withoutLists = "SELECT json_remove(data, '$.queries', '$.timeline', '$.input') FROM events "
)

// Get returns one message as JSON. A field that is not there is 0, false or empty.
func (t *Trace) Get(ctx context.Context, id string) ([]byte, error) {
	var data []byte
	err := t.db.QueryRowContext(ctx, selectByID, id).Scan(&data)
	if errors.Is(err, sql.ErrNoRows) {
		return nil, ErrNotFound
	}
	if err != nil {
		return nil, fmt.Errorf("read message %s: %w", id, err)
	}
	return data, nil
}

// ByTrace returns the messages of one trace as JSON, the first to begin first: the request behind an error
// in a browser, and the jobs that request started. There is none when they were deleted because of their age. When there
// are more than limit, those nearest to a time: a page that stays open has one trace for all it does. They come
// without queries, timeline and input; Get has them.
func (t *Trace) ByTrace(ctx context.Context, trace string, near time.Time, limit int) ([][]byte, error) {
	return t.readTrace(ctx, selectByTrace, trace, near, limit)
}

// Before is ByTrace for the messages that began up to a time, the last to begin first.
func (t *Trace) Before(ctx context.Context, trace string, at time.Time, limit int) ([][]byte, error) {
	return t.readTrace(ctx, selectBefore, trace, at, limit)
}

func (t *Trace) readTrace(ctx context.Context, query, trace string, at time.Time, limit int) ([][]byte, error) {
	messages, err := db.ReadAll(ctx, t.db, func(rows *sql.Rows) (data []byte, err error) {
		err = rows.Scan(&data)
		return data, err
	}, query, trace, at.UnixMilli(), limit)
	if err != nil {
		return nil, fmt.Errorf("read trace %s: %w", trace, err)
	}
	return messages, nil
}

// selectNewest is read only as far as its reader wants, and has only what a search looks at: the rest of a summary takes
// five times as long, so selectSummaries has that for what was found.
const (
	selectNewest = `SELECT id, time, coalesce(data->>'ms', 0) AS ms, (? = '' OR data->>'name' = ?) AND (NOT ? OR data->>'outcome' = 'failed') AND coalesce(data->>'ms', 0) >= ?,
			coalesce(data->>'name', ''), coalesce(data->>'path', ''), coalesce(data->>'user', '')
		FROM events WHERE kind = ? AND (time, id) < (?, ?) AND time >= ? ORDER BY time DESC, id DESC LIMIT ?`
	selectSummaries = `SELECT id, time, message_id,
			json_object('name', data->>'name', 'path', data->>'path', 'outcome', data->>'outcome', 'status', data->>'status', 'ms', data->>'ms',
				'user', data->>'user', 'queries', (SELECT sum(value->>'n') FROM json_each(data, '$.queries')), 'errors', json_array_length(data, '$.errors'),
				'memory_mb', iif(json_type(data, '$.facts.memory_mb') IN ('integer', 'real'), data->>'$.facts.memory_mb', 0),
				'details_dropped', json(iif(data->>'details_dropped', 'true', 'false')))
		FROM events WHERE id IN (SELECT value FROM json_each(?)) ORDER BY time DESC, id DESC`
)

// Summary is one line about a message.
type Summary struct {
	Position
	MessageID string        `json:"-"`
	Name      string        `json:"name"`
	Path      string        `json:"path"`
	Outcome   event.Outcome `json:"outcome"`
	Status    int           `json:"status"`
	Ms        float64       `json:"ms"`
	User      string        `json:"user"`
	Queries   int64         `json:"queries"` // how many ran
	Errors    int           `json:"errors"`
	MemoryMB  float64       `json:"memory_mb"` // 0 when nobody measured it
	// DetailsDropped says that there can have been more queries and errors: see event.Event.
	DetailsDropped bool `json:"details_dropped"`
}

// Position is a place among the messages of a kind, in order of time. The empty one is before the newest.
type Position struct {
	Time time.Time `json:"-"`
	ID   int64     `json:"-"` // of the row
}

// Search says which messages Newest and Slowest look for. An empty Name is any.
type Search struct {
	Kind   event.Kind
	Name   string
	Failed bool
	FromMs float64  // took this long or longer
	Words  db.Words // in its name, its path or its user
	After  Position
	Since  time.Time // the zero time is all there is
	Limit  int
	Within time.Duration
}

// Found is what Newest or Slowest found.
type Found struct {
	List   []Summary
	Older  Position // where to go on; empty when there is nothing older
	Looked int64
	// Matched is how many of those it looked at were like this: Newest stops when its list is full.
	Matched int
	Cut     bool // it stopped before the list was full, and can have missed older ones
}

// Newest returns messages of one kind, the one that began last first. Nothing but the time has an index, so for a search
// that finds little it would read everything there is: it stops after maxLooked messages or some time.
func (t *Trace) Newest(ctx context.Context, s Search) (Found, error) {
	found, err := t.look(ctx, s, s.Limit)
	if err != nil {
		return Found{}, err
	}
	return t.found(ctx, found)
}

// Slowest returns those that took the longest, the slowest first. It compares the newest ones, as far as Newest would look
// for one that is not there: when it was Cut, an older one can have taken longer.
func (t *Trace) Slowest(ctx context.Context, s Search) (Found, error) {
	found, err := t.look(ctx, s, t.maxLooked+1) // more than it looks at, so nothing else ends it
	if err != nil {
		return Found{}, err
	}
	matched := len(found.List)
	slices.SortStableFunc(found.List, func(a, b match) int { return cmp.Compare(b.ms, a.ms) })
	found.List = found.List[:min(s.Limit, len(found.List))]
	f, err := t.found(ctx, found)
	f.Matched = matched
	slices.SortStableFunc(f.List, func(a, b Summary) int { return cmp.Compare(b.Ms, a.Ms) })
	return f, err
}

// match is a message that a search found, before the rest of it is read.
type match struct {
	Position
	ms float64
}

func (t *Trace) look(ctx context.Context, s Search, most int) (db.Looked[match], error) {
	before, id := s.After.Time.UnixMilli(), s.After.ID
	if s.After == (Position{}) {
		before, id = math.MaxInt64, math.MaxInt64
	}
	found, err := db.Look(ctx, t.db, db.Stop{Found: most, Looked: t.maxLooked, Looking: s.Within}, func(rows *sql.Rows) (m match, matches bool, err error) {
		var at int64
		var name, path, user string
		err = rows.Scan(&m.ID, &at, &m.ms, &matches, &name, &path, &user)
		m.Time = time.UnixMilli(at)
		return m, matches && s.Words.In(name, path, user), err
	}, selectNewest, s.Name, s.Name, s.Failed, s.FromMs, string(s.Kind), before, id, s.Since.UnixMilli())
	if err != nil {
		return found, fmt.Errorf("look through the newest of %s: %w", s.Kind, err)
	}
	return found, nil
}

func (t *Trace) found(ctx context.Context, found db.Looked[match]) (f Found, err error) {
	f = Found{Older: found.Older.Position, Looked: found.Looked, Matched: len(found.List), Cut: found.Cut}
	if len(found.List) > 0 {
		f.List, err = t.summaries(ctx, found.List)
	}
	return f, err
}

// summaries leaves out a message that was deleted in this moment.
func (t *Trace) summaries(ctx context.Context, of []match) ([]Summary, error) {
	ids := make([]int64, len(of))
	for i, one := range of {
		ids[i] = one.ID
	}
	list, err := json.Marshal(ids)
	if err != nil {
		return nil, err
	}
	summaries, err := db.ReadAll(ctx, t.db, scanSummary, selectSummaries, string(list))
	if err != nil {
		return nil, fmt.Errorf("read what was found: %w", err)
	}
	return summaries, nil
}

func scanSummary(rows *sql.Rows) (s Summary, err error) {
	var at int64
	var data []byte
	if err := rows.Scan(&s.ID, &at, &s.MessageID, &data); err != nil {
		return s, err
	}
	s.Time = time.UnixMilli(at)
	return s, json.Unmarshal(data, &s)
}

const selectOldest = "SELECT time FROM events WHERE kind = ? ORDER BY time LIMIT 1"

// Oldest returns when the oldest message of a kind began that is still kept. ok is false when there is none.
func (t *Trace) Oldest(ctx context.Context, kind event.Kind) (at time.Time, ok bool, err error) {
	var ms int64
	err = t.db.QueryRowContext(ctx, selectOldest, string(kind)).Scan(&ms)
	if errors.Is(err, sql.ErrNoRows) {
		return at, false, nil
	}
	if err != nil {
		return at, false, fmt.Errorf("read the oldest %s: %w", kind, err)
	}
	return time.UnixMilli(ms), true, nil
}

// selectLast asks for each kind apart: for all together SQLite would read every message there is.
const selectLast = `SELECT coalesce(max((SELECT max(time) FROM events WHERE kind = kinds.column1)), 0)
	FROM (VALUES ('request'), ('job'), ('command'), ('cron')) AS kinds`

// Last returns when the newest message began. ok is false when there is none.
func (t *Trace) Last(ctx context.Context) (at time.Time, ok bool, err error) {
	var ms int64
	if err := t.db.QueryRowContext(ctx, selectLast).Scan(&ms); err != nil {
		return at, false, fmt.Errorf("read the time of the last message: %w", err)
	}
	return time.UnixMilli(ms), ms > 0, nil
}

// deleteOldest asks for each kind on its own: the index has them in order of time only within a kind.
const (
	olderOf      = "SELECT id, time FROM events WHERE time < ? AND kind = "
	deleteOldest = "DELETE FROM events WHERE id IN (SELECT id FROM (" +
		olderOf + "'request' UNION ALL " + olderOf + "'job' UNION ALL " + olderOf + "'command' UNION ALL " + olderOf + "'cron'" +
		" ORDER BY time LIMIT ?))"
)

// DeleteOld deletes some of the messages that began before a time, the oldest first. It returns false when there
// are none left.
func (t *Trace) DeleteOld(ctx context.Context, before time.Time) (some bool, err error) {
	limit := before.UnixMilli()
	result, err := t.db.ExecContext(ctx, deleteOldest, limit, limit, limit, limit, deleteAtOnce)
	if err != nil {
		return false, fmt.Errorf("delete old messages: %w", err)
	}
	n, err := result.RowsAffected()
	return n > 0, err
}

const selectKept = "SELECT message_id FROM events WHERE message_id IN (SELECT value FROM json_each(?)) AND +" + ours

// Kept says which of some messages are still here.
func (t *Trace) Kept(ctx context.Context, ids []string) (map[string]bool, error) {
	list, err := json.Marshal(ids)
	if err != nil {
		return nil, err
	}
	found, err := db.ReadAll(ctx, t.db, func(rows *sql.Rows) (id string, err error) {
		err = rows.Scan(&id)
		return id, err
	}, selectKept, string(list))
	if err != nil {
		return nil, fmt.Errorf("look which messages are kept: %w", err)
	}
	kept := map[string]bool{}
	for _, id := range found {
		kept[id] = true
	}
	return kept, nil
}
