package main

import (
	"context"
	"encoding/json/v2"
	"errors"
	"flag"
	"fmt"
	"io"
	"io/fs"
	"log/slog"
	"os"
	"path/filepath"
	"time"

	"lensd/internal/db"
	"lensd/internal/deploy"
	"lensd/internal/event"
	"lensd/internal/issue"
	"lensd/internal/mcp"
	"lensd/internal/metric"
	"lensd/internal/trace"
)

// byAssistant is who changed an issue, in its activity.
const byAssistant = "mcp"

const (
	// lookTime is for a search without an index, and searchTime for each of the many that "search" does.
	lookTime   = 2 * time.Second
	searchTime = 200 * time.Millisecond
	// sameTraceAtMost is how many errors and how many requests of one trace an answer has, and foundAtMost how many of each
	// kind a search.
	sameTraceAtMost = 10
	foundAtMost     = 5
	newestErrors    = 10
)

// mcpCommand is "lensd mcp [-db path]": it answers an assistant over standard input and output until the input ends. It
// takes no lock and only reads, so it works beside lensd and without it.
func mcpCommand(words []string, in *os.File, out io.Writer) error {
	flags := flag.NewFlagSet("lensd mcp", flag.ExitOnError)
	database := flags.String("db", defaultDatabase, "the SQLite file of the lensd that is meant")
	mayChange := flags.Bool("allow-resolve", false, "let the assistant resolve issues and open them again")
	flags.Usage = func() {
		fmt.Fprintln(flags.Output(), "lensd mcp [-db path] [-allow-resolve]\nAnswers an AI assistant in an editor, which starts this itself. It speaks the Model Context Protocol over standard input\nand output, and opens no port.")
		flags.PrintDefaults()
	}
	_ = flags.Parse(words) // it ends the program itself
	if flags.NArg() > 0 {
		flags.Usage()
		return fmt.Errorf("it takes no words, only options: %q", flags.Arg(0))
	}
	path, err := filepath.Abs(*database)
	if err != nil {
		return err
	}
	log := slog.New(slog.NewTextHandler(os.Stderr, nil))
	if err := giveWayToLensd(64 << 20); err != nil {
		log.Warn("cannot set the lowest priority", "error", err)
	}
	return mcp.New(reading{path}.lens(*mayChange), version, log).Run(context.Background(), in, out)
}

// reading connects the features to mcp, which must not know them. It opens the database for each question: an editor runs
// this for days, and meanwhile the file can be restored from a backup, or lensd can stop and start.
type reading struct{ database string }

func (r reading) lens(mayChange bool) mcp.Lens {
	lens := mcp.Lens{Issues: r.issues, Issue: r.issue, Runs: r.runs, Run: r.run, Costs: r.costs, Search: r.search, Last: r.last, Began: r.began, Around: r.around}
	if mayChange {
		lens.SetStatus = r.setStatus
	}
	return lens
}

// features are those of one question.
type features struct {
	issues  *issue.Issues
	traces  *trace.Trace
	metrics *metric.Metrics
	deploys *deploy.Deploys
}

func (r reading) open(ctx context.Context) (f features, done func(), err error) {
	// Files that another user makes beside the database would stop lensd. SQLite gives those of root to the owner.
	if err := checkOwner(r.database); err != nil && !errors.Is(err, fs.ErrNotExist) && os.Geteuid() != 0 {
		return f, nil, mcp.Problem("Lens cannot answer this user: " + err.Error() + ".")
	}
	reader, err := db.OpenKnown(ctx, r.database)
	switch {
	case errors.Is(err, fs.ErrNotExist):
		return f, nil, mcp.Problem("There is no database at " + r.database + ". Start lensd once, or give the right path with -db.")
	case errors.Is(err, fs.ErrPermission):
		return f, nil, mcp.Problem("This user may not read " + r.database + ": run lensd mcp as the user that lensd runs as.")
	case errors.Is(err, db.ErrOlder):
		return f, nil, mcp.Problem("The database is from an older lensd, or empty. Start the lensd that belongs to this one once: it upgrades the database.")
	case errors.Is(err, db.ErrNewer):
		return f, nil, mcp.Problem("The database is from a newer lensd. Start this MCP server again, with the program of that one.")
	case err != nil:
		return f, nil, err
	}
	return features{issue.New(reader, nil), trace.New(reader), metric.New(reader), deploy.New(reader)}, func() { reader.Close() }, nil
}

