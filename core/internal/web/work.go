package web

import (
	"encoding/json/jsontext"
	"slices"
	"strconv"
	"strings"
	"time"
	"unicode"
	"unicode/utf8"

	"lensd/internal/event"
)

// This file turns a message into what its page shows. Nothing here reads the database.

// What a page shows at first. The rest of a long list is there too, folded.
const (
	framesAtFirst  = 30
	stepsAtFirst   = 40
	queriesAtFirst = 15
	inputAtFirst   = 1500 // bytes
	stepText       = 240  // bytes of a statement in the timeline; the list of queries has all of it
)

// A statement that runs so often in one piece of work is mostly one in a loop, and one that takes so long is slow.
const (
	repeatedFrom = 5
	slowFrom     = 100 // ms, of one run
)

// fact is one line about a piece of work.
type fact struct {
	Name, Value string
	IsCode      bool
	Whole       string // what Value is the beginning of, or nothing
	Link        string // where the value leads, or nothing
}

var kindNames = map[event.Kind]string{event.Request: "request", event.Job: "job", event.Command: "command", event.Cron: "cron run", event.Failure: "error"}

func nameOf(kind event.Kind) string { return kindNames[kind] }

// cacheFacts are the numbers of the cache, for one and for more. They are one line: "2 hits, 39 misses, 1 write".
var cacheFacts = map[string][2]string{"cache_hits": {"hit", "hits"}, "cache_misses": {"miss", "misses"},
	"cache_writes": {"write", "writes"}, "cache_deletes": {"delete", "deletes"}}

// facts leaves out what the message does not have.
func facts(e event.Event) []fact {
	list := []fact{{Name: title(nameOf(e.Kind)), Value: e.Name, IsCode: true}, {Name: "Path", Value: e.Path, IsCode: true}}
	if e.Status != 0 {
		list = append(list, fact{Name: "Status", Value: strconv.Itoa(e.Status)})
	}
	if e.Outcome != "" { // an error on its own has none, and no time
		list = append(list, fact{Name: "Took", Value: took(e.Ms)})
	}
	if e.Time != 0 {
		list = append(list, fact{Name: "Began", Value: exact(time.UnixMilli(e.Time))})
	}
	sent, _ := event.ReadFacts(e.Facts) // checked before it was stored
	var cache []string
	for _, f := range sent {
		if words, ok := cacheFacts[f.Name]; !ok {
			list = append(list, fact{Name: title(f.Name), Value: f.Value})
		} else if f.Value == "1" {
			cache = append(cache, "1 "+words[0])
		} else {
			cache = append(cache, f.Value+" "+words[1])
		}
	}
	list = append(list, fact{Name: "Cache", Value: strings.Join(cache, ", ")})
	list = append(list, fact{Name: "User", Value: e.User}, version("Release", e.App.Release), version("Commit", e.App.Commit), fact{Name: "Environment", Value: e.App.Environment},
		fact{Name: "Recorded by", Value: strings.TrimSpace(e.App.SDK.Name + " " + e.App.SDK.Version)})
	return slices.DeleteFunc(list, func(f fact) bool { return f.Value == "" })
}

// version shortens the hash of a commit, as Git does. Twelve characters are enough to find it.
func version(name, value string) fact {
	if !event.IsCommit(value) {
		return fact{Name: name, Value: value}
	}
	return fact{Name: name, Value: value[:12], IsCode: true, Whole: value}
}

// title makes "max_tries" to "Max tries".
func title(name string) string {
	first, size := utf8.DecodeRuneInString(name)
	return string(unicode.ToUpper(first)) + strings.ReplaceAll(name[size:], "_", " ")
}

type input struct {
	Text   string
	IsLong bool
}

func newInput(e event.Event) *input {
	if len(e.Input) == 0 {
		return nil
	}
	text := slices.Clone(e.Input)
	if text.Indent(jsontext.WithIndent("  ")) != nil {
		text = e.Input
	}
	return &input{Text: string(text), IsLong: len(text) > inputAtFirst}
}

// work is one request, job, command or cron run.
type work struct {
	Kind, Name string
	Page       string // its address
	Result     string
	When       string // it began, from the error that is shown
	Issue      string // the address of its error, or nothing
	Facts      []fact
	Input      *input
	Activity   activity
}

