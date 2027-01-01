package metric

import (
	"cmp"
	"context"
	"database/sql"
	"fmt"
	"slices"
	"time"

	"lensd/internal/db"
)

// maxLooked is how many numbers Find reads: some days of an application with a few hundred routes.
const maxLooked = 20_000

// selectNewest is in the order of the table, so that Find can stop at any row.
const selectNewest = "SELECT hour, key, count, failed, total_ms, max_ms FROM metrics WHERE kind = ? ORDER BY hour DESC LIMIT ?"

// Found is the names that Find found, the one that ran most often first.
type Found struct {
	List []Named
	From time.Time // the first hour it looked at; the zero time when it looked at all there is
}

// Find returns the names of a kind that have all words. It adds up the newest hours first, and stops after maxLooked numbers
// or some time.
func (m *Metrics) Find(ctx context.Context, kind string, words db.Words, within time.Duration) (f Found, err error) {
	type row struct {
		hour int64
		Named
	}
	stop := db.Stop{Found: maxLooked + 1, Looked: maxLooked, Looking: within}
	found, err := db.Look(ctx, m.db, stop, func(rows *sql.Rows) (r row, matches bool, err error) {
		err = rows.Scan(&r.hour, &r.Name, &r.Count, &r.Failed, &r.TotalMs, &r.MaxMs)
		return r, r.Name != Rest && words.In(r.Name), err
	}, selectNewest, kind)
	if err != nil {
		return f, fmt.Errorf("look for names of %s: %w", kind, err)
	}
	if found.Cut {
		f.From = time.UnixMilli(found.Older.hour)
	}
	sums := map[string]*Numbers{}
	for _, one := range found.List {
		if sums[one.Name] == nil {
			sums[one.Name] = &Numbers{}
		}
		sums[one.Name].add(one.Numbers)
	}
	for name, sum := range sums {
		f.List = append(f.List, Named{name, *sum})
	}
	slices.SortFunc(f.List, func(a, b Named) int { return cmp.Or(cmp.Compare(b.Count, a.Count), cmp.Compare(a.Name, b.Name)) })
	return f, nil
}
