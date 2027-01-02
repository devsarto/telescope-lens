package mcp

import (
	"cmp"
	"context"
	"fmt"
	"slices"
	"strings"
	"time"

	"lensd/internal/event"
)

// What an overview has at most. The parts have all.
const (
	stackShown      = 20
	stepsBefore     = 20 // the error that the issue is about
	stepsAfter      = 5
	statementsShown = 8
	inputShown      = 1 // pieces
	inputPiece      = 1000
	otherErrors     = 10
)

type issueArgs struct {
	ID    int64  `json:"id"`
	Error int64  `json:"error"`
	Part  string `json:"part"`
	From  int    `json:"from"`
}

func (q questions) getIssue(ctx context.Context, a *answer, args issueArgs) error {
	if _, err := partOf(args.Part); err != nil {
		return err
	}
	d, err := q.lens.Issue(ctx, args.ID, args.Error)
	if err != nil {
		return err
	}
	i := d.Issue
	a.say("%s", issueLine(i))
	if i.Mixed {
		a.say("One function had too many different errors of this class, and these are the rest of them: each can have another cause.")
	}
	if d.Number == 0 {
		a.say("None of its errors is kept.")
		return nil
	}
	e := d.This.In
	a.say("Error %d, number %d of %d that are kept (1 is the newest), happened %s.", d.This.ID, d.Number, d.Kept, time.UnixMilli(e.Time))
	sayVersion(a, e.App)
	a.say("find_commit with issue: %d says since which version it is there, and how to find the commit that likely caused it.", i.ID)

	ask := own(fmt.Sprintf("get_issue with id: %d, error: %d,", i.ID, d.This.ID))
	p := parts{errors: e.Errors, work: e, ask: ask, this: e.Errors}
	if d.Work != nil {
		p.work = *d.Work
	}
	if args.Part != "" && args.Part != "overview" {
		p.show(a, args.Part, args.From)
		return nil
	}
	switch {
	case d.Work != nil:
		a.say("It happened in this %s: %s", kindNames[e.Kind], runLine(RunOf(*d.Work)))
	case e.Kind != event.Failure:
		a.say("It happened in the %s %s, path %s, user %s. The details of that were deleted because of their age.", kindNames[e.Kind], e.Name, e.Path, e.User)
	default:
		a.say("It came on its own, as errors in a browser do.%s%s", unlessEmpty(" Page ", cmp.Or(e.Path, e.Name)), unlessEmpty(" User ", e.User))
	}
	p.overview(a)
	if !a.sameTrace(d.Same) {
		a.say("Nothing else that is kept has the same trace.")
	}
	if len(d.Newest) > 1 {
		a.say("The newest errors of this issue. get_issue with error: <number> shows one:")
		for _, one := range d.Newest {
			a.say("  %d %s in %s %s, environment %s, commit %s", one.ID, time.UnixMilli(one.In.Time), kindNames[one.In.Kind], cmp.Or(one.In.Name, one.In.Path), one.In.App.Environment, commitOf(one.In.App))
		}
	}
	return nil
}

// unlessEmpty is a sentence, or nothing.
func unlessEmpty(title own, text string) own {
	if text == "" {
		return ""
	}
	return title + recorded(text, 300) + "."
}

type runArgs struct {
	ID   string `json:"id"`
	Part string `json:"part"`
	From int    `json:"from"`
}

func (q questions) getRun(ctx context.Context, a *answer, args runArgs) error {
	if _, err := partOf(args.Part); err != nil {
		return err
	}
	id, ok := ReadID(args.ID)
	if !ok {
		return Problem("id must be 32 characters of 0-9a-f: list_runs, get_issue and search give it.")
	}
	d, err := q.lens.Run(ctx, id)
	if err != nil {
		return err
	}
	e := d.Event
	a.say("%s", runLine(RunOf(e)))
	sayVersion(a, e.App)
	p := parts{errors: e.Errors, work: e, ask: own(fmt.Sprintf("get_run with id: \"%s\",", id))}
	if args.Part != "" && args.Part != "overview" {
		p.show(a, args.Part, args.From)
		return nil
	}
	facts, _ := event.ReadFacts(e.Facts) // checked before it was stored
	for _, f := range facts {
		a.say("Fact %s: %s", f.Name, f.Value)
	}
	for _, one := range d.Errors {
		first := event.Error{}
		if len(one.In.Errors) > 0 {
			first = one.In.Errors[0]
		}
		if one.IssueID == 0 {
			a.say("Error %s has no issue.", first.Class)
		} else {
			a.say("Error %s is of issue #%d.", first.Class, one.IssueID)
		}
	}
	p.overview(a)
	if !a.sameTrace(d.Same) {
		a.say("Nothing else that is kept has the same trace.")
	}
	return nil
}