func (r reading) last(ctx context.Context) (at time.Time, err error) {
	f, done, err := r.open(ctx)
	if err != nil {
		return at, err
	}
	defer done()
	last, some, err := f.traces.Last(ctx)
	if !some {
		return at, err
	}
	return last, err
}

func (r reading) issues(ctx context.Context, s mcp.IssueSearch) (found mcp.Found[mcp.Issue], err error) {
	f, done, err := r.open(ctx)
	if err != nil {
		return found, err
	}
	defer done()
	return f.findIssues(ctx, issue.Search{Words: db.NewWords(s.Text), Status: issue.Status(s.Status), Since: s.Since, New: s.New, Environment: s.Environment,
		After: issue.Position{LastSeen: s.Before.Time, ID: s.Before.ID}, Limit: s.Limit, Within: lookTime})
}

func (f features) findIssues(ctx context.Context, s issue.Search) (found mcp.Found[mcp.Issue], err error) {
	looked, err := f.issues.Find(ctx, s)
	if err != nil {
		return found, err
	}
	found = mcp.Found[mcp.Issue]{Older: mcp.Position{Time: looked.Older.LastSeen, ID: looked.Older.ID}, Looked: looked.Looked, Cut: looked.Cut}
	for _, one := range looked.List {
		found.List = append(found.List, toIssue(one))
	}
	return found, nil
}

func toIssue(i issue.Issue) mcp.Issue {
	return mcp.Issue{ID: i.ID, Class: i.Class, Message: i.Message, Place: i.Place, Mixed: i.Mixed, Resolved: i.Status == issue.Resolved, CameBack: i.Regressed,
		Count: i.Count, FirstSeen: i.FirstSeen, LastSeen: i.LastSeen}
}

func toFailure(o issue.Occurrence) mcp.Failure {
	return mcp.Failure{ID: o.ID, IssueID: o.IssueID, In: event.Event{ID: o.MessageID, Kind: o.Kind, Time: o.Time.UnixMilli(), Trace: o.Trace, App: o.App, Name: o.Name, Path: o.Path,
		User: o.User, Errors: o.Errors, Queries: o.Queries, Timeline: o.Timeline, DetailsDropped: o.DetailsDropped}}
}

func (r reading) issue(ctx context.Context, id, failure int64) (d mcp.IssueDetail, err error) {
	f, done, err := r.open(ctx)
	if err != nil {
		return d, err
	}
	defer done()
	found, err := f.issues.Get(ctx, id)
	if errors.Is(err, issue.ErrNotFound) {
		return d, mcp.Problem(fmt.Sprintf("There is no issue %d: list_issues and search give the ids.", id))
	}
	if err != nil {
		return d, err
	}
	d.Issue = toIssue(found)
	kept, err := f.issues.Kept(ctx, id)
	if err != nil || len(kept) == 0 {
		return d, err
	}
	d.Kept = len(kept)
	for at, one := range kept {
		isThis := one == failure || failure == 0 && at == 0
		if at >= newestErrors && !isThis {
			continue
		}
		o, err := f.issues.Occurrence(ctx, id, one)
		if errors.Is(err, issue.ErrNotFound) { // deleted in this moment
			continue
		}
		if err != nil {
			return d, err
		}
		if isThis {
			d.Number, d.This = at+1, toFailure(o)
		}
		if at < newestErrors {
			o.Queries, o.Timeline = nil, nil
			d.Newest = append(d.Newest, toFailure(o))
		}
	}
	if d.Number == 0 {
		return d, mcp.Problem(fmt.Sprintf("Error %d is not kept for issue %d: leave it out for the newest one.", failure, id))
	}
	if d.This.In.Kind != event.Failure {
		if d.Work, err = f.message(ctx, d.This.In.ID); err != nil && !errors.Is(err, trace.ErrNotFound) {
			return d, err
		}
	}
	d.Same, err = f.sameTrace(ctx, d.This.In.Trace, time.UnixMilli(d.This.In.Time), func(o *issue.Occurrence, message string) bool {
		return o != nil && o.ID == d.This.ID || o == nil && message == d.This.In.ID
	})
	return d, err
}

