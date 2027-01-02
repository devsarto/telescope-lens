package issue

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"maps"
	"strconv"
	"strings"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
)

// Filter is what the list of issues is limited to. What is empty limits nothing.
type Filter struct {
	Status      Status
	Words       string // in its class, message, place or what ran
	Environment string
	Level       string
	Source      string
	Assignee    string    // None for those that nobody has
	Handled     string    // yes or no
	FirstIn     string    // the release it was new in
	LastIn      string    // the release it happened in last
	BackIn      string    // the release it came back in
	New, Back   time.Time // it was new, or came back, since then
	Tag         string    // one of Tags and its value, such as release:2.4.1: an occurrence that is kept has it
}

// None is the assignee of an issue that nobody has.
const None = "none"

// tags are what one can look for in the occurrences, and how SQL reads it from one.
var tags = map[string]string{
	"environment": "data->>'$.app.environment'",
	"release":     "data->>'$.app.release'",
	"server":      "data->>'$.app.host'",
	"language":    "data->>'$.app.language'",
	"framework":   "data->>'$.app.framework'",
	"while":       "data->>'$.name'",
	"kind":        "data->>'$.kind'",
	"status":      "CAST(data->>'$.status' AS TEXT)",
	"browser":     "data->>'$.browser'",
	"os":          "data->>'$.os'",
	// A name of a request is its method and its route.
	"method": "iif(data->>'$.kind' = 'request', substr(data->>'$.name', 1, instr(data->>'$.name', ' ') - 1), '')",
	"route":  "iif(data->>'$.kind' = 'request', substr(data->>'$.name', instr(data->>'$.name', ' ') + 1), '')",
}

// Tags are the values of an occurrence by the names that a filter knows. What is empty is left out.
func (o Occurrence) Tags() map[string]string {
	all := map[string]string{"environment": o.App.Environment, "release": o.App.Release, "server": o.App.Host, "language": o.App.Language, "framework": o.App.Framework,
		"kind": string(o.Kind), "browser": o.Browser, "os": o.OS}
	if method, route, ok := strings.Cut(o.Name, " "); ok && o.Kind == event.Request {
		all["method"], all["route"] = method, route
	} else {
		all["while"] = o.Name
	}
	if o.Status > 0 {
		all["status"] = strconv.Itoa(o.Status)
	}
	maps.DeleteFunc(all, func(_, value string) bool { return value == "" })
	return all
}

// Sort is what the list shows first: the highest of these.
type Sort string

const (
	ByLastSeen  Sort = "last_seen"
	ByFirstSeen Sort = "first_seen"
	ByCount     Sort = "occurrences"
	ByUsers     Sort = "users"
)

func (s Sort) column() string {
	switch s {
	case ByFirstSeen:
		return "first_seen"
	case ByCount:
		return "count"
	case ByUsers:
		return "users"
	}
	return "last_seen"
}

