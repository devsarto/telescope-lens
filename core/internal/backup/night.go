package backup

import (
	"context"
	"errors"
	"slices"
	"sync"
	"time"

	"lensd/internal/db"
	"lensd/internal/s3"
)

const (
	stepEvery = 5 * time.Second
	// longest is for a line that is hardly one: the next night needs its turn.
	longest = 20 * time.Hour
	// readAgain is how old the list on the page may be before it is read again.
	readAgain = time.Minute
	// readTime is for reading it. The page does not wait for that.
	readTime = 2 * time.Minute
)

// live is what only the running lensd knows, and what the page shows without asking the storage.
type live struct {
	// together is held while the history and making change, so that the page never has a copy that is ready and still being
	// made, or one that is being made and was cut. It is held for a write in the database, and never for the storage.
	together sync.RWMutex

	mutex  sync.Mutex
	asked  bool      // somebody wants a copy now
	making time.Time // since when one is being made; zero: none is
	busy   time.Time // when a copy that somebody wanted was not begun, because a command was making one
	forms  int       // how many times somebody sent the form of the storage
	place  s3.Place  // where copies are, and the rest here: a command can set up another one at any time
	copies []Copy
	read   time.Time // when copies were asked for; zero: never
	fresh  time.Time // a list that was asked for before this is an old one
	failed error     // why they could not be read after that
	wake   chan struct{}
	look   chan struct{}
}

func newLive() *live { return &live{wake: make(chan struct{}, 1), look: make(chan struct{}, 1)} }

func (l *live) change(do func()) {
	l.mutex.Lock()
	defer l.mutex.Unlock()
	do()
}

func ring(bell chan struct{}) {
	select {
	case bell <- struct{}{}:
	default: // it rings already
	}
}

// noteMaking writes to the history that a copy begins (since is set) or how it ended.
func (b *Backups) noteMaking(since time.Time, write func() error) error {
	b.live.together.Lock()
	defer b.live.together.Unlock()
	err := write()
	b.live.change(func() { b.live.making = since })
	return err
}

// Ask has a copy made now by the lensd that runs, and does not wait for it.
func (b *Backups) Ask() {
	b.live.change(func() { b.live.asked = b.live.making.IsZero() }) // a second click wants no second copy
	ring(b.live.wake)
}

// Run makes a copy at the hour that was chosen, and when somebody asks for one, until ctx is done.
func (b *Backups) Run(ctx context.Context) {
	var reading sync.WaitGroup
	defer reading.Wait()
	reading.Go(func() { b.keepReading(ctx) })
	ring(b.live.look)
	if held, err := isRestored(ctx, b.db); err == nil && held {
		b.Log.Warn("no copy of the database is made", "reason", ErrRestored)
	}
	tick := time.NewTicker(stepEvery)
	defer tick.Stop()
	for {
		if err := b.step(ctx); err != nil && ctx.Err() == nil {
			b.Log.Error("cannot see whether a copy of the database is due, trying again", "error", err)
		}
		select {
		case <-ctx.Done():
			return
		case <-tick.C:
		case <-b.live.wake:
		}
	}
}

// step makes a copy when one is due or asked for, and then tells people when there is something to tell. Its error is not
// about that copy.
func (b *Backups) step(ctx context.Context) error {
	err := b.makeWhenDue(ctx)
	if ctx.Err() != nil {
		return err
	}
	return errors.Join(err, b.tell(ctx, err)) // that no try can even begin is what people have to hear as well
}