// ReadID takes the id of a message or of a trace.
func ReadID(text string) (id string, ok bool) {
	id = strings.ToLower(strings.TrimSpace(text))
	return id, len(id) == 32 && strings.Trim(id, "0123456789abcdef") == ""
}

func partOf(asked string) (string, error) {
	return oneOf("part", asked, "overview", "stack", "timeline", "statements", "input")
}

// sayVersion has all that leads to the code that ran, the commit whole.
func sayVersion(a *answer, app event.App) {
	release := recorded(app.Release, 200)
	if app.Release == "" || event.IsCommit(app.Release) {
		release = "has no other name"
	}
	a.say("Commit that ran: %s. Release %s, environment %s, recorded by %s %s.", commitOf(app), release, app.Environment, app.SDK.Name, app.SDK.Version)
}

// commitOf: a release can be a commit itself, and is then not sent twice.
func commitOf(app event.App) own {
	for _, one := range []string{app.Commit, app.Release} {
		if event.IsCommit(one) {
			return own(one)
		}
	}
	return "not known"
}

// parts are the lists of one error or one piece of work.
type parts struct {
	errors []event.Error
	work   event.Event
	this   []event.Error // what an issue is about; empty for a piece of work
	ask    own           // how to ask for more of them
}

func (p parts) show(a *answer, part string, from int) {
	all := func(title own, list []own) {
		if len(list) == 0 {
			a.say("There is no %s here.", own(part))
			return
		}
		if from > len(list) {
			a.say("The %s has only %d lines.", own(part), len(list))
			return
		}
		a.say("%s", title)
		a.items(list, from-1, len(list), p.more(part))
	}
	switch part {
	case "stack":
		all(stackTitle, stackLines(p.errors, true))
	case "timeline":
		all(timelineTitle, stepLines(p.work))
	case "statements":
		all(statementsTitle, statementLines(p.work, 2000))
	case "input":
		all(inputTitle, inputLines(p.work))
	}
}

func (p parts) more(part string) own { return p.ask + own(fmt.Sprintf(" part: %q,", part)) }

const (
	stackTitle      own = "Stack, where it was thrown first. Paths are from the root of the application:"
	timelineTitle   own = "Timeline, from the beginning of the work:"
	statementsTitle own = "Database statements, the most expensive first:"
	inputTitle      own = "Input, with the secrets masked, as JSON in pieces:"
)

func (p parts) overview(a *answer) {
	if len(p.errors) > 0 {
		a.say("%s", stackTitle)
		a.items(stackLines(p.errors, false), 0, stackShown, p.more("stack"))
		if hidden := len(stackLines(p.errors, true)) - len(stackLines(p.errors, false)); hidden > 0 {
			a.note("  (Calls in libraries are left out. To see them: %s from: 1)", p.more("stack"))
		}
	}
	if steps := stepLines(p.work); len(steps) > 0 {
		from, to := 0, stepsBefore+stepsAfter
		if at := p.stepOfThis(); at >= 0 {
			from, to = max(0, at-stepsBefore), at+1+stepsAfter
		}
		a.say("%s", timelineTitle)
		a.items(steps, from, to, p.more("timeline"))
	}
	if list := statementLines(p.work, 500); len(list) > 0 {
		a.say("%s", statementsTitle)
		a.items(list, 0, statementsShown, p.more("statements"))
	}
	if list := inputLines(p.work); len(list) > 0 {
		a.say("%s", inputTitle)
		a.items(list, 0, inputShown, p.more("input"))
	}
	if p.work.DetailsDropped {
		a.say("Some details were too long or broken, and were dropped before they were stored.")
	}
}

// stackLines has each error and its calls. Without the libraries it keeps the place where it was thrown.
func stackLines(errors []event.Error, libraries bool) []own {
	var list []own
	for i, e := range errors {
		word := own("")
		if e.Cause {
			word = "caused by "
		} else if i > 0 {
			word = "another error: "
		}
		list = append(list, own(fmt.Sprintf("%s%s: %s", word, recorded(e.Class, 300), recorded(e.Message, 2000))))
		hasOwn := slices.ContainsFunc(e.Frames, func(f event.Frame) bool { return f.InApp })
		for at, f := range e.Frames {
			if libraries || f.InApp || at == 0 || !hasOwn && at < 5 {
				list = append(list, frameLine(f))
			}
		}
	}
	return list
}

// frameLine has the file whole: somebody opens it. The lines around it are there when a source map had them.
func frameLine(f event.Frame) own {
	line := "  "
	if f.File == "" {
		line += "(built in)"
	} else {
		line += fmt.Sprintf("%s:%d", recorded(f.File, 1000), f.Line)
	}
	if f.Function != "" {
		line += fmt.Sprintf(" in %s", recorded(f.Function, 300))
	}
	if !f.InApp {
		line += " (library)"
	}
	switch f.NoMap {
	case "":
	case event.NotInAScript:
		line += " (what the browser named, which is no script)"
	default:
		line += " (a place in a built script, not in its source)"
	}
	if f.Code != "" {
		number := f.CodeFrom
		for text := range strings.SplitSeq(f.Code, "\n") {
			mark := " "
			if number == f.Line {
				mark = ">"
			}
			line += fmt.Sprintf("\n     %s %d %s", mark, number, recorded(text, 200))
			number++
		}
	}
	return own(line)
}

