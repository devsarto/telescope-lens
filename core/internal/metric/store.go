package metric

import (
	"cmp"
	"context"
	"database/sql"
	"errors"
	"fmt"
	"slices"
	"time"

	"lensd/internal/db"
)

// update adds to a name the hour already has. It returns false when it does not have it.
func update(ctx context.Context, tx *sql.Tx, k key, n Numbers) (known bool, err error) {
	result, err := tx.ExecContext(ctx, `UPDATE metrics SET count = count + ?, failed = failed + ?, total_ms = total_ms + ?, max_ms = max(max_ms, ?),
		extra = extra + ?, times = add_times(times, ?), place = coalesce(nullif(?, ''), place), connection = coalesce(nullif(?, ''), connection)
		WHERE kind = ? AND hour = ? AND key = ?`,
		n.Count, n.Failed, n.TotalMs, n.MaxMs, n.Extra, n.Times.pack(), n.Place, n.Connection, k.kind, k.hour, k.name)
	if err != nil {
		return false, fmt.Errorf("count %s %.100q: %w", k.kind, k.name, err)
	}
	rows, err := result.RowsAffected()
	return rows > 0, err
}

func insert(ctx context.Context, tx *sql.Tx, k key, n Numbers) error {
	_, err := tx.ExecContext(ctx, "INSERT INTO metrics (kind, hour, key, count, failed, total_ms, max_ms, extra, times, place, connection) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
		k.kind, k.hour, k.name, n.Count, n.Failed, n.TotalMs, n.MaxMs, n.Extra, n.Times.pack(), n.Place, n.Connection)
	if err != nil {
		return fmt.Errorf("count %s %.100q: %w", k.kind, k.name, err)
	}
	return nil
}

func countNames(ctx context.Context, tx *sql.Tx, p page) (n int, err error) {
	err = tx.QueryRowContext(ctx, "SELECT count(*) FROM metrics WHERE kind = ? AND hour = ?", p.kind, p.hour).Scan(&n)
	if err != nil {
		return 0, fmt.Errorf("count the names of %s: %w", p.kind, err)
	}
	return n, nil
}

// A row of a whole day belongs to every range that touches the day. inRange takes the kind, the day and the
// hour in which the range begins, and its end.
const (
	inRange = "WHERE kind = ? AND hour >= ? AND (hour >= ? OR hour < (" + selectDaysUntil + ")) AND hour < ?"
	// In the order of the table, so SQLite has nothing to sort: it would write a month of hours to a file for that.
	selectRuns = `SELECT key, count, failed, total_ms, max_ms, extra, times, place, connection FROM metrics
		` + inRange + ` ORDER BY hour DESC`
	selectFirst = "SELECT hour FROM metrics WHERE kind = ? ORDER BY hour LIMIT 1"
	// selectLastLike reads back from a time until there is one.
	selectLastLike = `SELECT hour, hour < (` + selectDaysUntil + `) FROM metrics
		WHERE kind = ? AND hour < ? AND (? = '' OR key = ?) AND failed >= ? AND max_ms >= ? ORDER BY hour DESC LIMIT 1`
	selectHours = `SELECT hour, hour < (` + selectDaysUntil + `), count, failed, total_ms, max_ms, extra, times FROM metrics
		` + inRange + ` AND key = ? ORDER BY hour`
)

type Named struct {
	Name string
	Numbers
}

// Order is what Names puts first: the highest of these numbers.
type Order string

const (
	ByTotal   Order = "total"
	ByCount   Order = "runs"
	ByFailed  Order = "failures"
	BySlowest Order = "slowest"
)

// Names is a part of the names of a kind, and what it is a part of.
type Names struct {
	List   []Named
	All    int   // how many names there are
	Count  int64 // of all names together, as Failed
	Failed int64
	From   time.Time // where the numbers really begin: see Began
	Day    bool
	Rest   bool // some names were counted together as Rest, so others can have had more than they say
}

// Names returns the first names of a kind in an order, from the hour of from up to to. Of what is older than
// keepHours it counts whole days.
func (m *Metrics) Names(ctx context.Context, kind string, from, to time.Time, order Order, limit int) (n Names, err error) {
	if n.From, n.Day, err = m.Began(ctx, from); err != nil {
		return n, err
	}
	sums, err := m.addUp(ctx, kind, from, to)
	if err != nil {
		return n, fmt.Errorf("read the names of %s: %w", kind, err)
	}
	for name, sum := range sums {
		n.List = append(n.List, Named{name, *sum})
		n.Count += sum.Count
		n.Failed += sum.Failed
	}
	slices.SortFunc(n.List, func(a, b Named) int {
		return cmp.Or(cmp.Compare(order.of(b), order.of(a)), cmp.Compare(b.TotalMs, a.TotalMs), cmp.Compare(a.Name, b.Name))
	})
	n.All, n.Rest = len(n.List), sums[Rest] != nil
	n.List = n.List[:min(limit, n.All)]
	return n, nil
}