func (f features) message(ctx context.Context, id string) (*event.Event, error) {
	data, err := f.traces.Get(ctx, id)
	if err != nil {
		return nil, err
	}
	var e event.Event
	if err := json.Unmarshal(data, &e); err != nil {
		return nil, fmt.Errorf("read message %s: %w", id, err)
	}
	return &e, nil
}

// sameTrace leaves out what isShown says: an error, or with nil a message. A message that failed is there by its error too.
func (f features) sameTrace(ctx context.Context, id string, near time.Time, isShown func(o *issue.Occurrence, message string) bool) (s mcp.SameTrace, err error) {
	if id == "" {
		return s, nil
	}
	// Two more than are shown: one of them can be what is shown already, and the other then says that there are more.
	const asked = sameTraceAtMost + 2
	failures, err := f.issues.ByTrace(ctx, id, near, asked)
	if err != nil {
		return s, err
	}
	for _, o := range failures {
		if !isShown(&o, o.MessageID) {
			s.Failures = append(s.Failures, toFailure(o))
		}
	}
	messages, err := f.traces.ByTrace(ctx, id, near, asked)
	if err != nil {
		return s, err
	}
	for _, data := range messages {
		var e event.Event
		if err := json.Unmarshal(data, &e); err != nil {
			return s, fmt.Errorf("read a message of trace %s: %w", id, err)
		}
		if !isShown(nil, e.ID) {
			s.Runs = append(s.Runs, mcp.RunOf(e))
		}
	}
	s.More = len(failures) == asked || len(messages) == asked || len(s.Failures) > sameTraceAtMost || len(s.Runs) > sameTraceAtMost
	s.Failures, s.Runs = s.Failures[:min(sameTraceAtMost, len(s.Failures))], s.Runs[:min(sameTraceAtMost, len(s.Runs))]
	return s, nil
}

func (r reading) runs(ctx context.Context, s mcp.RunSearch) (found mcp.FoundRuns, err error) {
	f, done, err := r.open(ctx)
	if err != nil {
		return found, err
	}
	defer done()
	find := f.traces.Newest
	if s.SlowestOnly {
		find = f.traces.Slowest
	}
	looked, err := find(ctx, trace.Search{Kind: s.Kind, Name: s.Name, Failed: s.Failed, FromMs: s.FromMs, Words: db.NewWords(s.Text), After: trace.Position{Time: s.Before.Time, ID: s.Before.ID},
		Since: s.Since, Limit: s.Limit, Within: lookTime})
	if err != nil {
		return found, err
	}
	found.Found = mcp.Found[mcp.Run]{List: toRuns(s.Kind, looked.List), Older: mcp.Position(looked.Older), Looked: looked.Looked, Cut: looked.Cut}
	found.Oldest, _, err = f.traces.Oldest(ctx, s.Kind)
	return found, err
}

func toRuns(kind event.Kind, list []trace.Summary) (runs []mcp.Run) {
	for _, s := range list {
		runs = append(runs, mcp.Run{Kind: kind, ID: s.MessageID, Row: s.ID, Time: s.Time, Name: s.Name, Path: s.Path, User: s.User, Outcome: s.Outcome, Status: s.Status, Ms: s.Ms,
			Queries: s.Queries, Errors: s.Errors, DetailsDropped: s.DetailsDropped})
	}
	return runs
}

