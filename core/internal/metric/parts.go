package metric

import (
	"strconv"
	"strings"

	"lensd/internal/event"
)

// Kinds that are counted from what a message says besides its name.
const (
	Attempt  = "attempt"  // of a job on its queue: see JobKey. Failed for good is Failed, and Extra those tried again
	TimedOut = "timedout" // the attempts that were stopped for their time, by the same key
	Wait     = "wait"     // how long jobs were in the queue, by the same key
	Call     = "call"     // to another service, by its host. Extra is how many were answered with 4xx
	NoAnswer = "noanswer" // the calls that got none
)

// stepHTTP is how the SDK names a call to another service. Its text is the method, the address and the status.
const stepHTTP = "http"

// repeated is how often a statement has to run in one piece of work to count as one that should be a single statement.
const repeated = 10

// JobKey is a job on one of its queues.
type JobKey struct{ Name, Queue, Connection string }

const between = "\x1f"

func (k JobKey) String() string { return k.Name + between + k.Queue + between + k.Connection }

func ReadJobKey(key string) (k JobKey) {
	k.Name, key, _ = strings.Cut(key, between)
	k.Queue, k.Connection, _ = strings.Cut(key, between)
	return k
}

// Attempted is what the facts of a job's message say about the attempt.
type Attempted struct {
	JobKey
	Number   int
	Released bool // it will be tried again
	TimedOut bool
	WaitMs   float64
	Waited   bool // somebody measured it
}

func ReadAttempt(e *event.Event) Attempted {
	a := Attempted{JobKey: JobKey{Name: e.Name}}
	facts, err := event.ReadFacts(e.Facts)
	if err != nil {
		return a // Check has dropped them then
	}
	for _, f := range facts {
		switch f.Name {
		case "queue":
			a.Queue = f.Value
		case "connection":
			a.Connection = f.Value
		case "attempt":
			a.Number, _ = strconv.Atoi(f.Value)
		case "released":
			a.Released = f.Value == "true"
		case "timed_out":
			a.TimedOut = f.Value == "true"
		case "wait_ms":
			ms, err := strconv.ParseFloat(f.Value, 64)
			a.WaitMs, a.Waited = ms, err == nil && ms >= 0
		}
	}
	return a
}

func countAttempt(e *event.Event, add func(kind, name string, n Numbers)) {
	a := ReadAttempt(e)
	key := a.JobKey.String()
	run := Numbers{Count: 1, TotalMs: e.Ms, MaxMs: e.Ms}
	run.Times.count(e.Ms, 1)
	if a.Released || a.TimedOut {
		run.Extra = 1
	}
	if e.Outcome == event.Failed && !a.Released {
		run.Failed, run.Extra = 1, 0
	}
	add(Attempt, key, run)
	if a.TimedOut && run.Extra > 0 { // one that the queue gives up for it has failed
		add(TimedOut, key, Numbers{Count: 1})
	}
	if a.Waited {
		wait := Numbers{Count: 1, TotalMs: a.WaitMs, MaxMs: a.WaitMs}
		wait.Times.count(a.WaitMs, 1)
		add(Wait, key, wait)
	}
}

// Called is one call to another service.
type Called struct {
	Method, Address, Host string
	Status                int // 0 when there was no answer
}

// ReadCall takes the text of a step. ok is false for any other step.
func ReadCall(step event.Step) (c Called, ok bool) {
	if step.Type != stepHTTP {
		return c, false
	}
	method, rest, _ := strings.Cut(step.Text, " ")
	address, status, _ := strings.Cut(rest, " ")
	_, host, ok := strings.Cut(address, "://")
	if !ok {
		return c, false
	}
	host, _, _ = strings.Cut(host, "/")
	host = host[strings.LastIndex(host, "@")+1:]
	c = Called{Method: method, Address: address, Host: strings.ToLower(host)}
	c.Status, _ = strconv.Atoi(status)
	return c, host != ""
}

func countCalls(e *event.Event, add func(kind, name string, n Numbers)) {
	for _, step := range e.Timeline {
		c, ok := ReadCall(step)
		if !ok {
			continue
		}
		call := Numbers{Count: 1}
		if c.Status > 0 { // without an answer there is no time of one
			call.TotalMs, call.MaxMs = step.Ms, step.Ms
			call.Times.count(step.Ms, 1)
		}
		switch {
		case c.Status == 0:
			call.Failed = 1
			add(NoAnswer, c.Host, Numbers{Count: 1})
		case c.Status >= 500:
			call.Failed = 1
		case c.Status >= 400:
			call.Extra = 1
		}
		add(Call, c.Host, call)
	}
}

// Step is what happened during the work, by its type. So nobody has to read every message to say how many there are.
const Step = "step"

func countSteps(e *event.Event, add func(kind, name string, n Numbers)) {
	types := map[string]int64{}
	for _, step := range e.Timeline {
		types[string(step.Type)]++
	}
	for name, n := range types {
		add(Step, name, Numbers{Count: n})
	}
}
