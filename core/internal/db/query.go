package db

import (
	"context"
	"database/sql"
	"strings"
)

// Querier is the database or a transaction.
type Querier interface {
	QueryContext(ctx context.Context, query string, values ...any) (*sql.Rows, error)
	QueryRowContext(ctx context.Context, query string, values ...any) *sql.Row
}

// ReadAll runs a query and returns what scan makes of each row.
func ReadAll[T any](ctx context.Context, from Querier, scan func(*sql.Rows) (T, error), query string, values ...any) ([]T, error) {
	rows, err := from.QueryContext(ctx, query, values...)
	if err != nil {
		return nil, err
	}
	defer rows.Close()
	var list []T
	for rows.Next() {
		one, err := scan(rows)
		if err != nil {
			return nil, err
		}
		list = append(list, one)
	}
	return list, rows.Err()
}

// QueryPlan is how SQLite would run a query, one step on each line. It is for tests: SCAN and the name of a
// table means that all its rows are read.
func QueryPlan(ctx context.Context, db *sql.DB, query string) (string, error) {
	steps, err := ReadAll(ctx, db, func(rows *sql.Rows) (step string, err error) {
		var id, parent, unused int
		err = rows.Scan(&id, &parent, &unused, &step)
		return step, err
	}, "EXPLAIN QUERY PLAN "+query, make([]any, strings.Count(query, "?"))...)
	return strings.Join(steps, "\n"), err
}