func (r reading) run(ctx context.Context, id string) (d mcp.RunDetail, err error) {
	f, done, err := r.open(ctx)
	if err != nil {
		return d, err
	}
	defer done()
	e, err := f.message(ctx, id)
	if errors.Is(err, trace.ErrNotFound) {
		return d, mcp.Problem("Nothing has this id, or it was deleted because of its age. When it is the id of a trace, search finds what has it.")
	}
	if err != nil {
		return d, err
	}
	d.Event = *e
	members, err := f.issues.OfMessage(ctx, *e)
	if err != nil {
		return d, err
	}
	for _, m := range members {
		d.Errors = append(d.Errors, mcp.Failure{ID: m.Occurrence, IssueID: m.IssueID, In: event.Event{Errors: m.Errors}})
	}
	d.Same, err = f.sameTrace(ctx, e.Trace, time.UnixMilli(e.Time), func(_ *issue.Occurrence, message string) bool { return message == id })
	return d, err
}

func (r reading) began(ctx context.Context, id int64) (*mcp.Beginning, error) {
	f, done, err := r.open(ctx)
	if err != nil {
		return nil, err
	}
	defer done()
	b, noted, err := f.deploys.Began(ctx, id)
	if err != nil || !noted {
		return nil, err
	}
	app := event.App{Commit: b.Commit, Release: b.Release, Environment: b.Environment}
	return &mcp.Beginning{App: app, At: time.UnixMilli(b.At), Back: b.Back, Alone: b.Alone}, nil
}

func (r reading) around(ctx context.Context, app event.App, at time.Time) (around mcp.Around, err error) {
	f, done, err := r.open(ctx)
	if err != nil {
		return around, err
	}
	defer done()
	found, err := f.deploys.Around(ctx, app.Environment, deploy.VersionOf(app), at)
	if err != nil {
		return around, err
	}
	if found.Oldest > 0 {
		around.Oldest = time.UnixMilli(found.Oldest)
	}
	if found.This != nil {
		this := toStretch(*found.This)
		around.This = &this
	}
	for _, s := range found.Before {
		around.Before = append(around.Before, toStretch(s))
	}
	for _, s := range found.Near {
		around.Near = append(around.Near, toStretch(s))
	}
	return around, nil
}

func toStretch(s deploy.Stretch) mcp.Stretch {
	return mcp.Stretch{App: event.App{Commit: s.Commit, Release: s.Release}, From: time.UnixMilli(s.From), To: time.UnixMilli(s.To)}
}

var costOrders = map[string]metric.Order{"total": metric.ByTotal, "count": metric.ByCount, "failed": metric.ByFailed, "slowest": metric.BySlowest}

func (r reading) costs(ctx context.Context, s mcp.CostSearch) (c mcp.Costs, err error) {
	f, done, err := r.open(ctx)
	if err != nil {
		return c, err
	}
	defer done()
	kind := s.Kind
	if kind == mcp.Statements {
		kind = metric.Query
	}
	until := time.Now()
	if !s.Until.IsZero() { // without the hour that it is in, so that the next time can begin there
		if until, _, err = f.metrics.Began(ctx, s.Until); err != nil {
			return c, err
		}
	}
	names, err := f.metrics.Names(ctx, kind, s.Since, until, costOrders[s.Order], s.Limit)
	if err != nil {
		return c, err
	}
	if s.Name != "" {
		if names.List, err = f.named(ctx, kind, s.Name, s.Since, until); err != nil {
			return c, err
		}
		names.All = len(names.List)
	}
	first, some, err := f.metrics.First(ctx, kind)
	if some && first.After(names.From) && first.Before(until) { // Lens was not there before
		names.From = first
	}
	return mcp.Costs{List: toCosts(s.Kind, names.List), All: names.All, Count: names.Count, Failed: names.Failed, From: names.From, To: until, HasOthers: names.Rest}, err
}

// named adds up one name, also when it is not among the first ones.
func (f features) named(ctx context.Context, kind, name string, from, to time.Time) ([]metric.Named, error) {
	hours, err := f.metrics.Hours(ctx, kind, name, from, to)
	if err != nil || len(hours) == 0 {
		return nil, err
	}
	sum := metric.Named{Name: name}
	for _, h := range hours {
		sum.Count, sum.Failed, sum.TotalMs, sum.MaxMs = sum.Count+h.Count, sum.Failed+h.Failed, sum.TotalMs+h.TotalMs, max(sum.MaxMs, h.MaxMs)
	}
	return []metric.Named{sum}, nil
}

