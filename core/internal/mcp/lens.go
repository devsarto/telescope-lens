package mcp

import (
	"context"
	"time"

	"lensd/internal/event"
)

// Lens answers what the tools ask. Each function reads the database as it is at that moment.
type Lens struct {
	Issues func(context.Context, IssueSearch) (Found[Issue], error)
	// Issue takes the id of one of its errors too, or 0 for the newest.
	Issue  func(ctx context.Context, id, failure int64) (IssueDetail, error)
	Runs   func(context.Context, RunSearch) (FoundRuns, error)
	Run    func(ctx context.Context, id string) (RunDetail, error)
	Costs  func(context.Context, CostSearch) (Costs, error)
	Search func(ctx context.Context, text string) (SearchResult, error)
	// Began is with which version an issue began, or came back after it was resolved; nil when that was not noted.
	Began func(ctx context.Context, issue int64) (*Beginning, error)
	// Around is what ran in the environment of an application at a time and before it.
	Around func(ctx context.Context, app event.App, at time.Time) (Around, error)
	// SetStatus is nil when nothing may be changed.
	SetStatus func(ctx context.Context, issue int64, resolved bool) error
	// Last is when the newest message began, or the zero time. It is asked when there is nothing to show.
	Last func(context.Context) (time.Time, error)
}

// Problem is an error that the assistant can do something about, in the words of Lens. It must not have recorded text.
type Problem string

func (p Problem) Error() string { return string(p) }

// Position is a place in a list that is sorted by time. The empty one is before the newest.
type Position struct {
	Time time.Time
	ID   int64
}

// Found is a part of a list, the newest first.
type Found[T any] struct {
	List   []T
	Older  Position // where to go on; empty when there is nothing older
	Looked int64
	Cut    bool // it stopped looking before the list was full
}

type IssueSearch struct {
	Status      string // open or resolved; empty is both
	Environment string
	Text        string
	Since       time.Time
	New         bool // it never happened before Since
	Before      Position
	Limit       int
}

type Issue struct {
	ID                  int64
	Class, Message      string
	Place               string // file:line
	Mixed               bool   // various errors, what one function had over its limit
	Resolved            bool
	CameBack            bool
	Count               int64
	FirstSeen, LastSeen time.Time
}

// Failure is one time an issue happened.
type Failure struct {
	ID, IssueID int64
	// In is what came with it. Its ID is that of the whole request, job or other work, and its Errors begin with this one.
	In event.Event
}

type IssueDetail struct {
	Issue  Issue
	Kept   int       // how many failures are kept
	Newest []Failure // some of these, without queries and timeline
	Number int       // the place of This among the kept ones; the newest is 1, and 0 says that none is kept
	This   Failure
	Work   *event.Event // what it happened in; nil when it came on its own, or that is deleted
	Same   SameTrace
}

// SameTrace is what else one action caused.
type SameTrace struct {
	Failures []Failure
	Runs     []Run
	More     bool // there can be more than these
}

// Run is one line about a request, job, command or cron run.
type Run struct {
	Kind           event.Kind
	ID             string
	Row            int64 // with Time its Position in a list
	Time           time.Time
	Name, Path     string
	User           string
	Outcome        event.Outcome
	Status         int
	Ms             float64
	Queries        int64
	Errors         int
	DetailsDropped bool // there can have been more of these two
}

type RunSearch struct {
	Kind        event.Kind
	Name, Text  string
	Failed      bool
	FromMs      float64
	Since       time.Time
	Before      Position
	SlowestOnly bool // the slowest first, of those it can look at
	Limit       int
}

type FoundRuns struct {
	Found[Run]
	Oldest time.Time // of this kind that is kept; the zero time when there is none
}

type RunDetail struct {
	Event  event.Event
	Errors []Failure // all of it, each with the ones that led to it; IssueID is 0 when it has no issue, ID when it is not kept
	Same   SameTrace
}

// Beginning is the first error of an issue, or the first after it was resolved.
type Beginning struct {
	App  event.App // without the SDK
	At   time.Time
	Back bool
	// Alone: it came with no request or other work, as from a browser.
	Alone bool
}

// Stretch is a time in which one version ran, from the first message of it that Lens got to one of the last.
type Stretch struct {
	App      event.App // only the commit and the release
	From, To time.Time
}

type Around struct {
	Oldest time.Time // when the first stretch that is still noted began; the zero time when there is none
	This   *Stretch  // the version that was asked for; nil when it was not noted around that time
	Before []Stretch // the one that ran last before that began, and others that can have been the last as well
	Near   []Stretch // these and others around the time, the oldest first
}

type CostSearch struct {
	Kind  string // a kind of work, or Statements
	Name  string // only this one; empty is all
	Order string // total, count, failed or slowest
	Since time.Time
	Until time.Time // the zero time is now
	Limit int
}

// Statements is the kind for the statements of the database.
const Statements = "statement"

type Cost struct {
	Kind           string
	Name           string
	Others         bool // all names that came after the limit of an hour
	Count, Failed  int64
	TotalMs, MaxMs float64
}

type Costs struct {
	List          []Cost
	All           int
	Count, Failed int64
	From, To      time.Time // where the numbers really begin and end. They are of whole hours, or older ones of whole days
	HasOthers     bool
}

type SearchResult struct {
	// For an id:
	IsID bool
	Same SameTrace
	// For a text:
	Issues Found[Issue]
	Names  []Cost
	Runs   []Run
	Cut    bool // some of it was not looked at
	// For both:
	Oldest time.Time // request, job, command or cron run that is kept; the zero time when there is none
}
