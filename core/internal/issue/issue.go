package issue

import (
	"cmp"
	"context"
	"database/sql"
	"errors"
	"slices"
	"strings"
	"time"

	"lensd/internal/event"
)

const (
	// keepOccurrences is how many occurrences of one issue are kept, the newest.
	keepOccurrences = 50
	// maxAtSpot is how many issues one function can have for one class. One more takes all the rest.
	maxAtSpot = 20
	// maxLooked is where a search for text stops that finds little.
	maxLooked = 20_000
	// maxEnvironments is how many an issue can hold, the first. One more is not news: nobody could know the next time
	// that it was told.
	maxEnvironments = 50
)

type Status string

const (
	Open     Status = "open"
	Resolved Status = "resolved"
	Ignored  Status = "ignored" // it is counted, and nobody hears of it: see Ignore
)

type Issue struct {
	ID        int64
	Mixed     bool // various errors of one function that had too many issues; the text is only the newest one
	Class     string
	Message   string // of the newest occurrence, as Place
	Place     string // file:line
	Status    Status
	Regressed bool // it happened again after it was resolved; stays when it is resolved once more
	Count     int64
	FirstSeen time.Time
	LastSeen  time.Time

	Level        string     // error, fatal when it ended PHP, or warning when something was slow
	Culprit      string     // what ran when it happened last, as the four below
	Source       event.Kind // or Performance or Logged
	Handled      bool       // what ran was ok all the same
	Environment  string
	LastRelease  string
	FirstRelease string
	Users        int64     // how many different ones: see maxMarks
	RegressedAt  time.Time // zero when it has not
	Regressions  int64
	ResolvedAt   time.Time // zero when it is not resolved
	ResolvedBy   string
	ResolvedIn   string // release
	NextRelease  bool   // it opens again only in another release than ResolvedIn
	Assignee     string
	Snooze       Snooze

	activity []Entry // the oldest first
}

// Occurrence is one time an issue happened: what its page shows. The message it came from has more, but is
// deleted sooner. An error that came on its own has no other page, so its timeline is here.
type Occurrence struct {
	ID        int64      `json:"-"` // these five have a column of their own
	IssueID   int64      `json:"-"`
	MessageID string     `json:"-"`
	Trace     string     `json:"-"`
	Time      time.Time  `json:"-"`
	Kind      event.Kind `json:"kind"`
	Name      string     `json:"name"` // of the request, job, command or cron run
	Path      string     `json:"path"`
	User      string     `json:"user"`
	App       event.App  `json:"app"`
	Status    int        `json:"status"`
	Browser   string     `json:"browser"` // the family of what sent the request, and of its system
	OS        string     `json:"os"`
	// Errors begins with the error of the issue. Those that led to it follow.
	Errors   []event.Error `json:"errors"`
	Queries  []event.Query `json:"queries"` // what the timeline points to
	Timeline []event.Step  `json:"timeline"`
	// DetailsDropped is the message's: see event.Event.
	DetailsDropped bool `json:"details_dropped"`
}

// News is an issue that is new, was resolved and came back, or happened in an environment for the first time since one of
// these. A mixed one comes back too, though not as a regression: nobody is looking at it any more.
type News struct {
	Issue    Issue
	CameBack bool        // now, or before it happened in this environment
	App      event.App   // where its newest error happened
	AlsoIn   []event.App // the newest in each other environment of this batch
	// Before is where it happened since it was new or came back, when this batch has another environment. Empty when it is
	// new or comes back now. An empty name is one that an error did not say.
	Before []string
	// First is the error that it is new or came back with. Nil when it only happened in another environment.
	First *First
}

type First struct {
	App   event.App
	At    time.Time
	Alone bool // it came on its own, as from a browser
}

// Tell is called inside the transaction that stores the issues. An error it returns undoes that.
type Tell func(ctx context.Context, tx *sql.Tx, news []News) error

// Counted is how often an issue happened at about one time.
type Counted struct {
	Issue int64
	Time  int64 // unix milliseconds
	Times int64
}

