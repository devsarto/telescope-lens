package explain

import (
	"bytes"
	"context"
	"crypto/rand"
	"database/sql"
	"errors"
	"fmt"
	"log/slog"
	"sync"
	"time"

	"lensd/internal/db"
	"lensd/internal/secret"
)

const (
	perPerson = 20 // questions in an hour
	perHour   = 60 // for all together
	atOnce    = 3  // this also bounds the memory for the answers
	// timeout is for one question. A model on a small machine of one's own thinks long.
	timeout = 2 * time.Minute
	// lostAfter must be well after it: then the question is over, and its end could not be stored.
	lostAfter = timeout + time.Minute
)

var (
	// ErrOff is for a lensd without a provider.
	ErrOff = errors.New("no provider is set up")
	// ErrChanged is for a question that is not the one that was shown.
	ErrChanged = errors.New("what would be sent is not what was shown")
	// ErrBusy is for more questions at once than lensd asks.
	ErrBusy = errors.New("too many others are waited for")
)

// LimitError is for more questions in an hour than are allowed.
type LimitError struct {
	Wait  time.Duration
	IsOwn bool // it is the limit of this person, and not that of all
}

func (e *LimitError) Error() string {
	if e.IsOwn {
		return fmt.Sprintf("you asked %d times in the last hour", perPerson)
	}
	return fmt.Sprintf("all together asked %d times in the last hour", perHour)
}

// Limits are how many questions an hour has, for one person and for all.
func Limits() (one, all int) { return perPerson, perHour }

// Explainer asks.
type Explainer struct {
	db       *sql.DB
	log      *slog.Logger
	key      secret.KeyFile
	onServer bool
	run      string // no other run of lensd has it: a question of another one is not asked any more
	places   chan struct{}
	jobs     chan job
	timeout  time.Duration
}

type job struct {
	key      string // of its row
	id       string
	provider provider
	question Question
	about    about
	asked    time.Time
}

// New takes the one connection that everything is written with. onServer is for the command: what is entered there may
// lead to this machine and to private networks.
func New(store *sql.DB, database string, onServer bool, log *slog.Logger) *Explainer {
	return &Explainer{db: store, log: log, key: secret.Beside(database), onServer: onServer, run: rand.Text(),
		places: make(chan struct{}, atOnce), jobs: make(chan job, atOnce), timeout: timeout}
}

// Explanation is what is known about an issue, or how the test went.
type Explanation struct {
	Text  string // hostile; empty when there is none
	Model string
	To    string    // the server that was asked
	Asked time.Time // when Text was asked for
	Error time.Time // when the error happened that it is about
	Cut   bool
	In    int64 // tokens; 0 when the provider did not tell
	Out   int64

	HasNewer bool // the issue happened again since then
	IsOther  bool // another provider or model is set now

	Asking   time.Time // since when an answer is waited for; zero: none is
	AskingTo string    // the server that is asked
	Failed   string    // why the last question has no answer
	FailedAt time.Time
}

// MayAsk is false when a new answer would say the same, or is on its way.
func (e Explanation) MayAsk() bool {
	return e.Asking.IsZero() && (e.Text == "" || e.HasNewer || e.IsOther || e.Cut)
}

// Of is the explanation of an issue that happened last at a time.
func (e *Explainer) Of(ctx context.Context, from db.Querier, issue int64, lastSeen time.Time) (Explanation, error) {
	row, err := readRow(ctx, from, issueKey(issue))
	if err != nil {
		return Explanation{}, err
	}
	p, _, err := readProvider(ctx, from)
	return e.explanation(row, p, lastSeen.UnixMilli()), err
}

// Tried is how the last test went. Its text says nothing that matters.
func (e *Explainer) Tried(ctx context.Context, from db.Querier) (Explanation, error) {
	row, err := readRow(ctx, from, keyTry)
	return e.explanation(row, provider{}, 0), err
}

// OfRun is the explanation of a request, a job or another piece of work, by the id of its message.
func (e *Explainer) OfRun(ctx context.Context, from db.Querier, message string) (Explanation, error) {
	row, err := readRow(ctx, from, keyRun+message)
	if err != nil {
		return Explanation{}, err
	}
	p, _, err := readProvider(ctx, from)
	return e.explanation(row, p, 0), err
}

func issueKey(id int64) string { return fmt.Sprint(keyIssue, id) }

func (w Wanted) key() string {
	if w.Run != "" {
		return keyRun + w.Run
	}
	return issueKey(w.Issue)
}