// newWork marks an error in the timeline, when it is there. id is for newActivity.
func newWork(id string, e event.Event, this event.Error) work {
	return work{Kind: nameOf(e.Kind), Name: e.Name, Page: pageOf(e), Result: result(e), Facts: facts(e), Input: newInput(e),
		Activity: newActivity(id, e.Errors, e.Queries, e.Timeline, e.DetailsDropped, this)}
}

// stack is one error of a chain with its calls.
type stack struct {
	Class, Message string
	IsCause        bool
	Groups, Rest   []frameGroup // Rest is folded: what comes after many calls of the application's own
	RestCount      int
}

// frameGroup is a run of frames that are all the application's own, or all others.
type frameGroup struct {
	Own    bool
	Open   bool // others, shown all the same: there is no own frame
	Frames []event.Frame
}

func stacks(chain []event.Error) []stack {
	list := make([]stack, len(chain))
	for i, e := range chain {
		hasOwn := slices.ContainsFunc(e.Frames, func(f event.Frame) bool { return f.InApp })
		first, seen := len(e.Frames), 0
		for at, f := range e.Frames {
			if f.InApp || !hasOwn {
				seen++
			}
			if seen > framesAtFirst {
				first = at
				break
			}
		}
		list[i] = stack{Class: e.Class, Message: e.Message, IsCause: i > 0, RestCount: len(e.Frames) - first,
			Groups: groupFrames(e.Frames[:first]), Rest: groupFrames(e.Frames[first:])}
		if !hasOwn && first > 0 {
			list[i].Groups[0].Open = true
		}
	}
	return list
}

// codeLine is one of the lines around a place.
type codeLine struct {
	Number int
	Text   string
	IsThis bool
}

func codeLines(f event.Frame) []codeLine {
	var list []codeLine
	for text := range strings.SplitSeq(f.Code, "\n") {
		number := f.CodeFrom + len(list)
		list = append(list, codeLine{Number: number, Text: text, IsThis: number == f.Line})
	}
	return list
}

// whyMinified says why an error in a browser shows a place in the script, and what to do. It goes by the call that a
// person looks at first, and is empty when that one is a place in a source.
func whyMinified(chain []event.Error) string {
	frames := firstError(chain).Frames
	at := max(0, slices.IndexFunc(frames, func(f event.Frame) bool { return f.InApp }))
	if at >= len(frames) {
		return ""
	}
	switch frames[at].NoMap {
	case event.NoMapThere:
		return "This is the place in the script that the browser ran, because Lens had no source map for it when the error came: run \"lensd maps\" after each build, and later errors show the real file and line."
	case event.NoMapSurelyFits:
		return "This is the place in the script that the browser ran, because Lens cannot be sure that its source map for this name is from the same build: the scripts need a hash in their names that Lens knows, or a page on the same host that sends the release given to \"lensd maps -release\"."
	case event.MapEndsBefore:
		return "This is the place in the script that the browser ran, because it is not in the script that Lens has the source map for, or the browser gave no exact place: make sure that nothing changes the scripts after \"lensd maps\" took their maps."
	case event.MapHasNoPlace:
		return "This is the place in the script that the browser ran, because its source map says nothing about it: most likely the build tool made this code itself."
	case event.MapNotReadable:
		return "This is the place in the script that the browser ran, because Lens could not read its source map: the log of lensd says why, and \"lensd maps\" makes it again after the next build."
	}
	return ""
}

func groupFrames(frames []event.Frame) []frameGroup {
	var groups []frameGroup
	for i, f := range frames {
		if i == 0 || f.InApp != frames[i-1].InApp {
			groups = append(groups, frameGroup{Own: f.InApp})
		}
		last := &groups[len(groups)-1]
		last.Frames = append(last.Frames, f)
	}
	return groups
}

// activity is what happened during a piece of work.
type activity struct {
	ID             string // comes before the number of a query in its address: a page can have two of these
	Earlier, Later []step // folded; the steps near the error are between them
	Steps          []step
	Queries        []query // those that took the most time first
	MoreQueries    []query
	Runs           int
	QueryTime      string
	Dropped        bool
	NeedsNoQueries bool // nobody expects any, as in a browser
}