var knownSteps = []event.StepType{event.StepQuery, event.StepError, "log", "http", "mail", "notification", "cache", "event", "job", "model", "gate", "redis"}

// stepsTogether counts how often a statement ran one after the other, from a place on: a loop is one line.
func stepsTogether(steps []event.Step, from int) int {
	n := 1
	for first := steps[from]; first.Type == event.StepQuery && first.Ref != nil && from+n < len(steps); n++ {
		next := steps[from+n]
		if next.Type != event.StepQuery || next.Ref == nil || *next.Ref != *first.Ref {
			break
		}
	}
	return n
}

func stepLines(e event.Event) []own {
	var list []own
	for i, n := 0, 0; i < len(e.Timeline); i += n {
		n = stepsTogether(e.Timeline, i)
		s := e.Timeline[i]
		ms := 0.0
		for _, one := range e.Timeline[i : i+n] {
			ms += one.Ms
		}
		text := s.Text
		switch {
		case s.Ref == nil:
		case s.Type == event.StepQuery && *s.Ref < len(e.Queries):
			text = e.Queries[*s.Ref].SQL
		case s.Type == event.StepError && *s.Ref < len(e.Errors):
			text = e.Errors[*s.Ref].Class + ": " + e.Errors[*s.Ref].Message
		}
		kind := own(s.Type)
		if !slices.Contains(knownSteps, s.Type) {
			kind = recorded(string(s.Type), 50)
		}
		line := fmt.Sprintf("%s %s %s", offset(s.At), kind, recorded(text, 300))
		if ms > 0 {
			line += fmt.Sprintf(", took %s", took(ms))
		}
		if n > 1 {
			line += fmt.Sprintf(", %d times one after the other", n)
		}
		list = append(list, own(line))
	}
	return list
}

// stepOfThis is the line of the error that an issue is about, or -1.
func (p parts) stepOfThis() int {
	if len(p.this) == 0 {
		return -1
	}
	for line, i := 0, 0; i < len(p.work.Timeline); line++ {
		s := p.work.Timeline[i]
		if s.Type == event.StepError && s.Ref != nil && *s.Ref < len(p.work.Errors) {
			if e := p.work.Errors[*s.Ref]; e.Class == p.this[0].Class && e.Message == p.this[0].Message && slices.Equal(e.Frames, p.this[0].Frames) {
				return line
			}
		}
		i += stepsTogether(p.work.Timeline, i)
	}
	return -1
}

// offset can be below 0: an error in a browser has its steps before it.
func offset(ms float64) own {
	if ms < 0 {
		return "-" + took(-ms)
	}
	return took(ms)
}

func statementLines(e event.Event, limit int) []own {
	queries := slices.Clone(e.Queries)
	slices.SortStableFunc(queries, func(a, b event.Query) int { return cmp.Compare(b.Ms, a.Ms) })
	var list []own
	for _, q := range queries {
		line := fmt.Sprintf("%s: %s, %s in all", recorded(q.SQL, limit), times(int64(q.N)), took(q.Ms))
		if q.File != "" {
			line += fmt.Sprintf(", run at %s", recorded(q.Place(), 300))
		}
		list = append(list, own(line))
	}
	return list
}

// inputLines cuts it into pieces that do not split a character.
func inputLines(e event.Event) []own {
	var list []own
	piece := strings.Builder{}
	for _, r := range string(e.Input) {
		piece.WriteRune(r)
		if piece.Len() >= inputPiece {
			list = append(list, recorded(piece.String(), 2*inputPiece))
			piece.Reset()
		}
	}
	if piece.Len() > 0 {
		list = append(list, recorded(piece.String(), 2*inputPiece))
	}
	return list
}

// sameTrace returns false when there is nothing.
func (a *answer) sameTrace(s SameTrace) bool {
	if len(s.Failures)+len(s.Runs) == 0 {
		return false
	}
	a.say("Caused by the same action (they have one trace):")
	for _, one := range s.Failures {
		first := event.Error{}
		if len(one.In.Errors) > 0 {
			first = one.In.Errors[0]
		}
		a.say("  error %d of issue #%d, %s: %s: %s", one.ID, one.IssueID, time.UnixMilli(one.In.Time), first.Class, first.Message)
	}
	for _, one := range s.Runs {
		a.say("  %s", runLine(one))
	}
	if s.More {
		a.note("  (There can be more: these are the nearest in time.)")
	}
	return true
}