type Issues struct {
	db   *sql.DB
	tell Tell
	// Count hears of each error that is stored, inside that transaction. Nil when nobody counts them by the hour.
	Count func(ctx context.Context, tx *sql.Tx, list []Counted) error
	// Merged hears, inside the transaction, that an issue is gone because it became part of another one. Nil as above.
	Merged func(ctx context.Context, tx *sql.Tx, from, into int64) error
}

// New takes who wants to hear about news: nil when nobody does.
func New(db *sql.DB, tell Tell) *Issues { return &Issues{db: db, tell: tell} }

const hourMs = int64(time.Hour / time.Millisecond)

// hours counts the errors of an issue by the hour.
func (g *issueGroup) hours(issue int64) (list []Counted) {
	for _, h := range g.happenings { // sorted by time
		if n := len(list); n > 0 && list[n-1].Time/hourMs == h.in.Time/hourMs {
			list[n-1].Times++
		} else {
			list = append(list, Counted{issue, h.in.Time, 1})
		}
	}
	return list
}

// Process counts each error in the batch. An issue is written once, however many of its errors are there.
func (i *Issues) Process(ctx context.Context, tx *sql.Tx, batch []event.Event) error {
	var news []News
	var counted []Counted
	for _, g := range group(batch) {
		if err := g.stayWithinLimit(ctx, tx); err != nil {
			return err
		}
		saved, err := save(ctx, tx, g)
		if err != nil {
			return err
		}
		if err := errors.Join(noteUsers(ctx, tx, &saved, g.happenings), wake(ctx, tx, &saved, time.Now())); err != nil {
			return err
		}
		counted = append(counted, g.hours(saved.ID)...)
		isNew := saved.Count == int64(len(g.happenings))
		// What is slow is worth seeing and not worth waking anyone for.
		if saved.Status != Ignored && saved.Source != Performance && (isNew || saved.cameBack || len(saved.before) > 0) {
			apps := appsOf(g.after(saved.resolved))
			one := News{Issue: saved.Issue, CameBack: saved.resolved > 0 || saved.Regressed, App: apps[0], AlsoIn: apps[1:], Before: saved.before}
			if isNew || saved.cameBack {
				first := g.after(saved.resolved)[0].in
				one.First = &First{first.App, time.UnixMilli(first.Time), first.Kind == event.Failure}
			}
			news = append(news, one)
		}
		for _, h := range g.newest() {
			if err := insertOccurrence(ctx, tx, saved.ID, h); err != nil {
				return err
			}
		}
		if err := deleteOccurrencesOverLimit(ctx, tx, saved.ID); err != nil {
			return err
		}
	}
	if i.Count != nil && len(counted) > 0 {
		if err := i.Count(ctx, tx, counted); err != nil {
			return err
		}
	}
	if len(news) == 0 || i.tell == nil {
		return nil
	}
	return i.tell(ctx, tx, news)
}

// happening is one error, with those that led to it, and the message it came in.
type happening struct {
	in     *event.Event
	first  int // where the errors begin in the message
	errors []event.Error
	slow   string // what was slow, when this is no error: see slowness
}

// happenings leaves the errors that led to another one with that one: they are the same problem.
func happenings(e *event.Event) []happening {
	var list []happening
	for i := range e.Errors {
		if i == 0 || !e.Errors[i].Cause {
			list = append(list, happening{in: e, first: i})
		}
		h := &list[len(list)-1]
		h.errors = e.Errors[h.first : i+1]
	}
	return list
}

func (h happening) occurrence() Occurrence {
	e := h.in
	o := Occurrence{Kind: e.Kind, Name: e.Name, Path: e.Path, User: e.User, App: e.App, Errors: h.errors, DetailsDropped: e.DetailsDropped}
	if e.Kind == event.Request {
		o.Status = e.Status
		facts, err := event.ReadFacts(e.Facts)
		for _, f := range facts {
			switch {
			case err != nil:
			case f.Name == "browser":
				o.Browser = f.Value
			case f.Name == "os":
				o.OS = f.Value
			}
		}
	}
	if e.Kind == event.Failure {
		o.Queries, o.Timeline = e.Queries, h.timeline()
	}
	return o
}

