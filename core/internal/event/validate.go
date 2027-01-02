package event

import (
	"bytes"
	"encoding/json/jsontext"
	"fmt"
	"io"
	"strings"
)

// The limits of the format, in bytes for text and in entries for lists.
const (
	maxName        = 200
	maxUser        = 200
	maxRelease     = 200
	maxEnvironment = 100
	maxHost        = 100
	maxPlatform    = 100
	maxSDK         = 100
	maxErrors      = 10
	maxClass       = 300
	maxMessage     = 2000
	maxFrames      = 100
	maxFile        = 1000
	maxFunction    = 300
	maxCode        = 4000
	maxQueries     = 200
	maxSQL         = 2000
	maxConnection  = 200
	maxSteps       = 500
	maxStepType    = 50
	maxStepText    = 1000
	maxPath        = 1000
	maxInput       = 16 << 10 // as JSON
	maxMore        = 64 << 10 // the same
	maxMoreOfStep  = 16 << 10
	maxFacts       = 20
	maxFactName    = 50
	maxFactValue   = 200
	maxInputDepth  = 20 // SQLite cannot read JSON deeper than 1,000 levels

	// High enough for anything real, low enough that adding them up never overflows.
	maxTimes    = 1_000_000_000
	maxPosition = 1_000_000_000             // line and column
	maxMs       = 365 * 24 * 60 * 60 * 1000 // a year

	// 13 digits: a time in seconds or microseconds is a mistake, not a date in 1970.
	minTime = 1_000_000_000_000
	maxTime = 9_999_999_999_999
)

// Check says what is wrong with an event, starting with the field's name. Queries, timeline, input,
// facts and cause are only details: when they break a rule they are dropped, so that the error they came with is kept.
// Parse calls Check; an event that was made another way needs it too.
func (e *Event) Check() error {
	if err := e.validate(); err != nil {
		return err
	}
	// Values the format gives no meaning for this kind.
	if e.Kind == Failure {
		e.Outcome, e.Ms = "", 0
	}
	if e.Kind != Request {
		e.Status = 0
	}
	if e.Outcome == Skipped {
		e.Ms = 0
	}
	if e.validateDetails() != nil {
		e.Queries, e.Timeline, e.DetailsDropped = nil, nil, true
	}
	if e.validateCause() != nil {
		e.Errors[0].Cause, e.DetailsDropped = false, true
	}
	if e.Input.Kind() == 'n' { // null is the same as left out
		e.Input = nil
	}
	if validateObject("input", e.Input, maxInput) != nil {
		e.Input, e.DetailsDropped = nil, true
	}
	e.checkMore()
	if e.Facts.Kind() == 'n' {
		e.Facts = nil
	}
	if _, err := ReadFacts(e.Facts); err != nil {
		e.Facts, e.DetailsDropped = nil, true
	}
	return nil
}

func (e *Event) validate() error {
	if e.V != Version {
		return fmt.Errorf("v: %d is not a version this program reads", e.V)
	}
	if !isHexID(e.ID) {
		return fmt.Errorf("id: must be 32 characters of 0-9a-f")
	}
	if e.Time < minTime || e.Time > maxTime {
		return fmt.Errorf("time: %d is not in unix milliseconds", e.Time)
	}
	if e.Trace != "" && (!isHexID(e.Trace) || strings.Trim(e.Trace, "0") == "") {
		return fmt.Errorf("trace: must be 32 characters of 0-9a-f, not all zeros")
	}
	return firstError(
		e.validateKind(),
		e.App.validate(),
		tooLong("name", e.Name, maxName),
		tooLong("path", e.Path, maxPath),
		tooLong("user", e.User, maxUser),
		validateList("errors", e.Errors, maxErrors, Error.validate),
	)
}

func (e *Event) validateDetails() error {
	return firstError(
		validateList("queries", e.Queries, maxQueries, Query.validate),
		validateList("timeline", e.Timeline, maxSteps, e.validateStep),
	)
}

// validateCause: the first error cannot have led to one before it. That one was most likely left out.
func (e *Event) validateCause() error {
	if len(e.Errors) > 0 && e.Errors[0].Cause {
		return fmt.Errorf("errors[0].cause: there is no error before it")
	}
	return nil
}

// checkMore drops what breaks a rule one by one: a step is worth keeping without it.
func (e *Event) checkMore() {
	check := func(more *jsontext.Value, limit int) {
		if more.Kind() == 'n' {
			*more = nil
		}
		if validateObject("more", *more, limit) != nil {
			*more, e.DetailsDropped = nil, true
		}
	}
	check(&e.More, maxMore)
	for i := range e.Timeline {
		check(&e.Timeline[i].More, maxMoreOfStep)
	}
}

func validateObject(field string, object jsontext.Value, limit int) error {
	if object == nil {
		return nil
	}
	if object.Kind() != '{' {
		return fmt.Errorf("%s: must be an object", field)
	}
	if err := tooLong(field, string(object), limit); err != nil {
		return err
	}
	if err := tooDeep(object); err != nil {
		return fmt.Errorf("%s: %w", field, err)
	}
	return nil
}

