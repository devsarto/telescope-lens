package alert

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"slices"
	"strings"
	"sync/atomic"
	"time"
)

const (
	lookEvery = time.Second
	// sendEvery is the least time between two tries, and how long the second try waits.
	sendEvery = 10 * time.Second
	maxPause  = time.Hour
	// giveUpAfter counts from when the issue was noted, or the rules were changed after that: not from a restart, and
	// without quiet hours.
	giveUpAfter = 24 * time.Hour
	maxRefusals = 5
)

// worker sends for one connection.
type worker struct {
	busy     atomic.Bool // it sends now, and only that may use progress
	progress progress
}

// progress is how sending to one connection goes. After a restart it begins anew, which does no harm.
type progress struct {
	to       string    // the connection as it was stored
	next     time.Time // when something may be sent again
	failures int       // since the last success
	summary  time.Time // when a summary that could not be sent may be tried again
	refusals int       // of these, the refused ones
	refused  []note    // what was sent when the first of them came
	// settle writes that something was sent. It stays until that worked, and nothing else is sent before.
	settle func(context.Context) error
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
	connections, others, err := a.told(ctx, a.db)
	if err != nil {
		a.say(ctx, err)
		return
	}
	a.nameLeftOut(others)
	workers := map[string]*worker{} // without those that were removed
	for _, c := range connections {
		w := a.workers[c.ID]
		if w == nil {
			w = &worker{}
		}
		workers[c.ID] = w
		if w.busy.CompareAndSwap(false, true) {
			a.running.Go(func() {
				defer w.busy.Store(false)
				a.say(ctx, a.send(ctx, now, c, &w.progress))
			})
		}
	}
	a.workers = workers
}

// nameLeftOut logs each once, and not every second.
func (a *Alerts) nameLeftOut(connections []stored) {
	leftOut := map[string]string{}
	for _, c := range connections {
		leftOut[c.ID] = c.row
		if before, named := a.leftOut[c.ID]; !named || before != c.row {
			_, problem := a.kindOf(c)
			a.log.Error("a connection gets no alerts", "id", c.ID, "connection", c.Name, "problem", problem)
		}
	}
	a.leftOut = leftOut
}

func (a *Alerts) say(ctx context.Context, err error) {
	if err != nil && ctx.Err() == nil {
		a.log.Error("cannot read or change the waiting alerts, trying again", "error", err)
	}
}

func (a *Alerts) send(ctx context.Context, now time.Time, c stored, p *progress) error {
	// Without this, a database that cannot be written to would have the same notice sent again and again.
	if err := p.settled(ctx); err != nil {
		return err
	}
	if c.row != p.to { // what was changed may work, so it does not wait for the next try
		*p = progress{to: c.row}
	}
	if now.Before(p.next) || c.rules.quietTime().at(now) {
		return nil
	}
	notes, err := a.waiting(ctx, c)
	if err != nil {
		return err
	}
	if len(notes) == 0 { // news first: a summary that fails must not hold it up
		return a.sendSummary(ctx, now, c, p)
	}
	if at := slices.IndexFunc(notes, func(n note) bool { return n.Message != nil }); at >= 0 {
		notes = notes[at : at+1]
	}
	kind, settings, err := a.opened(c)
	if err == nil {
		err = kind.Connect(settings, c.Near).Send(ctx, a.notice(notes))
	}
	switch {
	case err == nil, isPartly(err):
		return a.sent(ctx, now, c, p, func(ctx context.Context) error {
			return a.remove(ctx, c, notes, sentCount, sentOf(c, notes, err)...)
		}, err)
	case ctx.Err() != nil:
		return nil // lensd stops: this says nothing about the service
	}
	var noted []Sent
	if p.failures == 0 {
		noted = sentOf(c, notes, err)
	}
	hopeless := a.failed(now, c, p, notes, err)
	return errors.Join(a.giveUp(ctx, c, hopeless), a.keepResult(ctx, c, err, len(hopeless), noted...))
}

// sent is for what the service took. partly is nil when everybody got it.
func (a *Alerts) sent(ctx context.Context, now time.Time, c stored, p *progress, settle func(context.Context) error, partly error) error {
	if partly != nil {
		a.log.Warn("an alert was sent, but not to everybody", "connection", c.Name, "reason", partly)
	}
	*p = progress{to: c.row, next: now.Add(sendEvery), settle: settle}
	return errors.Join(p.settled(ctx), a.keepResult(ctx, c, partly, 0))
}

func isPartly(err error) bool {
	_, partly := errors.AsType[*PartlyError](err)
	return partly
}