// timeline is the message's, without its other errors: they are not in this occurrence.
func (h happening) timeline() []event.Step {
	var steps []event.Step
	for _, step := range h.in.Timeline {
		if step.Type == event.StepError {
			place := *step.Ref - h.first
			if place < 0 || place >= len(h.errors) {
				continue
			}
			step.Ref = &place
		}
		steps = append(steps, step)
	}
	return steps
}

// issueGroup is the errors of one issue in one batch.
type issueGroup struct {
	fingerprint string
	spot        string
	mixed       bool        // see stayWithinLimit
	happenings  []happening // sorted by time
}

// group keeps the order in which the issues are first seen, so that the same batch is always written in
// the same way.
func group(batch []event.Event) []*issueGroup {
	var groups []*issueGroup
	known := map[string]*issueGroup{}
	texts := map[string]string{} // by message: taking the values out is slow, and errors come many at a time
	for i := range batch {
		for _, h := range append(happenings(&batch[i]), slowness(&batch[i])...) {
			key, spot := "", ""
			if h.slow != "" {
				key, spot = h.slowPrint()
			} else {
				message := h.errors[0].Message
				if _, done := texts[message]; !done {
					texts[message] = withoutValues(message)
				}
				key, spot = fingerprint(h.errors[0], texts[message])
			}
			g := known[key]
			if g == nil {
				g = &issueGroup{fingerprint: key, spot: spot}
				known[key] = g
				groups = append(groups, g)
			}
			g.happenings = append(g.happenings, h)
		}
	}
	for _, g := range groups {
		slices.SortStableFunc(g.happenings, func(a, b happening) int { return cmp.Compare(a.in.Time, b.in.Time) })
	}
	return groups
}

// stayWithinLimit turns a new issue of a function that has its number into the one for the rest: some values
// in a message cannot be recognised, and would make an issue each.
func (g *issueGroup) stayWithinLimit(ctx context.Context, tx *sql.Tx) error {
	isThere, hasRoom, err := roomFor(ctx, tx, g)
	if err != nil || isThere {
		return err
	}
	if found, err := g.follow(ctx, tx); err != nil || found {
		return err
	}
	if !hasRoom {
		g.fingerprint, g.mixed = restOf(g.spot), true
		_, err = g.follow(ctx, tx)
	}
	return err
}

// after leaves out what began before the issue was last resolved and arrives late: that opens nothing, and says nothing
// about where it happens now. 0 is for one that was not resolved.
func (g *issueGroup) after(resolved int64) []happening {
	n := slices.IndexFunc(g.happenings, func(h happening) bool { return resolved == 0 || h.in.Time > resolved })
	if n < 0 {
		return nil
	}
	return g.happenings[n:]
}

// appsOf is the newest in each environment, the newest of all first.
func appsOf(list []happening) (apps []event.App) {
	var names []string
	for _, h := range slices.Backward(list) {
		if name := h.in.App.Environment; !hasName(names, name) {
			names, apps = append(names, name), append(apps, h.in.App)
		}
	}
	return apps
}

// withEnvironments adds those of the list to the names, as long as there is room.
func withEnvironments(names []string, list []happening) []string {
	for _, h := range list {
		if name := h.in.App.Environment; len(names) < maxEnvironments && !hasName(names, name) {
			names = append(names, name)
		}
	}
	return names
}

// hasName takes Production and production for the same, as the rules of alerts do.
func hasName(names []string, name string) bool {
	return slices.ContainsFunc(names, func(one string) bool { return strings.EqualFold(one, name) })
}

func (g *issueGroup) first() happening { return g.happenings[0] }
func (g *issueGroup) last() happening  { return g.happenings[len(g.happenings)-1] }

// newest leaves out what would be deleted again at once.
func (g *issueGroup) newest() []happening {
	return g.happenings[max(0, len(g.happenings)-keepOccurrences):]
}