func (b *Backups) makeWhenDue(ctx context.Context) error {
	now := b.clock()
	var asked bool
	b.live.change(func() { asked = b.live.asked })
	isDue, _, _, err := b.isDue(ctx, now)
	if err != nil || !isDue && !asked {
		return err
	}
	unlock, err := b.lock()
	if errors.Is(err, ErrBusy) { // the night waits until that one is done, and then mostly has its copy
		b.live.change(func() {
			if asked {
				b.live.asked, b.live.busy = false, now
			}
		})
		return nil
	}
	if err != nil {
		return err
	}
	defer unlock()
	isDue, night, before, err := b.isDue(ctx, now) // again: one can have been made until the lock was free
	if err != nil || !isDue && !asked {
		return err
	}
	defer b.live.change(func() { b.live.making = time.Time{} }) // mostly it is over before, when the history has its end
	err = b.noteMaking(now, func() error {
		if !isDue {
			return nil
		}
		return b.noteTry(ctx, night, before.triesOf(night)+1, now) // first: a copy that kills lensd each time must not be begun again at once
	})
	if err != nil {
		return err
	}
	b.live.change(func() { b.live.asked, b.live.busy = false, time.Time{} })

	limited, cancel := context.WithTimeout(ctx, longest)
	defer cancel()
	made, err := b.nowLocked(limited)
	switch {
	case ctx.Err() != nil && err != nil: // lensd stops: that says nothing about the storage, and the next start makes it up
		if isDue {
			after, cancel := afterwards(ctx)
			defer cancel()
			return b.changeHistory(after, func(h *history) { h.Night, h.Tries, h.Tried = before.Night, before.Tries, before.Tried })
		}
	case err != nil:
		b.sayFailed(err, isDue, before.triesOf(night)+1)
	default:
		b.Log.Info("made a copy of the database", "name", made.Name, "mb", made.Size>>20, "took", b.clock().Sub(now).Round(time.Second))
	}
	if made.Left != nil {
		b.Log.Warn("parts of an upload that was cut may still be in the storage, the next copy tries to delete them", "reason", made.Left)
	}
	if made.NotDeleted != nil {
		b.Log.Warn("old copies of the database were not deleted, the next copy tries again", "reason", made.NotDeleted)
	}
	return nil
}

func (b *Backups) sayFailed(err error, isNight bool, tries int) {
	switch {
	case !isNight:
		b.Log.Error("the copy of the database that was asked for was not made", "reason", err)
	case tries > len(pauses):
		b.Log.Error("no copy of the database was made this night, the next night tries again", "reason", err, "tries", tries)
	default:
		b.Log.Warn("cannot make a copy of the database, trying again", "reason", err, "again_in", pauses[tries-1])
	}
}

func (b *Backups) isDue(ctx context.Context, now time.Time) (isDue bool, night time.Time, h history, err error) {
	plan, ok, err := readPlan(ctx, b.db)
	if err != nil || !ok || plan.At == "" {
		return false, night, h, err
	}
	if ready, err := b.isReady(ctx); err != nil || !ready {
		return false, night, h, err
	}
	if h, err = readHistory(ctx, b.db); err != nil {
		return false, night, h, err
	}
	at, night, err := plan.due(h, now)
	return err == nil && !at.After(now), night, h, err
}

// isReady is false without a storage, and after a restore.
func (b *Backups) isReady(ctx context.Context) (bool, error) {
	_, err := b.read(ctx, b.db)
	if errors.Is(err, ErrNotSet) {
		return false, nil
	}
	// Others are for the copy to say: then the page has a reason.
	held, err := isRestored(ctx, b.db)
	return err == nil && !held, err
}

// keepReading reads which copies there are, each time the page wants to know it. It is beside the night, because a dead
// storage takes long to say nothing.
func (b *Backups) keepReading(ctx context.Context) {
	for {
		select {
		case <-ctx.Done():
			return
		case <-b.live.look:
		}
		began := time.Now()
		reading, cancel := context.WithTimeout(ctx, readTime)
		place, copies, err := b.listWithPlace(reading)
		cancel()
		if ctx.Err() != nil || errors.Is(err, ErrNotSet) {
			continue
		}
		b.live.change(func() {
			switch {
			case began.Before(b.live.fresh): // something has changed since then
			case err != nil && sameFolder(place, b.live.place):
				b.live.failed = err
			case err != nil:
				b.live.place, b.live.copies, b.live.read, b.live.failed = place, nil, time.Time{}, err
			default:
				b.live.place, b.live.copies, b.live.read, b.live.failed = place, copies, began, nil
			}
		})
	}
}