// keepResult keeps for people how sending ended. It goes on when lensd stops, as settled does.
func (a *Alerts) keepResult(ctx context.Context, c stored, failure error, givenUp int, noted ...Sent) error {
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 5*time.Second)
	defer cancel()
	a.turn.Lock()
	defer a.turn.Unlock()
	return inTransaction(ctx, a.db, func(tx *sql.Tx) error {
		if err := storeSent(ctx, tx, time.Now(), noted); err != nil {
			return err
		}
		return changeResult(ctx, tx, c, func(r result) result { return r.then(time.Now(), failure, givenUp) })
	})
}

// then is the result after one more try. The same failure again changes nothing, so a dead service costs no writes.
func (r result) then(now time.Time, failure error, givenUp int) result {
	r.GivenUp += givenUp
	if failure == nil {
		return result{Worked: now.UnixMilli(), GivenUp: r.GivenUp}
	}
	if isPartly(failure) { // not cut: it names everybody who missed it
		return result{Worked: now.UnixMilli(), GivenUp: r.GivenUp, Missed: Reason(failure)}
	}
	if r.Failed == 0 {
		r.Failed = now.UnixMilli()
	}
	r.Reason = shorten(Reason(failure), maxMessage)
	return r
}

// waiting and remove take turns. There is one connection to the database, and with 20 workers in the queue for it
// storing would come after all of them.
func (a *Alerts) waiting(ctx context.Context, c stored) ([]note, error) {
	a.turn.Lock()
	defer a.turn.Unlock()
	return readOutbox(ctx, a.db, c.ID)
}

func (a *Alerts) remove(ctx context.Context, c stored, notes []note, count string, noted ...Sent) error {
	a.turn.Lock()
	defer a.turn.Unlock()
	return remove(ctx, a.db, c.ID, notes, count, noted)
}

// settled goes on when lensd stops, so that the notice is not sent again after a restart.
func (p *progress) settled(ctx context.Context) error {
	if p.settle == nil {
		return nil
	}
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 5*time.Second)
	defer cancel()
	err := p.settle(ctx)
	if err == nil {
		p.settle = nil
	}
	return err
}

func (a *Alerts) notice(notes []note) Notice {
	if notes[0].Message != nil {
		m := *notes[0].Message
		if a.settings.WebURL != "" {
			m.Link = a.settings.WebURL + "/" + m.About
			_, host, _ := strings.Cut(a.settings.WebURL, "://")
			m.Text += " This is from Lens at " + host + "." // Slack shows only the words of a link
		}
		return Notice{Message: &m}
	}
	listed := min(len(notes), maxListed)
	n := Notice{More: len(notes) - listed, Link: a.link("")}
	for _, note := range notes[:listed] {
		note.Issue.Link = a.link(fmt.Sprint("/", note.Issue.ID))
		n.Issues = append(n.Issues, note.Issue)
	}
	return n
}

// failed decides when to try again, and returns what to give up.
func (a *Alerts) failed(now time.Time, c stored, p *progress, notes []note, reason error) (hopeless []note) {
	pause := pauseAfter(p.failures, reason)
	p.failures++
	p.next = now.Add(pause)
	var refused []note // often enough
	if errors.Is(reason, ErrRefused) {
		if p.refusals++; p.refusals == 1 {
			p.refused = notes
		}
		if p.refusals >= maxRefusals {
			refused = p.refused
			*p = progress{to: p.to, next: now.Add(sendEvery)} // what came later gets its own tries
		}
	}
	tooOld := c.rules.quietTime().before(now, giveUpAfter) // waiting through quiet hours is no failure
	isRefused := map[string]bool{}
	for _, n := range refused {
		isRefused[n.row] = true
	}
	for _, n := range notes { // only what still waits: some of the refused can be given up already, by their age
		if isRefused[n.row] || !time.UnixMilli(max(n.Since, c.rules.Changed)).After(tooOld) {
			hopeless = append(hopeless, n)
		}
	}
	if len(hopeless) == 0 {
		a.log.Warn("cannot send alerts, trying again", "connection", c.Name, "reason", reason, "issues", len(notes), "again_in", p.next.Sub(now))
		return nil
	}
	a.log.Error("alerts given up, they could not be sent", "connection", c.Name, "reason", reason, "issues", len(hopeless))
	return hopeless
}

func (a *Alerts) giveUp(ctx context.Context, c stored, hopeless []note) error {
	if len(hopeless) == 0 {
		return nil
	}
	return a.remove(ctx, c, hopeless, givenUpCount)
}

// pauseAfter doubles with each failure: 10 s, 20 s, 40 s, up to an hour. It is longer when the service asks for that.
func pauseAfter(failures int, reason error) time.Duration {
	pause := min(sendEvery<<min(failures, 10), maxPause)
	if busy, ok := errors.AsType[*BusyError](reason); ok {
		pause = min(max(pause, busy.Pause), maxPause)
	}
	return pause
}
