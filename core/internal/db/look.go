package db

import (
	"context"
	"database/sql"
	"strings"
	"time"
)

// Words are what somebody looks for. Each of them must be in one of the texts, in any place. Upper and lower case are
// the same, also outside of ASCII, which SQLite itself cannot do.
type Words []string

func NewWords(text string) Words { return strings.Fields(strings.ToLower(text)) }

func (w Words) In(texts ...string) bool {
	if len(w) == 0 {
		return true
	}
	all := strings.ToLower(strings.Join(texts, "\n"))
	for _, word := range w {
		if !strings.Contains(all, word) {
			return false
		}
	}
	return true
}

// Stop is where Look ends.
type Stop struct {
	Found   int // as many rows as the reader wants
	Looked  int
	Looking time.Duration
}

// Looked is what Look found.
type Looked[T any] struct {
	List   []T
	Older  T // the row to go on after; the zero value when there is nothing more
	Looked int64
	Cut    bool // it stopped before the list was full, and can have missed some
}

// Look is for what has no index. It reads rows one at a time, in an order that has one, keeps those that match, and stops
// when it has enough or has looked for long enough. At least one row is looked at, so going on always gets further.
// The last ? of the query is its LIMIT.
func Look[T any](ctx context.Context, db *sql.DB, stop Stop, scan func(*sql.Rows) (one T, matches bool, err error), query string, values ...any) (l Looked[T], err error) {
	began := time.Now()
	// One row more than each limit: it only says that there is more.
	rows, err := db.QueryContext(ctx, query, append(values, stop.Looked+1)...)
	if err != nil {
		return l, err
	}
	defer rows.Close()
	var last T
	for rows.Next() {
		one, matches, err := scan(rows)
		if err != nil {
			return l, err
		}
		if matches && len(l.List) == stop.Found {
			l.Older = l.List[stop.Found-1]
			return l, nil
		}
		if l.Looked == int64(stop.Looked) || l.Looked > 0 && time.Since(began) > stop.Looking {
			l.Older, l.Cut = last, true
			return l, nil
		}
		if matches {
			l.List = append(l.List, one)
		}
		l.Looked++
		last = one
	}
	return l, rows.Err()
}