func toCosts(kind string, list []metric.Named) (costs []mcp.Cost) {
	for _, n := range list {
		costs = append(costs, mcp.Cost{Kind: kind, Name: n.Name, Others: n.Name == metric.Rest, Count: n.Count, Failed: n.Failed, TotalMs: n.TotalMs, MaxMs: n.MaxMs})
	}
	return costs
}

func (r reading) search(ctx context.Context, text string) (s mcp.SearchResult, err error) {
	f, done, err := r.open(ctx)
	if err != nil {
		return s, err
	}
	defer done()
	for _, kind := range []event.Kind{event.Request, event.Job, event.Command, event.Cron} {
		at, some, err := f.traces.Oldest(ctx, kind)
		if err != nil {
			return s, err
		}
		if some && (s.Oldest.IsZero() || at.Before(s.Oldest)) {
			s.Oldest = at
		}
	}
	if id, isID := mcp.ReadID(text); isID {
		s.IsID = true
		s.Same, err = f.withID(ctx, id)
		return s, err
	}
	words := db.NewWords(text)
	if s.Issues, err = f.findIssues(ctx, issue.Search{Words: words, Limit: foundAtMost, Within: searchTime}); err != nil {
		return s, err
	}
	s.Cut = s.Issues.Cut
	kinds := map[string]string{mcp.Statements: metric.Query}
	for _, kind := range []event.Kind{event.Request, event.Job, event.Command, event.Cron} {
		kinds[string(kind)] = string(kind)
		found, err := f.traces.Newest(ctx, trace.Search{Kind: kind, Words: words, Limit: foundAtMost, Within: searchTime})
		if err != nil {
			return s, err
		}
		s.Runs = append(s.Runs, toRuns(kind, found.List)...)
		s.Cut = s.Cut || found.Cut
	}
	for _, name := range []string{string(event.Request), string(event.Job), string(event.Command), string(event.Cron), mcp.Statements} {
		found, err := f.metrics.Find(ctx, kinds[name], words, searchTime)
		if err != nil {
			return s, err
		}
		s.Names = append(s.Names, toCosts(name, found.List[:min(foundAtMost, len(found.List))])...)
		s.Cut = s.Cut || !found.From.IsZero()
	}
	return s, nil
}

// withID looks for a message, for errors that came in one that is deleted, and for a trace.
func (f features) withID(ctx context.Context, id string) (s mcp.SameTrace, err error) {
	e, err := f.message(ctx, id)
	if err == nil {
		s.Runs = []mcp.Run{mcp.RunOf(*e)}
		return s, nil
	}
	if !errors.Is(err, trace.ErrNotFound) {
		return s, err
	}
	occurrences, err := f.issues.ByMessage(ctx, id)
	if err != nil {
		return s, err
	}
	for _, o := range occurrences {
		s.Failures = append(s.Failures, toFailure(o))
	}
	if len(occurrences) > 0 {
		return s, nil
	}
	return f.sameTrace(ctx, id, time.Now(), func(*issue.Occurrence, string) bool { return false })
}

// setStatus does what the dashboard does. The database is checked before: to open it for writing would upgrade it.
func (r reading) setStatus(ctx context.Context, id int64, resolved bool) error {
	_, done, err := r.open(ctx)
	if err != nil {
		return err
	}
	done()
	store, err := db.Open(r.database)
	if err != nil {
		return err
	}
	defer store.Close()
	issues := issue.New(store, nil)
	if resolved {
		err = issues.Resolve(ctx, id, byAssistant, false, time.Now())
	} else {
		err = issues.Reopen(ctx, id, byAssistant, time.Now())
	}
	if errors.Is(err, issue.ErrNotFound) {
		return mcp.Problem(fmt.Sprintf("There is no issue %d.", id))
	}
	return err
}
