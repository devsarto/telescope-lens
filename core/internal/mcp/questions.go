package mcp

import (
	"context"
	"fmt"
	"strings"
	"time"

	"lensd/internal/event"
)

// questions has one method for each tool.
type questions struct {
	lens Lens
	*Server
}

type issuesArgs struct {
	Status      string `json:"status"`
	Since       string `json:"since"`
	New         bool   `json:"only_new"`
	Environment string `json:"environment"`
	Text        string `json:"text"`
	Before      string `json:"before"`
	Limit       int    `json:"limit"`
}

func (q questions) listIssues(ctx context.Context, a *answer, args issuesArgs) error {
	status, err := oneOf("status", args.Status, "open", "resolved", "all")
	if err != nil {
		return err
	}
	search := IssueSearch{Status: status, Environment: args.Environment, Text: args.Text, New: args.New, Limit: limitOf(args.Limit)}
	if status == "all" {
		search.Status = ""
	}
	if search.Since, err = readTime("since", args.Since, q.now()); err != nil {
		return err
	}
	if search.New && search.Since.IsZero() {
		return Problem("only_new needs since: new from when on?")
	}
	if search.Before, err = readPosition(args.Before, q.now()); err != nil {
		return err
	}
	found, err := q.lens.Issues(ctx, search)
	if err != nil {
		return err
	}
	if search.Environment != "" {
		a.say("Environment %s: an issue is listed when it happened there since it was new or last came back. Times, counts, since and only_new are of all environments together, so the last time can have been in another one: get_issue shows the environment of each of its newest errors.", search.Environment)
	}
	if len(found.List) == 0 {
		a.say("No issue was found.")
		if err := q.sayLast(ctx, a); err != nil {
			return err
		}
	}
	shown := 0
	for shown < len(found.List) && a.fits("%s", issueLine(found.List[shown])) {
		shown++
	}
	sayMore(a, found, shown, "issues", func(i Issue) Position { return Position{i.LastSeen, i.ID} })
	return nil
}

func issueLine(i Issue) own {
	line := fmt.Sprintf("#%d %s: %s at %s, %s, last %s", i.ID, recorded(i.Class, 200), recorded(i.Message, 300), recorded(i.Place, 300), times(i.Count), at(i.LastSeen))
	if i.Count > 1 {
		line += ", first " + string(at(i.FirstSeen))
	}
	if i.Resolved {
		line += ", resolved"
	}
	if i.CameBack {
		line += ", came back after it was resolved"
	}
	if i.Mixed {
		line += ", various errors of one function"
	}
	return own(line)
}

// sayMore says how to go on, and what was not looked at.
func sayMore[T any](a *answer, found Found[T], shown int, what own, place func(T) Position) {
	older := found.Older
	if shown < len(found.List) {
		if shown == 0 {
			return // the first one always fits
		}
		older = place(found.List[shown-1])
	}
	switch {
	case older == Position{}:
	case found.Cut && shown == len(found.List):
		a.note("Lens looked at %d %s, back to %s. Older ones can match too: ask the same with before: \"%s\".", found.Looked, what, older.Time, older.write())
	default:
		a.note("There are more: ask the same with before: \"%s\".", older.write())
	}
}

// sayLast tells an application without errors from one that sends nothing.
func (q questions) sayLast(ctx context.Context, a *answer) error {
	last, err := q.lens.Last(ctx)
	if err != nil {
		return err
	}
	if last.IsZero() {
		a.say("Lens has no request, job, command or cron run at all: does the application send anything, and does lensd run?")
	} else {
		a.say("The newest request, job, command or cron run that Lens has began %s.", last)
	}
	return nil
}

type runsArgs struct {
	Kind   string  `json:"kind"`
	Order  string  `json:"order"`
	Failed bool    `json:"failed"`
	Name   string  `json:"name"`
	Text   string  `json:"text"`
	MinMs  float64 `json:"min_ms"`
	Since  string  `json:"since"`
	Before string  `json:"before"`
	Limit  int     `json:"limit"`
}

var kindNames = map[event.Kind]own{event.Request: "request", event.Job: "job", event.Command: "command", event.Cron: "cron run", event.Failure: "error"}