func (e *Explainer) explanation(row stored, now provider, lastSeen int64) (x Explanation) {
	if a := row.Answer; a != nil {
		x = Explanation{Text: a.Text, Model: a.Model, To: a.To, Asked: time.UnixMilli(a.Asked), Error: timeOf(a.About.Error), Cut: a.Cut, In: a.In, Out: a.Out,
			HasNewer: lastSeen > a.About.LastSeen, IsOther: now.Kind != "" && (now.Model != a.Model || now.host() != a.To)}
	}
	if t := row.Try; t != nil {
		passed := time.Since(time.UnixMilli(t.Asked))
		switch {
		case t.Failed:
			x.Failed, x.FailedAt = t.Reason, time.UnixMilli(t.Asked)
		case t.By != e.run || passed >= lostAfter || passed < 0: // below 0: the clock was put back
			x.Failed, x.FailedAt = "Lens was stopped before the answer came. It can have cost something all the same", time.UnixMilli(t.Asked)
		default:
			x.Asking, x.AskingTo = time.UnixMilli(t.Asked), t.To
		}
	}
	return x
}

func timeOf(ms int64) time.Time {
	if ms == 0 {
		return time.Time{}
	}
	return time.UnixMilli(ms)
}

// Sign is what the page sends back with the button: see ErrChanged.
func (e *Explainer) Sign(s Settings, q Question) string {
	return q.sign(provider{Kind: s.Kind.Name, Address: s.Address, Model: s.Model})
}

// Wanted is a question that somebody has seen and wants to send.
type Wanted struct {
	Issue    int64
	Run      string // the id of a message, when it is not about an issue
	Who      string
	Question Question
	Sign     string
	Error    time.Time // when the error happened
	LastSeen time.Time // when the issue happened last
}

// Ask has a question asked, and does not wait for the answer. It does nothing when one is on its way, or is there and not
// old: who pressed the button at the same time sees the same answer.
func (e *Explainer) Ask(ctx context.Context, w Wanted) error {
	return e.begin(ctx, job{key: w.key(), question: w.Question, about: about{Error: unixMilli(w.Error), LastSeen: unixMilli(w.LastSeen)}}, w.Who, func(tx *sql.Tx, p provider) error {
		if w.Question.Text == "" || w.Question.sign(p) != w.Sign {
			return ErrChanged
		}
		for _, left := range []string{deleteLeft, deleteLeftRuns} {
			if _, err := tx.ExecContext(ctx, left); err != nil {
				return fmt.Errorf("delete the explanations of what is gone: %w", err)
			}
		}
		if p.Used {
			return nil
		}
		p.Used = true
		return store(ctx, tx, keyProvider, p)
	})
}

func unixMilli(t time.Time) int64 {
	if t.IsZero() {
		return 0
	}
	return t.UnixMilli()
}

var test = Question{Instruction: "Answer with one short sentence.", Text: "This is a test. Say that it works."}

// AskTest sends one sentence that has nothing of the application, to see whether the settings work. It counts as a question.
func (e *Explainer) AskTest(ctx context.Context, who string) error {
	return e.begin(ctx, job{key: keyTry, question: test}, who, func(*sql.Tx, provider) error { return nil })
}

// Test does that at once and waits, for the command. It writes only how it went: a lensd that runs beside it would take a
// question that is not its own for one that was lost.
func (e *Explainer) Test(ctx context.Context) (Explanation, error) {
	before, isSet, err := readProvider(ctx, e.db)
	if err != nil {
		return Explanation{}, err
	}
	if !isSet {
		return Explanation{}, ErrOff
	}
	p, err := e.opened(before)
	if err != nil {
		return Explanation{}, err
	}
	j := job{key: keyTry, provider: p, question: test, asked: time.Now()}
	limited, cancel := context.WithTimeout(ctx, e.timeout)
	defer cancel()
	r, failure := send(limited, p, test)
	row := ended(j, r, failure, stored{Try: e.tryOf(j)})
	err = inTransaction(ctx, e.db, func(tx *sql.Tx) error {
		now, _, err := readProvider(ctx, tx)
		if err != nil || now.owner() != before.owner() || now.Model != before.Model || !bytes.Equal(now.Secret, before.Secret) {
			return err // it says nothing about the new settings
		}
		return store(ctx, tx, keyTry, row)
	})
	return e.explanation(row, provider{}, 0), errors.Join(failure, err)
}

func (e *Explainer) tryOf(j job) *try {
	return &try{ID: j.id, By: e.run, To: j.provider.host(), Asked: j.asked.UnixMilli()}
}

