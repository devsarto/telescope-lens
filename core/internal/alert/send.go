package alert

import (
	"context"
	"errors"
	"fmt"
	"sync/atomic"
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

// sender is what Run remembers of one connection. After a restart it begins anew, which does no harm.
type sender struct {
	busy atomic.Bool // it sends now, and only that may use the rest
	sending
}

type sending struct {
	to       string    // the connection as it was stored
	next     time.Time // when something may be sent again
	failures int       // since the last success
	refusals int       // of these, the refused ones
	refused  []note    // what was sent when the first of them came
	sent     []note    // what was sent and could not be removed yet
}

// Run sends what waits until ctx is done.
func (a *Alerts) Run(ctx context.Context) {
	defer a.running.Wait()
	tick := time.NewTicker(lookEvery)
	defer tick.Stop()
	for {
		a.step(ctx, time.Now())
		select {
		case <-ctx.Done():
			return
		case <-tick.C:
		}
	}
}

// step lets each connection send one notice, when it is time and something waits. It does not wait for them, and
// leaves those alone that still send the last one: a slow service holds up only itself.
func (a *Alerts) step(ctx context.Context, now time.Time) {
	connections, err := a.told(ctx, a.db)
	if err != nil {
		a.say(ctx, err)
		return
	}
	senders := map[string]*sender{} // without those that were removed
	for _, c := range connections {
		s := a.senders[c.ID]
		if s == nil {
			s = &sender{}
		}
		senders[c.ID] = s
		if s.busy.CompareAndSwap(false, true) {
			a.running.Go(func() {
				defer s.busy.Store(false)
				a.say(ctx, a.send(ctx, now, c, &s.sending))
			})
		}
	}
	a.senders = senders
}

func (a *Alerts) say(ctx context.Context, err error) {
	if err != nil && ctx.Err() == nil {
		a.log.Error("cannot read or change the waiting alerts, trying again", "error", err)
	}
}

func (a *Alerts) send(ctx context.Context, now time.Time, c stored, s *sending) error {
	// Without this, a database that cannot be written to would have the same notice sent again and again.
	if err := a.removeSent(ctx, c, s); err != nil {
		return err
	}
	if c.row != s.to { // what was changed may work, so it does not wait for the next try
		*s = sending{to: c.row}
	}
	if now.Before(s.next) {
		return nil
	}
	notes, err := readOutbox(ctx, a.db, c.ID)
	if err != nil || len(notes) == 0 {
		return err
	}
	channel, err := a.channel(c)
	if err == nil {
		err = channel.Send(ctx, a.notice(notes))
	}
	switch {
	case err == nil:
		*s = sending{to: c.row, next: now.Add(sendEvery), sent: notes}
		return a.removeSent(ctx, c, s)
	case ctx.Err() != nil:
		return nil // lensd stops: this says nothing about the service
	}
	return a.failed(ctx, now, c, s, notes, err)
}

// removeSent goes on when lensd stops, so that the notice is not sent again after a restart.
func (a *Alerts) removeSent(ctx context.Context, c stored, s *sending) error {
	if len(s.sent) == 0 {
		return nil
	}
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 5*time.Second)
	defer cancel()
	err := remove(ctx, a.db, c.ID, s.sent, sentCount)
	if err == nil {
		s.sent = nil
	}
	return err
}

func (a *Alerts) notice(notes []note) Notice {
	listed := min(len(notes), maxListed)
	n := Notice{More: len(notes) - listed, Link: a.link("")}
	for _, note := range notes[:listed] {
		note.Issue.Link = a.link(fmt.Sprint("/", note.Issue.ID))
		n.Issues = append(n.Issues, note.Issue)
	}
	return n
}

// failed decides when to try again, and what to give up.
func (a *Alerts) failed(ctx context.Context, now time.Time, c stored, s *sending, notes []note, reason error) error {
	pause := pauseAfter(s.failures)
	if busy, ok := errors.AsType[*BusyError](reason); ok {
		pause = min(max(pause, busy.Pause), maxPause)
	}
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
			*s = sending{to: s.to, next: now.Add(sendEvery)} // what came later gets its own tries
		}
	}
	if len(hopeless) == 0 {
		a.log.Warn("cannot send alerts, trying again", "connection", c.Name, "reason", reason, "issues", len(notes), "again_in", pause)
		return nil
	}
	a.log.Error("alerts given up, they could not be sent", "connection", c.Name, "reason", reason, "issues", len(hopeless))
	return remove(ctx, a.db, c.ID, hopeless, givenUpCount)
}

// pauseAfter doubles with each failure: 10 s, 20 s, 40 s, up to an hour.
func pauseAfter(failures int) time.Duration {
	return min(sendEvery<<min(failures, 10), maxPause)
}