// where turns the filter into a condition. without leaves one column out of it.
func (f Filter) where(without string) (condition string, values []any) {
	terms := []string{"1"}
	add := func(column, term string, value any) {
		if value != "" && column != without {
			terms, values = append(terms, term), append(values, value)
		}
	}
	add("status", "status = ?", string(f.Status))
	add("environment", "environment = ? COLLATE NOCASE", f.Environment) // Production and production are one, as in package deploy
	add("level", "level = ?", f.Level)
	add("source", "source = ?", f.Source)
	if f.Assignee == None {
		terms = append(terms, "(assignee = '' OR 'assignee' = '"+without+"')")
	} else {
		add("assignee", "assignee = ?", f.Assignee)
	}
	add("first_release", "first_release = ?", f.FirstIn)
	add("last_release", "last_release = ?", f.LastIn)
	add("regressed_in", "regressed_in = ?", f.BackIn)
	if !f.New.IsZero() {
		terms, values = append(terms, "first_seen >= ?"), append(values, f.New.UnixMilli())
	}
	if !f.Back.IsZero() {
		terms, values = append(terms, "regressed_at >= ?"), append(values, f.Back.UnixMilli())
	}
	if f.Handled == "yes" || f.Handled == "no" {
		terms, values = append(terms, "handled = ?"), append(values, f.Handled == "yes")
	}
	switch name, value, _ := strings.Cut(f.Tag, ":"); {
	case name == "level":
		terms, values = append(terms, "level = ?"), append(values, value)
	case name == "handled":
		terms, values = append(terms, "iif(handled, 'yes', 'no') = ?"), append(values, value)
	case tags[name] != "":
		terms = append(terms, "EXISTS (SELECT 1 FROM events WHERE issue_id = issues.id AND "+tags[name]+" = ?)")
		values = append(values, value)
	}
	for _, word := range strings.Fields(f.Words) {
		word = "%" + strings.NewReplacer(`\`, `\\`, "%", `\%`, "_", `\_`).Replace(word) + "%"
		terms = append(terms, `class || char(10) || message || char(10) || place || char(10) || culprit LIKE ? ESCAPE '\'`)
		values = append(values, word)
	}
	return strings.Join(terms, " AND "), values
}

// Page returns a page of the list, and how many issues the filter has in all.
func (i *Issues) Page(ctx context.Context, f Filter, sort Sort, skip, limit int) (list []Issue, all int, err error) {
	where, values := f.where("")
	if err := i.db.QueryRowContext(ctx, "SELECT count(*) FROM issues WHERE "+where, values...).Scan(&all); err != nil {
		return nil, 0, fmt.Errorf("count the issues of a list: %w", err)
	}
	query := issueFields + "WHERE " + where + " ORDER BY " + sort.column() + " DESC, id DESC LIMIT ? OFFSET ?"
	list, err = db.ReadAll(ctx, i.db, func(rows *sql.Rows) (Issue, error) { return scanIssue(rows.Scan) }, query, append(values, limit, skip)...)
	if err != nil {
		return nil, 0, fmt.Errorf("read a list of issues: %w", err)
	}
	return list, all, nil
}

// CountBy says how many issues there are for each value of a column: what the list would have if it were limited to that value
// too. The column is status, environment, level, source or assignee.
func (i *Issues) CountBy(ctx context.Context, f Filter, column string) (map[string]int64, error) {
	switch column {
	case "status", "environment", "level", "source", "assignee":
	default:
		return nil, fmt.Errorf("issues are not counted by %q", column)
	}
	where, values := f.where(column)
	rows, err := i.db.QueryContext(ctx, "SELECT "+column+", count(*) FROM issues WHERE "+where+" GROUP BY "+column, values...)
	if err != nil {
		return nil, fmt.Errorf("count the issues by %s: %w", column, err)
	}
	counts := map[string]int64{}
	for rows.Next() {
		var value string
		var n int64
		if err := rows.Scan(&value, &n); err != nil {
			return nil, errors.Join(err, rows.Close())
		}
		counts[value] = n
	}
	return counts, errors.Join(rows.Err(), rows.Close())
}

// News says how many issues of a filter are new, or came back, since a time.
func (i *Issues) News(ctx context.Context, f Filter, since time.Time) (isNew, cameBack int, err error) {
	where, values := f.where("status")
	err = i.db.QueryRowContext(ctx, "SELECT count(*) FILTER (WHERE first_seen >= ?), count(*) FILTER (WHERE regressed_at >= ?) FROM issues WHERE "+where,
		append([]any{since.UnixMilli(), since.UnixMilli()}, values...)...).Scan(&isNew, &cameBack)
	if err != nil {
		return 0, 0, fmt.Errorf("count the new issues: %w", err)
	}
	return isNew, cameBack, nil
}

// IDs returns those of a filter, whatever their status.
func (i *Issues) IDs(ctx context.Context, f Filter) (map[int64]bool, error) {
	where, values := f.where("status")
	rows, err := i.db.QueryContext(ctx, "SELECT id FROM issues WHERE "+where, values...)
	if err != nil {
		return nil, fmt.Errorf("read which issues a filter has: %w", err)
	}
	ids := map[int64]bool{}
	for rows.Next() {
		var id int64
		if err := rows.Scan(&id); err != nil {
			return nil, errors.Join(err, rows.Close())
		}
		ids[id] = true
	}
	return ids, errors.Join(rows.Err(), rows.Close())
}
