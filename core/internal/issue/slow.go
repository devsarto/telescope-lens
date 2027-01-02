package issue

import (
	"fmt"
	"strings"

	"lensd/internal/event"
)

// Performance is the source of an issue that is about time and not about an error.
const Performance event.Kind = "performance"

const (
	slowRequest   = 3000 // milliseconds
	slowStatement = 1000
	maxSlow       = 5 // slow statements of one request
)

// The classes of these issues. No error of an application has such a name.
const (
	classPrefix    = "perf."
	classRequest   = classPrefix + "slow_request"
	classStatement = classPrefix + "slow_query"
	classRepeated  = classPrefix + "n_plus_one"
)

// slowness is what was slow in a request, each as if it were an error. Of other work nobody waits for the end.
func slowness(e *event.Event) []happening {
	if e.Kind != event.Request {
		return nil
	}
	var list []happening
	add := func(class, key string, from event.Query, format string, values ...any) {
		err := event.Error{Class: class, Message: fmt.Sprintf(format, values...)}
		if from.File != "" {
			err.Frames = []event.Frame{{File: from.File, Line: from.Line, InApp: true}}
		}
		list = append(list, happening{in: e, errors: []event.Error{err}, slow: key})
	}
	if e.Ms >= slowRequest {
		add(classRequest, e.Name, event.Query{}, "Slow request: %s took %.0f ms", e.Name, e.Ms)
	}
	slow := 0
	for _, step := range e.Timeline {
		if step.Type == event.StepQuery && step.Ms >= slowStatement && slow < maxSlow {
			q := e.Queries[*step.Ref]
			add(classStatement, q.SQL, q, "Slow query (%.0f ms): %s", step.Ms, beginning(q.SQL, 300))
			slow++
		}
	}
	for _, q := range e.Queries {
		if q.IsRepeated() {
			add(classRepeated, e.Name+"\x00"+q.SQL, q, "N+1 query: ran %d times in %s: %s", q.N, e.Name, beginning(q.SQL, 200))
		}
	}
	return list
}

// slowPrint is as fingerprint. A spot is here what one request has of one class: a statement with a value in it that is
// always another one must not fill the list of issues.
func (h happening) slowPrint() (print, spot string) {
	class := h.errors[0].Class
	return hash(string(Performance), class, h.slow), hash(string(Performance), class, h.in.Name)
}

// Logged is the source of an issue that is a line in the application's log. Its class is log. and the level.
const Logged event.Kind = "log"

const classLogged = "log."

// titles are what people read.
var titles = map[string]string{classRequest: "Slow request", classStatement: "Slow query", classRepeated: "N+1 query"}

// NameOf returns the name of such a class for people, or nothing.
func NameOf(class string) string { return titles[class] }

// IsOwnClass says whether a class is none of an application but one that Lens gives: of something slow, or of a line in the log.
func IsOwnClass(class string) bool {
	return strings.HasPrefix(class, classPrefix) || strings.HasPrefix(class, classLogged)
}

// source is the kind of what ran, or Performance or Logged.
func (h happening) source() event.Kind {
	switch {
	case h.slow != "":
		return Performance
	case strings.HasPrefix(h.errors[0].Class, classLogged):
		return Logged
	}
	return h.in.Kind
}

// isHandled: the work went on and ended well, or this is not what could have stopped it.
func (h happening) isHandled() bool {
	return h.in.Outcome == event.OK || h.source() != h.in.Kind
}

func beginning(text string, letters int) string {
	if all := []rune(text); len(all) > letters {
		return strings.TrimSpace(string(all[:letters])) + "…"
	}
	return text
}
