package pipeline

import (
	"context"
	"errors"
	"sync"
	"time"

	"lensd/internal/db"
)

// forgetAfter is when nothing waits any more: a source that has something tries again far sooner, and gives up
// when it is of no use.
const forgetAfter = 30 * time.Second

// waiting remembers why nothing can be stored.
type waiting struct {
	mutex  sync.Mutex
	reason string // empty: storing works
	since  time.Time
	tried  time.Time
}

// note takes what came of a try to store.
func (w *waiting) note(ctx context.Context, err error, now time.Time) {
	if ctx.Err() != nil {
		return // it was stopped, which says nothing
	}
	reason := reasonToWait(err)
	w.mutex.Lock()
	defer w.mutex.Unlock()
	if w.reason == "" || now.Sub(w.tried) > forgetAfter {
		w.since = now
	}
	w.reason, w.tried = reason, now
}

func (w *waiting) get(now time.Time) (reason string, since time.Time) {
	w.mutex.Lock()
	defer w.mutex.Unlock()
	if w.reason == "" || now.Sub(w.tried) > forgetAfter {
		return "", time.Time{}
	}
	return w.reason, w.since
}

func reasonToWait(err error) string {
	switch {
	case errors.Is(err, db.ErrNoRoom):
		return "disk almost full"
	case errors.Is(err, db.ErrTooLarge):
		return "size limit"
	case errors.Is(err, db.ErrReplaced), db.IsUnusable(err):
		return "database not usable"
	}
	return "" // stored, or the problem was in the message
}

// Waiting says why storing waits, and since when. The reason is empty when it does not.
func (p *Pipeline) Waiting() (reason string, since time.Time) { return p.waiting.get(time.Now()) }

// NoteTrouble is for an error of the database that came up elsewhere: a source that cannot even read its place
// does not get as far as Store.
func (p *Pipeline) NoteTrouble(ctx context.Context, err error) {
	if reasonToWait(err) != "" {
		p.waiting.note(ctx, err, time.Now())
	}
}
