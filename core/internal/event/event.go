package event

import (
	"encoding/json/jsontext"
	"fmt"
	"regexp"
)

// Version is the one version of the format this program reads.
const Version = 1

type Kind string

const (
	Request Kind = "request"
	Job     Kind = "job"
	Command Kind = "command"
	Cron    Kind = "cron"
	Failure Kind = "error"
)

type Outcome string

const (
	OK     Outcome = "ok"
	Failed Outcome = "failed"
	// Skipped is a job or a cron run that was due and did not run.
	Skipped Outcome = "skipped"
)

type Event struct {
	V        int     `json:"v"`
	ID       string  `json:"id"`
	Kind     Kind    `json:"kind"`
	Time     int64   `json:"time"` // unix milliseconds
	Trace    string  `json:"trace"`
	App      App     `json:"app"`
	Name     string  `json:"name"`
	Outcome  Outcome `json:"outcome"`
	Status   int     `json:"status"`
	Ms       float64 `json:"ms"`
	User     string  `json:"user"`
	Errors   []Error `json:"errors"`
	Queries  []Query `json:"queries"`
	Timeline []Step  `json:"timeline"`

	Path  string         `json:"path"`
	Input jsontext.Value `json:"input"` // a JSON object as it was sent, or nil
	Facts jsontext.Value `json:"facts"` // the same; ReadFacts has them one by one

	// More is an object with what the application chose to send besides, such as its session. It can be about a person, so it
	// is only for the page of this message: never for an issue, an alert, an assistant or a provider of AI.
	More jsontext.Value `json:"more,omitzero"`

	// DetailsDropped says that there was more than is kept here. The SDK sets it when it leaves out
	// Timeline, Queries, Input or the errors after the first to fit the line, Check when it drops
	// Queries, Timeline, Input, Facts, More or a Cause because they break a rule.
	DetailsDropped bool `json:"details_dropped"`
}

type App struct {
	Release     string `json:"release"`
	Commit      string `json:"commit"` // in Git; empty when Release is the commit, or nobody knows it
	Environment string `json:"environment"`
	Host        string `json:"host"`              // the name of the server
	Language    string `json:"language,omitzero"` // and its version, such as PHP 8.5
	Framework   string `json:"framework,omitzero"`
	SDK         SDK    `json:"sdk"`
}

type SDK struct {
	Name    string `json:"name"`
	Version string `json:"version"`
}

// Error is one error and its call stack; the first frame is where it was thrown.
type Error struct {
	Class   string  `json:"class"`
	Message string  `json:"message"`
	Frames  []Frame `json:"frames"`
	// Cause says that this error led to the one before it in the list. Never set on the first.
	Cause bool `json:"cause"`
}

type Frame struct {
	File     string `json:"file"`
	Line     int    `json:"line"`
	Column   int    `json:"column"`
	Function string `json:"function"`
	InApp    bool   `json:"in_app"`

	// Code is the lines around Line, with a newline between them, and CodeFrom the number of the first. The SDK sends them for
	// the first place in the application; for a script of a browser lensd adds them: see the package sourcemap.
	Code     string `json:"code"`
	CodeFrom int    `json:"code_from"`
	// The rest is only what lensd knows. Parse drops what a message has there.
	NoMap   NoMap  `json:"no_map"` // why this is still a place in the script, and not in its source
	DebugID string `json:"-"`      // of the script, when the browser knows it
	OwnHost bool   `json:"-"`      // the script came over HTTP from the host of the page
}

// NoMap is empty when a source map was used, or when the place is not from a browser. Only then it is a file of the
// application that one can rely on: strangers write the others.
type NoMap string

const (
	NoMapThere      NoMap = "none"
	NoMapSurelyFits NoMap = "unsure" // there is one for a script with this name, which can be of another build
	MapHasNoPlace   NoMap = "place"  // the map says nothing about this place
	MapNotReadable  NoMap = "unreadable"
	NotInAScript    NoMap = "page"    // a browser named something else, such as the page itself
	MapEndsBefore   NoMap = "outside" // the script of the map has no such place, or the browser did not say which it is
)

// Query is one statement, however often it ran.
type Query struct {
	SQL string  `json:"sql"`
	N   int     `json:"n"`
	Ms  float64 `json:"ms"` // of all runs together

	// Where the application ran it, or one of the places. Empty when the SDK does not say it.
	File       string `json:"file,omitzero"`
	Line       int    `json:"line,omitzero"`
	Connection string `json:"connection,omitzero"` // the application's name for the database
}

// Place is file:line, as far as it is known.
func (q Query) Place() string {
	if q.Line == 0 {
		return q.File
	}
	return fmt.Sprint(q.File, ":", q.Line)
}

// repeated is how often one piece of work has to read with the same statement until that should have been one.
const repeated = 10

var reads = regexp.MustCompile(`(?i)^\s*select\b`)

// IsRepeated says whether the application asks for many things one by one, which is known as N+1. Writing many is not that.
func (q Query) IsRepeated() bool { return q.N >= repeated && reads.MatchString(q.SQL) }

type StepType string

// The types with a meaning of their own. Others are allowed.
const (
	StepQuery StepType = "query"
	StepError StepType = "error"
)

// Step is one thing that happened during the work.
type Step struct {
	Type StepType `json:"type"`
	At   float64  `json:"at"` // milliseconds since the event's Time
	Ms   float64  `json:"ms"`
	Ref  *int     `json:"ref"` // place in Queries or Errors; a pointer because 0 is a place too
	Text string   `json:"text"`

	More jsontext.Value `json:"more,omitzero"` // as in Event
}
