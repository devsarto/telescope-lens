package alert

import (
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"
	"slices"
	"strings"
	"time"

	"lensd/internal/db"
)

// The names in the table state: "alert.connection." and its id; "alert.outbox.", the id of the connection, "." and the
// id of the issue, so that each issue waits once at most for each connection, or what a message is about; "alert.waiting." and the id of the
// connection, for how many issues are in its outbox: counting 1,000 rows for each new issue would hold up storing;
// "alert.result." and the id of the connection, for how sending went last; "alert.rules." and the id of the connection,
// for what it hears of and when: one without this row hears of everything; "alert.summary." and the id of the connection,
// for its next daily summary; "alert.counts." and the id of the connection, for how often each issue had happened at the last;
// "alert.task.", the id of the issue, "." and the id of the connection, for the task that was made. Those stay when the
// connection is removed, as the task does.
const (
	keyConnection = "alert.connection."
	inConnections = "key > 'alert.connection.' AND key < 'alert.connection/'" // / comes after .

	keyOutbox = "alert.outbox."
	inOutbox  = "key > 'alert.outbox.' || ?1 || '.' AND key < 'alert.outbox.' || ?1 || '/'"

	keyWaiting = "alert.waiting."
	inWaiting  = "key > 'alert.waiting.' AND key < 'alert.waiting/'"

	keyResult = "alert.result."

	keyTask = "alert.task."
	inTasks = "key > 'alert.task.' || ?1 || '.' AND key < 'alert.task.' || ?1 || '/'"

	keyRules = "alert.rules."

	keySummary = "alert.summary."
	keyCounts  = "alert.counts."

	// Each comes with its rules, so that deciding whom to tell takes one query.
	selectConnections = "SELECT substr(key, 18), value, (SELECT value FROM state AS r WHERE r.key = 'alert.rules.' || substr(c.key, 18)) FROM state AS c WHERE "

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

// readConnections returns them by name. What is inside a row is not looked at by SQLite: one that is damaged would make
// it fail for all.
func readConnections(ctx context.Context, from db.Querier) ([]stored, error) {
	all, err := db.ReadAll(ctx, from, func(rows *sql.Rows) (stored, error) {
		return scanConnection(rows.Scan)
	}, selectConnections+inConnections)
	if err != nil {
		return nil, fmt.Errorf("read the connections: %w", err)
	}
	slices.SortStableFunc(all, func(a, b stored) int { return strings.Compare(a.Name, b.Name) })
	return all, nil
}

func readConnection(ctx context.Context, from db.Querier, id string) (stored, error) {
	c, err := scanConnection(from.QueryRowContext(ctx, selectConnections+"key = ?", keyConnection+id).Scan)
	if errors.Is(err, sql.ErrNoRows) {
		return stored{}, ErrNoConnection
	}
	if err != nil {
		return stored{}, fmt.Errorf("read a connection: %w", err)
	}
	return c, nil
}

// scanConnection takes a row's Scan, of one row or of several.
func scanConnection(scan func(...any) error) (stored, error) {
	var id, row string
	var rules sql.NullString
	err := scan(&id, &row, &rules)
	c := parseConnection(id, row)
	if rules.Valid {
		c.rules = parseRules(rules.String)
	}
	return c, err
}

// parseRules makes all news, at any time, of rules that are damaged or from a newer lensd: too much is better than
// silence.
func parseRules(row string) storedRules {
	var r storedRules
	if err := json.Unmarshal([]byte(row), &r); err != nil {
		return storedRules{lost: true}
	}
	if _, err := r.checked(); err != nil {
		return storedRules{lost: true}
	}
	return r
}

func storeRules(ctx context.Context, tx *sql.Tx, id string, r storedRules) error {
	row, err := json.Marshal(r)
	if err != nil {
		return fmt.Errorf("write the rules of a connection as JSON: %w", err)
	}
	if _, err := tx.ExecContext(ctx, upsert, keyRules+id, string(row)); err != nil {
		return fmt.Errorf("store the rules of a connection: %w", err)
	}
	return nil
}

func parseConnection(id, row string) stored {
	var c stored
	if err := json.Unmarshal([]byte(row), &c); err != nil || c.Kind == "" {
		return stored{ID: id, row: row, damaged: true}
	}
	c.ID, c.row = id, row
	return c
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
	if _, err := tx.ExecContext(ctx, "DELETE FROM state WHERE key = ?", keyWaiting+id); err != nil {
		return fmt.Errorf("delete how many wait for a connection: %w", err)
	}
	if _, err := tx.ExecContext(ctx, "DELETE FROM state WHERE key = ?", keyRules+id); err != nil {
		return fmt.Errorf("delete the rules of a connection: %w", err)
	}
	if err := deleteTally(ctx, tx, id); err != nil {
		return err
	}
	return deleteResult(ctx, tx, id)
}

// result is how sending to a connection went, since it was added or changed. Times are unix milliseconds, 0 for never.
type result struct {
	Worked  int64  `json:"worked,omitzero"`   // the last time
	Failed  int64  `json:"failed,omitzero"`   // the first time after that
	Reason  string `json:"reason,omitzero"`   // of the last failure
	Missed  string `json:"missed,omitzero"`   // who did not get what was sent last, and why
	GivenUp int    `json:"given_up,omitzero"` // issues
}

// changeResult writes only when something has changed.
func changeResult(ctx context.Context, tx *sql.Tx, c stored, change func(result) result) error {
	before, err := readResult(ctx, tx, c.ID)
	if err != nil {
		return err
	}
	if after := change(before); after != before {
		return storeResult(ctx, tx, c, after)
	}
	return nil
}

// readResult takes a damaged row for none: it is only for people, and the next result replaces it.
func readResult(ctx context.Context, from db.Querier, connection string) (r result, err error) {
	var row string
	err = from.QueryRowContext(ctx, "SELECT value FROM state WHERE key = ?", keyResult+connection).Scan(&row)
	if err != nil && !errors.Is(err, sql.ErrNoRows) {
		return r, fmt.Errorf("read how a connection works: %w", err)
	}
	if json.Unmarshal([]byte(row), &r) != nil {
		return result{}, nil
	}
	return r, nil
}

// storeResult does nothing when the connection was removed or changed while it sent.
func storeResult(ctx context.Context, tx *sql.Tx, c stored, r result) error {
	row, err := json.Marshal(r)
	if err != nil {
		return fmt.Errorf("write how a connection works as JSON: %w", err)
	}
	_, err = tx.ExecContext(ctx, "INSERT INTO state SELECT ?, ? WHERE EXISTS (SELECT 1 FROM state WHERE key = ? AND value = ?) "+
		"ON CONFLICT DO UPDATE SET value = excluded.value", keyResult+c.ID, string(row), keyConnection+c.ID, c.row)
	if err != nil {
		return fmt.Errorf("store how a connection works: %w", err)
	}
	return nil
}

func deleteResult(ctx context.Context, tx *sql.Tx, connection string) error {
	if _, err := tx.ExecContext(ctx, "DELETE FROM state WHERE key = ?", keyResult+connection); err != nil {
		return fmt.Errorf("delete how a connection works: %w", err)
	}
	return nil
}

// note is one issue or one message in an outbox.
type note struct {
	Since   int64    `json:"since"` // unix milliseconds
	Issue   Issue    `json:"issue,omitzero"`
	Message *Message `json:"message,omitzero"`
	Heard   bool     `json:"heard,omitzero"` // one before this message was told that it is wrong
	row     string   // as it was read
}

func (n note) key(connection string) string {
	if n.Message != nil {
		return keyOutbox + connection + "." + n.Message.About
	}
	return fmt.Sprint(keyOutbox, connection, ".", n.Issue.ID)
}

func readWaiting(ctx context.Context, from db.Querier, connection string) (int, error) {
	return readNumber(ctx, from, "SELECT coalesce((SELECT CAST(value AS INTEGER) FROM state WHERE key = ?), 0)", keyWaiting+connection)
}

func readNumber(ctx context.Context, from db.Querier, query string, values ...any) (n int, err error) {
	if err := from.QueryRowContext(ctx, query, values...).Scan(&n); err != nil {
		return 0, fmt.Errorf("read how many alerts wait: %w", err)
	}
	return n, nil
}

func addWaiting(ctx context.Context, tx *sql.Tx, connection string, n int) error {
	if n == 0 { // such as when the connection was removed while it sent
		return nil
	}
	_, err := tx.ExecContext(ctx, "INSERT INTO state VALUES (?, ?) ON CONFLICT DO UPDATE SET value = value + excluded.value", keyWaiting+connection, n)
	if err != nil {
		return fmt.Errorf("count the waiting alerts: %w", err)
	}
	return nil
}

// put writes notes to the outbox of a connection as long as it has room, and returns how many had none. One that waits
// for the same issue is replaced: it was resolved and came back before anybody was told.
func put(ctx context.Context, tx *sql.Tx, connection string, notes []note) (over int, err error) {
	before, err := readWaiting(ctx, tx, connection)
	if err != nil {
		return 0, err
	}
	waiting := before
	for _, n := range notes {
		row, err := json.Marshal(n)
		if err != nil {
			return 0, fmt.Errorf("write an alert as JSON: %w", err)
		}
		replaced, err := change(ctx, tx, "UPDATE state SET value = ?2 WHERE key = ?1", n.key(connection), string(row))
		if err != nil {
			return 0, err
		}
		if replaced > 0 {
			continue
		}
		if waiting >= maxWaiting {
			over++
			continue
		}
		if _, err := change(ctx, tx, "INSERT INTO state VALUES (?1, ?2)", n.key(connection), string(row)); err != nil {
			return 0, err
		}
		waiting++
	}
	return over, addWaiting(ctx, tx, connection, waiting-before)
}

// putMessage has room always, as one about the same is replaced. That something is over is not told when nobody was told
// that it was there. One that still waits to say that it is over was only written because somebody was.
func putMessage(ctx context.Context, tx *sql.Tx, connection string, n note) error {
	var heard bool
	err := tx.QueryRowContext(ctx, "SELECT coalesce(value ->> '$.heard', 0) FROM state WHERE key = ?",
		n.key(connection)).Scan(&heard)
	if err != nil && !errors.Is(err, sql.ErrNoRows) {
		return fmt.Errorf("read a waiting message: %w", err)
	}
	gone, err := change(ctx, tx, "DELETE FROM state WHERE key = ?", n.key(connection))
	if err != nil {
		return err
	}
	if gone > 0 {
		n.Heard = heard
	}
	if n.Message.Good && gone > 0 && !heard {
		return addWaiting(ctx, tx, connection, -gone)
	}
	row, err := json.Marshal(n)
	if err != nil {
		return fmt.Errorf("write a message as JSON: %w", err)
	}
	if _, err := change(ctx, tx, "INSERT INTO state VALUES (?, ?)", n.key(connection), string(row)); err != nil {
		return err
	}
	return addWaiting(ctx, tx, connection, 1-gone)
}

// change runs a statement on the outbox, and returns how many rows it changed.
func change(ctx context.Context, tx *sql.Tx, statement string, values ...any) (int, error) {
	result, err := tx.ExecContext(ctx, statement, values...)
	if err != nil {
		return 0, fmt.Errorf("change the waiting alerts: %w", err)
	}
	n, err := result.RowsAffected()
	return int(n), err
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
func remove(ctx context.Context, store *sql.DB, connection string, notes []note, count string, noted []Sent) error {
	return inTransaction(ctx, store, func(tx *sql.Tx) error {
		gone := 0
		for _, n := range notes {
			deleted, err := change(ctx, tx, "DELETE FROM state WHERE key = ? AND value = ?", n.key(connection), n.row)
			if err != nil {
				return err
			}
			gone += deleted
		}
		if err := addWaiting(ctx, tx, connection, -gone); err != nil {
			return err
		}
		if err := storeSent(ctx, tx, time.Now(), noted); err != nil {
			return err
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
	waiting, err := readNumber(ctx, a.db, "SELECT coalesce(sum(CAST(value AS INTEGER)), 0) FROM state WHERE "+inWaiting)
	counts["alerts_waiting"] = int64(waiting)
	return counts, err
}

// readTasks returns the tasks of an issue by the id of their connection. In a row that is damaged nobody can read whether
// there is a task.
func readTasks(ctx context.Context, from db.Querier, issue int64) (map[string]storedTask, error) {
	tasks := map[string]storedTask{}
	_, err := db.ReadAll(ctx, from, func(rows *sql.Rows) (none struct{}, err error) {
		var key, row string
		if err := rows.Scan(&key, &row); err != nil {
			return none, err
		}
		var task storedTask
		if json.Unmarshal([]byte(row), &task) != nil {
			task = storedTask{State: TaskUnsure}
		}
		tasks[key[strings.LastIndex(key, ".")+1:]] = task
		return none, nil
	}, "SELECT key, value FROM state WHERE "+inTasks, fmt.Sprint(issue))
	if err != nil {
		return nil, fmt.Errorf("read the tasks of issue %d: %w", issue, err)
	}
	return tasks, nil
}

func storeTask(ctx context.Context, tx *sql.Tx, issue int64, connection string, task storedTask) error {
	row, err := json.Marshal(task)
	if err != nil {
		return fmt.Errorf("write a task as JSON: %w", err)
	}
	if _, err := tx.ExecContext(ctx, upsert, fmt.Sprint(keyTask, issue, ".", connection), string(row)); err != nil {
		return fmt.Errorf("store the task of issue %d: %w", issue, err)
	}
	return nil
}