func (q questions) listRuns(ctx context.Context, a *answer, args runsArgs) error {
	kind, err := oneOf("kind", args.Kind, "request", "job", "command", "cron")
	if err != nil {
		return err
	}
	order, err := oneOf("order", args.Order, "latest", "slowest")
	if err != nil {
		return err
	}
	search := RunSearch{Kind: event.Kind(kind), Name: args.Name, Text: args.Text, Failed: args.Failed, FromMs: args.MinMs, SlowestOnly: order == "slowest", Limit: limitOf(args.Limit)}
	if search.Since, err = readTime("since", args.Since, q.now()); err != nil {
		return err
	}
	if search.Before, err = readPosition(args.Before, q.now()); err != nil {
		return err
	}
	found, err := q.lens.Runs(ctx, search)
	if err != nil {
		return err
	}
	if len(found.List) == 0 {
		a.say("No %s was found.", kindNames[search.Kind])
		if err := q.sayLast(ctx, a); err != nil {
			return err
		}
	}
	shown := 0
	for shown < len(found.List) && a.fits("%s", runLine(found.List[shown])) {
		shown++
	}
	if search.Since.Before(found.Oldest) || found.Oldest.IsZero() {
		sayDeleted(a, found.Oldest)
	}
	if search.SlowestOnly {
		saySlowest(a, found.Found, shown)
		return nil
	}
	sayMore(a, found.Found, shown, kindNames[search.Kind]+"s", func(r Run) Position { return Position{r.Time, r.Row} })
	return nil
}

// sayDeleted keeps an assistant from taking "none is kept" for "there was none". Nothing knows whether there was one.
func sayDeleted(a *answer, oldest time.Time) {
	if oldest.IsZero() {
		a.note("None is kept now: single ones are deleted after some time. top_costs still counts those, with how many failed and the slowest.")
		return
	}
	a.note("Only those since %s are kept: older ones were deleted, if there were any, and are not in this answer. top_costs still counts them, with how many failed and the slowest.", oldest)
}

// saySlowest: these are not in order of time, so the place of the last one is not where to go on.
func saySlowest(a *answer, found Found[Run], shown int) {
	if shown < len(found.List) {
		a.note("%d more did not fit: ask for a smaller limit, or with a min_ms.", len(found.List)-shown)
	}
	if found.Cut {
		a.note("These are the slowest of the newest %d, back to %s. For older ones ask the same with before: \"%s\". top_costs with order: \"slowest\" has the slowest run of each name over the whole time.",
			found.Looked, found.Older.Time, found.Older.write())
	}
}

func runLine(r Run) own {
	line := fmt.Sprintf("%s %s %s %s", r.ID, at(r.Time), kindNames[r.Kind], recorded(r.Name, 200))
	if _, pattern, _ := strings.Cut(r.Name, " "); r.Path != "" && r.Path != pattern {
		line += fmt.Sprintf(" path %s", recorded(r.Path, 200))
	}
	line += ": " + string(resultOf(r.Kind, r.Outcome, r.Status, r.Ms))
	if r.Queries > 0 {
		line += ", " + string(quantity(r.Queries, "query", "queries"))
	}
	if r.Errors > 0 {
		line += ", " + string(count(r.Errors, "error"))
	}
	if r.DetailsDropped {
		line += ", some details were dropped"
	}
	if r.User != "" {
		line += fmt.Sprintf(", user %s", recorded(r.User, 100))
	}
	return own(line)
}

func quantity(n int64, one, several string) own {
	if n == 1 {
		return own("1 " + one)
	}
	return own(fmt.Sprintf("%d %s", n, several))
}

func resultOf(kind event.Kind, outcome event.Outcome, status int, ms float64) own {
	word := own("ok")
	switch {
	case outcome == event.Skipped:
		return "did not run"
	case kind == event.Request:
		word = own(fmt.Sprint(status))
	case outcome == event.Failed:
		word = "failed"
	}
	return word + " after " + took(ms)
}

// RunOf takes what it can from a message.
func RunOf(e event.Event) Run {
	r := Run{Kind: e.Kind, ID: e.ID, Time: time.UnixMilli(e.Time), Name: e.Name, Path: e.Path, User: e.User, Outcome: e.Outcome, Status: e.Status, Ms: e.Ms, Errors: len(e.Errors), DetailsDropped: e.DetailsDropped}
	for _, query := range e.Queries {
		r.Queries += int64(query.N)
	}
	return r
}

type costsArgs struct {
	Kind  string `json:"kind"`
	Name  string `json:"name"`
	Order string `json:"order"`
	Since string `json:"since"`
	Until string `json:"until"`
	Limit int    `json:"limit"`
}