// begin writes that a question is asked, and gives it to Run. check comes before anything is written for it.
func (e *Explainer) begin(ctx context.Context, j job, who string, check func(tx *sql.Tx, p provider) error) error {
	select {
	case e.places <- struct{}{}:
	default:
		return ErrBusy
	}
	begun := false
	defer func() {
		if !begun {
			<-e.places
		}
	}()
	j.id, j.asked = rand.Text(), time.Now()
	err := inTransaction(ctx, e.db, func(tx *sql.Tx) error {
		p, isSet, err := readProvider(ctx, tx)
		if err != nil {
			return err
		}
		if !isSet {
			return ErrOff
		}
		row, err := readRow(ctx, tx, j.key)
		if err != nil {
			return err
		}
		if x := e.explanation(row, p, j.about.LastSeen); !x.Asking.IsZero() || j.key != keyTry && !x.MayAsk() {
			return nil
		}
		if j.provider, err = e.opened(p); err != nil {
			return &WrongError{Err: err}
		}
		if err := check(tx, p); err != nil {
			return err
		}
		if err := count(ctx, tx, who, j.asked); err != nil {
			return err
		}
		if j.key == keyTry {
			row = stored{}
		}
		row.Try, begun = e.tryOf(j), true
		return store(ctx, tx, j.key, row)
	})
	if err != nil {
		begun = false
		return err
	}
	if begun {
		e.jobs <- j // there is room: each job has one of the places
	}
	return nil
}

// count refuses the question that is over a limit.
func count(ctx context.Context, tx *sql.Tx, who string, now time.Time) error {
	last, err := lastHour(ctx, tx, now)
	if err != nil {
		return err
	}
	var own []asked
	for _, a := range last {
		if a.Who == who {
			own = append(own, a)
		}
	}
	for _, limit := range []struct {
		list []asked
		most int
	}{{own, perPerson}, {last, perHour}} {
		if over := len(limit.list) - limit.most; over >= 0 {
			free := time.UnixMilli(limit.list[over].At).Add(time.Hour)
			return &LimitError{Wait: free.Sub(now), IsOwn: limit.most == perPerson}
		}
	}
	return store(ctx, tx, keyAsked, append(last, asked{Who: who, At: now.UnixMilli()}))
}

// lastHour are the questions of it, the oldest first. One in the future is from before the clock was put back.
func lastHour(ctx context.Context, from db.Querier, now time.Time) (last []asked, err error) {
	var all []asked
	if _, err := readInto(ctx, from, keyAsked, &all); err != nil {
		return nil, err
	}
	for _, a := range all {
		if passed := now.Sub(time.UnixMilli(a.At)); passed >= 0 && passed < time.Hour {
			last = append(last, a)
		}
	}
	return last, nil
}

// Asked is how many questions there were in the last hour.
func (e *Explainer) Asked(ctx context.Context, from db.Querier) (int, error) {
	last, err := lastHour(ctx, from, time.Now())
	return len(last), err
}

// Run asks what Ask has begun, until ctx is done. What is not answered by then is lost, and its page says so.
func (e *Explainer) Run(ctx context.Context) {
	var running sync.WaitGroup
	defer running.Wait()
	for range atOnce {
		running.Go(func() {
			for {
				select {
				case <-ctx.Done():
					return
				case j := <-e.jobs:
					_ = e.answer(ctx, j) // the page says it
					<-e.places
				}
			}
		})
	}
}

// answer asks, and stores what came of it. The error is for people.
func (e *Explainer) answer(ctx context.Context, j job) error {
	limited, cancel := context.WithTimeout(ctx, e.timeout)
	defer cancel()
	r, failure := send(limited, j.provider, j.question)
	if ctx.Err() != nil {
		return ctx.Err()
	}
	if err := e.keep(ctx, j, r, failure); err != nil {
		e.log.Error("cannot store an explanation", "error", err)
		return errors.Join(failure, err)
	}
	return failure
}

// keep does nothing when the row is not that of this question any more: the settings were changed while it was asked.
func (e *Explainer) keep(ctx context.Context, j job, r reply, failure error) error {
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 10*time.Second)
	defer cancel()
	return inTransaction(ctx, e.db, func(tx *sql.Tx) error {
		row, err := readRow(ctx, tx, j.key)
		if err != nil || row.Try == nil || row.Try.ID != j.id {
			return err
		}
		return store(ctx, tx, j.key, ended(j, r, failure, row))
	})
}

// ended is the row about a question after it came to an end.
func ended(j job, r reply, failure error, row stored) stored {
	if failure != nil {
		row.Try.Failed, row.Try.Reason = true, failure.Error()
		return row
	}
	return stored{Answer: &answer{Text: r.Text, Model: j.provider.Model, To: j.provider.host(), Asked: j.asked.UnixMilli(), About: j.about, Cut: r.Cut, In: r.In, Out: r.Out}}
}