// saw is for a list that was read after something has changed.
func (b *Backups) saw(place s3.Place, copies []Copy) {
	now := time.Now()
	b.live.change(func() {
		b.live.place, b.live.copies, b.live.read, b.live.fresh, b.live.failed = place, copies, now, now, nil
	})
}

// forgetSeen is for another storage.
func (b *Backups) forgetSeen() {
	b.live.change(func() { b.live.copies, b.live.read, b.live.fresh, b.live.failed = nil, time.Time{}, time.Now(), nil })
	ring(b.live.look)
}

// State is everything the page shows. Nothing of it waits for the storage.
type State struct {
	IsSet    bool
	Place    s3.Place // without the secret
	Problem  string   // why the settings have to be entered again
	Restored bool     // no copy is made until somebody has said where they go

	Plan   Plan
	NoPlan bool      // nobody has said when, or it cannot be read: then nothing is made or deleted by itself
	Next   time.Time // in the time zone of the plan; zero: none comes by itself

	Making time.Time // since when one is being made; zero: none is
	Busy   time.Time // when one that somebody wanted was not begun, because a command was making one; zero: not in this minute

	Good       Copy // the last one that was made and checked; without a name there is none
	Failed     time.Time
	Reason     string
	Tries      int       // in the night of Next, when that has failed already
	Cut        time.Time // when a try began that lensd did not survive
	Deleted    int       // after Good
	NotDeleted string    // why

	Copies    []Copy // the oldest first
	Read      time.Time
	ReadError string   // why they could not be read since then
	Unchecked []string // the names of copies that nobody knows to be good
}

// Look reads from a connection of the page.
func (b *Backups) Look(ctx context.Context, from db.Querier, now time.Time) (s State, err error) {
	set, err := b.read(ctx, from)
	if errors.Is(err, ErrNotSet) {
		return s, nil
	}
	if s.IsSet, s.Place = true, set.Place; err != nil {
		s.Problem = err.Error()
	}
	s.Place.Secret = ""
	if s.Restored, err = isRestored(ctx, from); err != nil {
		return s, err
	}
	plan, ok, err := readPlan(ctx, from)
	if err != nil {
		return s, err
	}
	s.Plan, s.NoPlan = plan, !ok
	b.live.together.RLock()
	h, err := readHistory(ctx, from)
	b.live.change(func() { s.Making = b.live.making })
	b.live.together.RUnlock()
	if err != nil {
		return s, err
	}
	s.Good = Copy{Name: h.Name, Time: timeOfMs(h.Good), Size: h.Size}
	s.Failed, s.Reason = timeOfMs(h.Failed), h.Reason
	s.Deleted, s.NotDeleted = h.Deleted, h.NotDeleted
	if s.Unchecked, err = readUnchecked(ctx, from); err != nil {
		return s, err
	}
	b.live.change(func() {
		l := b.live
		if now.Sub(l.busy).Abs() < time.Minute {
			s.Busy = l.busy
		}
		if l.asked && s.Making.IsZero() { // it begins in a moment
			s.Making = now
		}
		isHere := sameFolder(l.place, set.Place)
		if isHere {
			s.Copies, s.Read = slices.Clone(l.copies), l.read
		}
		if isHere && l.failed != nil && s.Problem == "" {
			s.ReadError = l.failed.Error()
		}
		if !isHere || now.Sub(l.read).Abs() > readAgain {
			ring(l.look)
		}
	})
	if ok && !s.Restored && s.Problem == "" {
		var night time.Time
		if s.Next, night, err = plan.due(h, now); err != nil {
			return s, err
		}
		s.Tries = h.triesOf(night)
	}
	if h.Tried > max(h.Failed, h.Good) && s.Making.IsZero() {
		s.Cut = timeOfMs(h.Tried)
	}
	return s, nil
}

// WouldGo is how many copies go after the next good one when so many are kept.
func (s State) WouldGo(keep int, now time.Time) int {
	return len(old(without(s.Copies, s.Unchecked), Copy{Time: now}, max(keep, 1)))
}

func timeOfMs(ms int64) time.Time {
	if ms == 0 {
		return time.Time{}
	}
	return time.UnixMilli(ms)
}