func (q questions) topCosts(ctx context.Context, a *answer, args costsArgs) error {
	kind, err := oneOf("kind", args.Kind, "request", "job", "command", "cron", Statements)
	if err != nil {
		return err
	}
	order, err := oneOf("order", args.Order, "total", "count", "failed", "slowest")
	if err != nil {
		return err
	}
	if kind == Statements && order == "failed" {
		return Problem("Lens does not know which statements failed: list_issues has the errors of the database.")
	}
	if args.Since == "" {
		if args.Until != "" {
			return Problem("until needs since: from when on?")
		}
		args.Since = "24h"
	}
	since, err := readTime("since", args.Since, q.now())
	if err != nil {
		return err
	}
	until, err := readTime("until", args.Until, q.now())
	if err != nil {
		return err
	}
	if !until.IsZero() && !until.After(since) {
		return Problem("until must be later than since.")
	}
	costs, err := q.lens.Costs(ctx, CostSearch{Kind: kind, Name: args.Name, Order: order, Since: since, Until: until, Limit: limitOf(args.Limit)})
	if err != nil {
		return err
	}
	if len(costs.List) == 0 {
		if args.Name != "" {
			a.say("Nothing with exactly the name %s was counted from %s to %s.", args.Name, costs.From, costs.To)
			return nil
		}
		a.say("Nothing of this kind was counted from %s to %s.", costs.From, costs.To)
		return q.sayLast(ctx, a)
	}
	failures := own("")
	if kind != Statements { // nobody knows it of these
		failures = own(fmt.Sprintf(", %d failed", costs.Failed))
	}
	a.say("From %s to %s, all names together: %s%s.", costs.From, costs.To, times(costs.Count), failures)
	shown := 0
	for shown < len(costs.List) && a.fits("%s", costLine(costs.List[shown])) {
		shown++
	}
	if left := costs.All - shown; left > 0 {
		a.note("%d more are not shown: ask for a higher limit (at most %d), another order or a shorter time.", left, maxLimit)
	}
	if costs.HasOthers {
		a.note("In some hours there were too many different names. Those that came last were counted together, so a name can have had more than it says here.")
	}
	return nil
}

func costLine(c Cost) own {
	name := recorded(c.Name, 500)
	if c.Others {
		name = "(other names together)"
	}
	line := fmt.Sprintf("%s: %s, %s in all, %s on average, slowest %s", name, times(c.Count), took(c.TotalMs), took(c.TotalMs/float64(max(1, c.Count))), took(c.MaxMs))
	if c.Failed > 0 {
		line += fmt.Sprintf(", %d failed", c.Failed)
	}
	return own(line)
}

// sayKept is sayDeleted for a search, which finds issues and names of older ones too.
func (a *answer) sayKept(oldest time.Time) {
	if oldest.IsZero() {
		a.note("No single request, job, command or cron run is kept now: they are deleted after some time.")
		return
	}
	a.note("Single requests, jobs, commands and cron runs are kept since %s: older ones were deleted, if there were any.", oldest)
}

type searchArgs struct {
	Text string `json:"text"`
}

func (q questions) search(ctx context.Context, a *answer, args searchArgs) error {
	args.Text = strings.TrimSpace(args.Text)
	if args.Text == "" {
		return Problem("text is needed: what should Lens look for?")
	}
	found, err := q.lens.Search(ctx, args.Text)
	if err != nil {
		return err
	}
	if found.IsID {
		if !a.sameTrace(found.Same) {
			a.say("Nothing that is kept has this id.")
			a.sayKept(found.Oldest)
		}
		return nil
	}
	if len(found.Issues.List)+len(found.Names)+len(found.Runs) == 0 {
		a.say("Nothing was found.")
	}
	if len(found.Issues.List) > 0 {
		a.say("Issues:")
		for _, one := range found.Issues.List {
			a.say("  %s", issueLine(one))
		}
		if found.Issues.Older != (Position{}) {
			a.note("  (There can be more: list_issues with this text and status: \"all\".)")
		}
	}
	if len(found.Names) > 0 {
		a.say("Names, with their numbers of the newest hours:")
		for _, one := range found.Names {
			a.say("  %s %s", own(one.Kind), costLine(one))
		}
	}
	if len(found.Runs) > 0 {
		a.say("The newest requests, jobs, commands and cron runs:")
		for _, one := range found.Runs {
			a.say("  %s", runLine(one))
		}
		a.note("  (At most 5 of each kind are here: list_runs with this text has more.)")
	}
	a.sayKept(found.Oldest)
	if found.Cut {
		a.note("Lens looked at the newest ones only, so older ones can have this text too.")
	}
	return nil
}

type statusArgs struct {
	ID     int64  `json:"id"`
	Status string `json:"status"`
}

func (q questions) setStatus(ctx context.Context, a *answer, args statusArgs) error {
	if args.Status == "" {
		return Problem("status is needed: resolved or open.")
	}
	status, err := oneOf("status", args.Status, "resolved", "open")
	if err != nil {
		return err
	}
	if err := q.lens.SetStatus(ctx, args.ID, status == "resolved"); err != nil {
		return err
	}
	if status == "resolved" {
		a.say("Issue %d is resolved. It opens again by itself when it happens once more.", args.ID)
	} else {
		a.say("Issue %d is open.", args.ID)
	}
	return nil
}
