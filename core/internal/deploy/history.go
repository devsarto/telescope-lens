package deploy

import (
	"cmp"
	"slices"

	"lensd/internal/event"
)

const (
	maxStretches = 50
	// together is how long two versions can take turns before one of them counts as having come back.
	together = int64(3_600_000)
	// step is how much later To has to be to be written again.
	step = int64(900_000)
)

// Version is what an application said of itself. Commit is a whole hash, also when the release was one.
type Version struct {
	Commit  string `json:"commit,omitzero"`
	Release string `json:"release,omitzero"` // empty when it is the commit
}

func VersionOf(app event.App) Version {
	if app.Commit == "" && event.IsCommit(app.Release) {
		return Version{Commit: app.Release}
	}
	return Version{app.Commit, app.Release}
}

// is goes by the commit: one can have several names.
func (v Version) is(other Version) bool {
	if v.Commit != "" || other.Commit != "" {
		return v.Commit == other.Commit
	}
	return v.Release == other.Release
}

// Stretch is a time in which a version ran, in unix milliseconds. It can have run for up to 15 minutes more than To says.
type Stretch struct {
	Version
	From int64 `json:"from"`
	To   int64 `json:"to"`
}

// history is of one environment, in the order of From.
type history []Stretch

// add takes one message, which can be late. It returns whether there is something to write.
func (h *history) add(v Version, at int64) (changed bool) {
	last, next := -1, -1 // the stretches of this version around that time
	for i, s := range *h {
		if s.is(v) && s.From <= at {
			last = i
		} else if s.is(v) && next < 0 {
			next = i
		}
	}
	switch {
	case last >= 0 && at < (*h)[last].To+step && !h.anotherBegan(v, (*h)[last].To, at): // the order of the two is worth a write
		return false
	case last >= 0 && (at <= (*h)[last].To+together || !h.anotherBegan(v, (*h)[last].To, at)):
		(*h)[last].To = at
		return true
	case next >= 0 && ((*h)[next].From-at <= together || !h.anotherBegan(v, at, (*h)[next].From)):
		(*h)[next].From = at
	case len(*h) >= maxStretches && at < (*h)[0].From:
		return false // it would be the first to go
	default:
		*h = append(*h, Stretch{v, at, at})
	}
	slices.SortStableFunc(*h, func(a, b Stretch) int { return cmp.Compare(a.From, b.From) })
	*h = (*h)[max(0, len(*h)-maxStretches):]
	return true
}

func (h *history) anotherBegan(than Version, after, until int64) bool {
	return slices.ContainsFunc(*h, func(s Stretch) bool { return !s.is(than) && s.From > after && s.From <= until })
}

// Around is what ran at a time and before it.
type Around struct {
	Oldest int64     // when the first stretch that is still noted began; 0 when there is none
	This   *Stretch  // of the version that was asked for; nil when it was not noted around that time
	Before []Stretch // the version that ran last before This began, and others that can have been the last as well
	Near   []Stretch // some before This, and all up to the time; the oldest first
}

const nearBefore = 3

func (h history) around(v Version, at int64) (a Around) {
	if len(h) > 0 {
		a.Oldest = h[0].From
	}
	this := -1
	for i, s := range h {
		// The first message of a version can come after its first error. Long after it, it is from another time.
		if s.is(v) && (s.From <= at || this < 0 && s.From <= at+step) {
			this = i
		}
	}
	if this < 0 {
		return a
	}
	a.This = &h[this]
	a.Before = h[:this].last(v, h[this].From)
	end := this + 1
	for end < len(h) && h[end].From <= at {
		end++
	}
	a.Near = h[max(0, this-nearBefore, end-2*nearBefore):end]
	return a
}

// last is what ran last until a time, without one version. What is less than step apart can have been the last too: To is
// not written more often. And one that still ran after that time says nothing about when it ran last before it.
func (h history) last(without Version, until int64) []Stretch {
	var each []Stretch // the last stretch of each version
	for _, s := range h {
		if !s.is(without) {
			each = append(slices.DeleteFunc(each, func(other Stretch) bool { return other.is(s.Version) }), s)
		}
	}
	if len(each) == 0 {
		return nil
	}
	end := func(s Stretch) int64 { return min(s.To, until) }
	slices.SortStableFunc(each, func(a, b Stretch) int { return cmp.Or(cmp.Compare(end(b), end(a)), cmp.Compare(b.From, a.From)) })
	first := each[0]
	return slices.DeleteFunc(each, func(s Stretch) bool {
		return end(s)+step < end(first) && (first.To <= until || s.To < first.From)
	})
}
