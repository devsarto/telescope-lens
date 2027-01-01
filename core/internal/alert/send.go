package alert

import (
	"context"
	"errors"
	"time"
)

const (
	lookEvery = time.Second
	// sendEvery is the least time between two tries, and how long the second try waits.
	sendEvery = 10 * time.Second
	maxPause  = time.Hour
	// giveUpAfter counts from when the issue was noted, so a restart does not begin it again.
	giveUpAfter = 24 * time.Hour
	maxRefusals = 5
)

// sending is what Run remembers. After a restart it begins anew, which does no harm.
type sending struct {
	address  string
	next     time.Time // when something may be sent again
	failures int       // since the last success
	refusals int       // of these, the refused ones
	refused  []note    // what was sent when the first of them came
	sent     []note    // what was sent and could not be removed yet
}

// Run sends what waits until ctx is done.
func (a *Alerts) Run(ctx context.Context) {
	tick := time.NewTicker(lookEvery)
	defer tick.Stop()
	for {
		if err := a.step(ctx, time.Now()); err != nil && ctx.Err() == nil {
			a.log.Error("cannot read or change the waiting alerts, trying again", "error", err)
		}
		select {
		case <-ctx.Done():
			return
		case <-tick.C:
		}
	}
}

// step sends one notice, when it is time and something waits.
func (a *Alerts) step(ctx context.Context, now time.Time) error {
	s := &a.sending
	// Without this, a database that cannot be written to would have the same notice sent again and again.
	if err := a.removeSent(ctx); err != nil {
		return err
	}
	address, err := readAddress(ctx, a.db)
	if err != nil {
		return err
	}
	if address != s.address { // the new one may work, so it does not wait for the old one's next try
		*s = sending{address: address}
	}
	if address == "" || now.Before(s.next) {
		return nil
	}
	notes, err := readOutbox(ctx, a.db)
	if err != nil || len(notes) == 0 {
		return err
	}
	err = a.connect(address).Send(ctx, notice(notes))
	switch {
	case err == nil:
		*s = sending{address: address, next: now.Add(sendEvery), sent: notes}
		return a.removeSent(ctx)
	case ctx.Err() != nil:
		return nil // lensd stops: this says nothing about the service
	}
	return a.failed(ctx, now, notes, err)
}

// removeSent goes on when lensd stops, so that the notice is not sent again after a restart.
func (a *Alerts) removeSent(ctx context.Context) error {
	if len(a.sending.sent) == 0 {
		return nil
	}
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 5*time.Second)
	defer cancel()
	err := remove(ctx, a.db, a.sending.sent, sentCount)
	if err == nil {
		a.sending.sent = nil
	}
	return err
}

func notice(notes []note) Notice {
	listed := min(len(notes), maxListed)
	n := Notice{More: len(notes) - listed}
	for _, note := range notes[:listed] {
		n.Issues = append(n.Issues, note.Issue)
	}
	return n
}

// failed decides when to try again, and what to give up.
func (a *Alerts) failed(ctx context.Context, now time.Time, notes []note, reason error) error {
	s := &a.sending
	pause := pauseAfter(s.failures)
	s.failures++
	s.next = now.Add(pause)

	var hopeless []note
	for _, n := range notes {
		if now.Sub(time.UnixMilli(n.Since)) >= giveUpAfter {
			hopeless = append(hopeless, n)
		}
	}
	if errors.Is(reason, ErrRefused) {
		if s.refusals++; s.refusals == 1 {
			s.refused = notes
		}
		if s.refusals >= maxRefusals {
			hopeless = s.refused
			*s = sending{address: s.address, next: now.Add(sendEvery)} // what came later gets its own tries
		}
	}
	if len(hopeless) == 0 {
		a.log.Warn("cannot send alerts, trying again", "reason", reason, "issues", len(notes), "again_in", pause)
		return nil
	}
	a.log.Error("alerts given up, they could not be sent", "reason", reason, "issues", len(hopeless))
	return remove(ctx, a.db, hopeless, givenUpCount)
}

// pauseAfter doubles with each failure: 10 s, 20 s, 40 s, up to an hour.
func pauseAfter(failures int) time.Duration {
	return min(sendEvery<<min(failures, 10), maxPause)
}