// addUp reads each row of the range once. After maxSums different names, the newest hours first, it counts the others as
// Rest: a client that puts an id in each name must not fill the memory.
func (m *Metrics) addUp(ctx context.Context, kind string, from, to time.Time) (map[string]*Numbers, error) {
	rows, err := m.db.QueryContext(ctx, selectRuns, kind, dayOf(from.UnixMilli()), hourOf(from.UnixMilli()), to.UnixMilli())
	if err != nil {
		return nil, err
	}
	defer rows.Close()
	sums := map[string]*Numbers{}
	for rows.Next() {
		var name, times, place, connection sql.RawBytes // a text becomes a string only when it is new
		var one Numbers
		if err := rows.Scan(&name, &one.Count, &one.Failed, &one.TotalMs, &one.MaxMs, &one.Extra, &times, &place, &connection); err != nil {
			return nil, err
		}
		one.Times.unpack(times)
		sum := sums[string(name)]
		if sum == nil {
			key := string(name)
			if len(sums) >= m.maxSums {
				key = Rest
			}
			if sum = sums[key]; sum == nil {
				sum = &Numbers{}
				sums[key] = sum
			}
		}
		sum.Add(one)
		if sum.Place == "" && len(place) > 0 {
			sum.Place = string(place)
		}
		if sum.Connection == "" && len(connection) > 0 {
			sum.Connection = string(connection)
		}
	}
	if rest := sums[Rest]; rest != nil {
		rest.Place, rest.Connection = "", "" // they are various
	}
	return sums, rows.Err()
}

func (o Order) of(n Named) float64 {
	switch o {
	case ByCount:
		return float64(n.Count)
	case ByFailed:
		return float64(n.Failed)
	case BySlowest:
		return n.MaxMs
	}
	return n.TotalMs
}

// Began is where a range begins: its first hour, or the whole day when the hours of that day were added together.
func (m *Metrics) Began(ctx context.Context, from time.Time) (at time.Time, day bool, err error) {
	var until int64
	if err := m.db.QueryRowContext(ctx, selectDaysUntil).Scan(&until); err != nil {
		return at, false, fmt.Errorf("read which hours are in days: %w", err)
	}
	hour := hourOf(from.UnixMilli())
	if hour < until {
		return time.UnixMilli(dayOf(hour)), true, nil
	}
	return time.UnixMilli(hour), false, nil
}

// First returns the first hour that has numbers of a kind. ok is false when there is none.
func (m *Metrics) First(ctx context.Context, kind string) (hour time.Time, ok bool, err error) {
	var ms int64
	err = m.db.QueryRowContext(ctx, selectFirst, kind).Scan(&ms)
	if errors.Is(err, sql.ErrNoRows) {
		return hour, false, nil
	}
	if err != nil {
		return hour, false, fmt.Errorf("read the first hour of %s: %w", kind, err)
	}
	return time.UnixMilli(ms), true, nil
}

// Like says which runs LastLike looks for. An empty name is any.
type Like struct {
	Name   string
	Failed bool
	FromMs float64 // took this long or longer
}

// LastLike returns the last hour, or whole day, that began before a time and had such a run. With both Failed and
// FromMs it can have been two runs. A name that was counted as Rest is not found.
func (m *Metrics) LastLike(ctx context.Context, kind string, like Like, before time.Time) (began, ended time.Time, ok bool, err error) {
	var hour int64
	var day bool
	err = m.db.QueryRowContext(ctx, selectLastLike, kind, before.UnixMilli(), like.Name, like.Name, like.Failed, like.FromMs).Scan(&hour, &day)
	if errors.Is(err, sql.ErrNoRows) {
		return began, ended, false, nil
	}
	if err != nil {
		return began, ended, false, fmt.Errorf("look for the last hour of %s %.100q: %w", kind, like.Name, err)
	}
	length := time.Hour
	if day {
		length = 24 * time.Hour
	}
	began = time.UnixMilli(hour)
	return began, began.Add(length), true, nil
}

type Hour struct {
	Began time.Time
	Day   bool // a whole day (UTC), whose hours were added together
	Numbers
}

// Hours returns the numbers of one name, from the hour of from up to to. An hour in which it did not run
// is not there. What is older than keepHours comes as whole days.
func (m *Metrics) Hours(ctx context.Context, kind, name string, from, to time.Time) ([]Hour, error) {
	hours, err := db.ReadAll(ctx, m.db, func(rows *sql.Rows) (h Hour, err error) {
		var began int64
		var times sql.RawBytes
		err = rows.Scan(&began, &h.Day, &h.Count, &h.Failed, &h.TotalMs, &h.MaxMs, &h.Extra, &times)
		h.Times.unpack(times)
		h.Began = time.UnixMilli(began)
		return h, err
	}, selectHours, kind, dayOf(from.UnixMilli()), hourOf(from.UnixMilli()), to.UnixMilli(), name)
	if err != nil {
		return nil, fmt.Errorf("read the hours of %s %.100q: %w", kind, name, err)
	}
	return hours, nil
}

// At is what one name had in one hour, or in one whole day.
type At struct {
	Name string
	Hour
}

const selectAll = `SELECT key, hour, hour < (` + selectDaysUntil + `), count, failed, total_ms, max_ms, extra, times FROM metrics
	` + inRange + ` ORDER BY hour`

// Each gives every name of a kind in every hour of a range to a function, the oldest hour first.
func (m *Metrics) Each(ctx context.Context, kind string, from, to time.Time, take func(At)) error {
	rows, err := m.db.QueryContext(ctx, selectAll, kind, dayOf(from.UnixMilli()), hourOf(from.UnixMilli()), to.UnixMilli())
	if err != nil {
		return fmt.Errorf("read each hour of %s: %w", kind, err)
	}
	defer rows.Close()
	for rows.Next() {
		var a At
		var began int64
		var times sql.RawBytes
		if err := rows.Scan(&a.Name, &began, &a.Day, &a.Count, &a.Failed, &a.TotalMs, &a.MaxMs, &a.Extra, &times); err != nil {
			return fmt.Errorf("read an hour of %s: %w", kind, err)
		}
		a.Began = time.UnixMilli(began)
		a.Times.unpack(times)
		take(a)
	}
	return rows.Err()
}