type step struct {
	At     string
	Took   string
	Type   string
	Text   string
	Query  string // the address of the statement in the list
	Times  int    // how often it ran, one after the other
	InLoop bool   // so often that it is mostly a mistake
	IsThis bool   // the error this page is about
	IsBad  bool
}

type query struct {
	ID       string
	SQL      string
	Times    int64
	Total    string
	Each     string
	Slow     bool
	Repeated bool
}

func newActivity(id string, errors []event.Error, queries []event.Query, timeline []event.Step, dropped bool, this event.Error) activity {
	a := activity{ID: id, Dropped: dropped}
	a.addQueries(queries)
	var steps []step
	middle := -1 // where the error is
	for i := 0; i < len(timeline); i++ {
		s := timeline[i]
		one := step{At: offset(s.At), Type: string(s.Type), Text: s.Text, Times: 1}
		for i+1 < len(timeline) && isSameQuery(s, timeline[i+1]) {
			i++
			one.Times++
			s.Ms += timeline[i].Ms
		}
		one.InLoop = one.Times >= repeatedFrom
		if s.Ms > 0 {
			one.Took = took(s.Ms)
		}
		switch {
		case s.Ref == nil:
		case s.Type == event.StepQuery && *s.Ref < len(queries):
			one.Text, one.Query = shorten(queries[*s.Ref].SQL), "#"+a.ID+strconv.Itoa(*s.Ref)
		case s.Type == event.StepError && *s.Ref < len(errors):
			e := errors[*s.Ref]
			one.Text, one.IsBad = strings.TrimSuffix(e.Class+": "+e.Message, ": "), true
			if middle < 0 && isSameError(e, this) {
				one.IsThis, middle = true, len(steps)
			}
		}
		steps = append(steps, one)
	}
	switch {
	case middle >= 0:
	case this.Class == "": // no error: from the start
		middle = min(len(steps), stepsAtFirst)
	default:
		middle = len(steps)
	}
	// Most of what is shown comes before the error.
	from, to := max(0, middle-stepsAtFirst), min(len(steps), middle+stepsAtFirst/4)
	a.Earlier, a.Steps, a.Later = steps[:from], steps[from:to], steps[to:]
	return a
}

// isSameError looks at the calls too: two functions can throw the same class with the same message.
func isSameError(a, b event.Error) bool {
	return a.Class == b.Class && a.Message == b.Message && slices.Equal(a.Frames, b.Frames)
}

// isSameQuery finds a statement in a loop: its runs are one line in the timeline.
func isSameQuery(a, b event.Step) bool {
	return a.Type == event.StepQuery && b.Type == event.StepQuery && a.Ref != nil && b.Ref != nil && *a.Ref == *b.Ref
}

func (a *activity) addQueries(queries []event.Query) {
	type ranked struct {
		query
		ms float64
	}
	all := make([]ranked, len(queries))
	total := 0.0
	for i, q := range queries {
		each := q.Ms / float64(max(1, q.N))
		all[i] = ranked{query{ID: a.ID + strconv.Itoa(i), SQL: q.SQL, Times: int64(q.N), Total: took(q.Ms), Each: took(each),
			Slow: each >= slowFrom, Repeated: q.N >= repeatedFrom}, q.Ms}
		a.Runs += q.N
		total += q.Ms
	}
	a.QueryTime = took(total)
	slices.SortStableFunc(all, func(x, y ranked) int {
		switch {
		case x.ms > y.ms:
			return -1
		case x.ms < y.ms:
			return 1
		}
		return 0
	})
	for i, q := range all {
		if i < queriesAtFirst {
			a.Queries = append(a.Queries, q.query)
		} else {
			a.MoreQueries = append(a.MoreQueries, q.query)
		}
	}
}

// offset is a place in time, from when the work began. An error in a browser has its steps before it.
func offset(ms float64) string {
	if ms < 0 {
		return "-" + took(-ms)
	}
	return took(ms)
}

// shorten never cuts inside a character.
func shorten(text string) string {
	if len(text) <= stepText {
		return text
	}
	return strings.ToValidUTF8(text[:stepText], "") + "…"
}
