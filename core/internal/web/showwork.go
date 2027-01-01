package web

import (
	"net/http"
	"time"

	"lensd/internal/event"
	"lensd/internal/issue"
)

// workPage is one request, job, command or cron run.
type workPage struct {
	Section  section
	Work     work
	Path     string // empty when the name says it already
	Result   string
	Took     string
	Began    time.Time
	Failed   bool
	Errors   []errorOfWork
	Trace    sameTrace
	SameName string // the address of the latest ones with its name
}

// errorOfWork is one error with those that led to it.
type errorOfWork struct {
	Issue   string // its address, or nothing
	IsKept  bool   // the issue still has this very error
	Class   string
	Message string
	Chain   []stack
}

// showWork is such as /requests/<id>.
func (w *Web) showWork(r *http.Request, s section) (view, error) {
	e, err := w.message(r.Context(), r.PathValue("id"))
	if err != nil {
		return view{}, err
	}
	if e.Kind != s.Kind {
		return view{}, errNoPage
	}
	p := workPage{Section: s, Work: newWork("query-", e, firstError(e.Errors)), Result: outcome(e), Took: took(e.Ms),
		Began: time.UnixMilli(e.Time), Failed: e.Outcome == event.Failed, SameName: s.latest(e.Name, "", "")}
	if !isPathIn(e.Name, e.Path) {
		p.Path = e.Path
	}
	members, err := w.issues.OfMessage(r.Context(), e)
	if err != nil {
		return view{}, err
	}
	for _, m := range members {
		first := firstError(m.Errors)
		p.Errors = append(p.Errors, errorOfWork{Issue: memberAddress(m), IsKept: m.Occurrence != 0, Class: first.Class, Message: first.Message, Chain: stacks(m.Errors)})
	}
	// Its own errors are on the page already.
	p.Trace, err = w.sameTrace(r.Context(), e.Trace, p.Began, func(_ *issue.Occurrence, message string) bool { return message == e.ID })
	return view{Template: "work.html", Title: e.Name, Section: s.Path, Data: p}, err
}