func tooDeep(input jsontext.Value) error {
	tokens := jsontext.NewDecoder(bytes.NewReader(input))
	for {
		if _, err := tokens.ReadToken(); err == io.EOF {
			return nil
		} else if err != nil {
			return err
		}
		if tokens.StackDepth() > maxInputDepth {
			return fmt.Errorf("more than %d levels deep", maxInputDepth)
		}
	}
}

// validateKind checks what depends on the kind.
func (e *Event) validateKind() error {
	switch e.Kind {
	case Failure:
		if len(e.Errors) == 0 {
			return fmt.Errorf("errors: an error needs at least one")
		}
		return nil
	case Request:
		if e.Status < 100 || e.Status > 599 {
			return fmt.Errorf("status: %d is not an HTTP status", e.Status)
		}
	case Job, Command, Cron:
	default:
		return fmt.Errorf("kind: %.50q is not known", e.Kind)
	}
	if e.Name == "" {
		return fmt.Errorf("name: missing")
	}
	return firstError(e.validateOutcome(), validateMs(e.Ms))
}

func (e *Event) validateOutcome() error {
	switch e.Outcome {
	case OK, Failed:
		return nil
	case Skipped:
		if e.Kind == Job || e.Kind == Cron {
			return nil
		}
	}
	return fmt.Errorf("outcome: %.50q is not allowed for a %s", e.Outcome, e.Kind)
}

func validateMs(ms float64) error {
	if ms < 0 || ms > maxMs {
		return fmt.Errorf("ms: %v is not between 0 and %d", ms, maxMs)
	}
	return nil
}

func (a App) validate() error {
	if a.Commit != "" && !IsCommit(a.Commit) {
		return fmt.Errorf("app.commit: must be 40 or 64 characters of 0-9a-f")
	}
	return firstError(
		tooLong("app.release", a.Release, maxRelease),
		tooLong("app.environment", a.Environment, maxEnvironment),
		tooLong("app.host", a.Host, maxHost),
		tooLong("app.language", a.Language, maxPlatform),
		tooLong("app.framework", a.Framework, maxPlatform),
		missingOrTooLong("app.sdk.name", a.SDK.Name, maxSDK),
		missingOrTooLong("app.sdk.version", a.SDK.Version, maxSDK),
	)
}

func (e Error) validate() error {
	return firstError(
		missingOrTooLong("class", e.Class, maxClass),
		tooLong("message", e.Message, maxMessage),
		validateList("frames", e.Frames, maxFrames, Frame.validate),
	)
}

func (f Frame) validate() error {
	return firstError(
		validatePosition("line", f.Line),
		validatePosition("column", f.Column),
		tooLong("file", f.File, maxFile),
		tooLong("function", f.Function, maxFunction),
	)
}

func validatePosition(field string, value int) error {
	if value < 0 || value > maxPosition {
		return fmt.Errorf("%s: %d is not between 0 and %d", field, value, maxPosition)
	}
	return nil
}

func (q Query) validate() error {
	if q.N < 1 || q.N > maxTimes {
		return fmt.Errorf("n: %d is not between 1 and %d", q.N, maxTimes)
	}
	return firstError(
		validateMs(q.Ms),
		missingOrTooLong("sql", q.SQL, maxSQL),
		tooLong("file", q.File, maxFile),
		validatePosition("line", q.Line),
		tooLong("connection", q.Connection, maxConnection),
	)
}

func (e *Event) validateStep(s Step) error {
	if s.At < -maxMs || s.At > maxMs {
		return fmt.Errorf("at: %v is not between -%d and %d", s.At, maxMs, maxMs)
	}
	if s.Type == StepQuery && !isPlace(s.Ref, len(e.Queries)) {
		return fmt.Errorf("ref: must be a place in queries")
	}
	if s.Type == StepError && !isPlace(s.Ref, len(e.Errors)) {
		return fmt.Errorf("ref: must be a place in errors")
	}
	return firstError(
		validateMs(s.Ms),
		missingOrTooLong("type", string(s.Type), maxStepType),
		tooLong("text", s.Text, maxStepText),
	)
}

func isPlace(ref *int, length int) bool {
	return ref != nil && *ref >= 0 && *ref < length
}

func isHexID(s string) bool { return len(s) == 32 && isHex(s) }

// IsCommit tells the whole hash of a Git commit from the name of a version.
func IsCommit(s string) bool { return (len(s) == 40 || len(s) == 64) && isHex(s) }

func isHex(s string) bool { return strings.Trim(s, "0123456789abcdef") == "" }

func missingOrTooLong(field, value string, limit int) error {
	if value == "" {
		return fmt.Errorf("%s: missing", field)
	}
	return tooLong(field, value, limit)
}

func tooLong(field, value string, limit int) error {
	if len(value) > limit {
		return fmt.Errorf("%s: %d bytes, the limit is %d", field, len(value), limit)
	}
	return nil
}

func validateList[T any](field string, list []T, limit int, validate func(T) error) error {
	if len(list) > limit {
		return fmt.Errorf("%s: %d entries, the limit is %d", field, len(list), limit)
	}
	for i, entry := range list {
		if err := validate(entry); err != nil {
			return fmt.Errorf("%s[%d].%w", field, i, err)
		}
	}
	return nil
}

func firstError(errs ...error) error {
	for _, err := range errs {
		if err != nil {
			return err
		}
	}
	return nil
}
