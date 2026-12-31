package event

import (
	"fmt"
	"strings"
)

// The limits of the format, in bytes for text and in entries for lists.
const (
	maxName        = 200
	maxUser        = 200
	maxRelease     = 200
	maxEnvironment = 100
	maxSDK         = 100
	maxErrors      = 10
	maxClass       = 300
	maxMessage     = 2000
	maxFrames      = 100
	maxFile        = 1000
	maxFunction    = 300
	maxQueries     = 200
	maxSQL         = 2000
	maxSteps       = 500
	maxStepType    = 50
	maxStepText    = 1000

	// 13 digits: a time in seconds or microseconds is a mistake, not a date in 1970.
	minTime = 1_000_000_000_000
	maxTime = 9_999_999_999_999
)

// Validate says what is wrong with an event, starting with the field's name. Parse calls it; an event
// that was made another way needs it too.
func (e Event) Validate() error {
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
		tooLong("user", e.User, maxUser),
		validateList("errors", e.Errors, maxErrors, Error.validate),
		validateList("queries", e.Queries, maxQueries, Query.validate),
		validateList("timeline", e.Timeline, maxSteps, e.validateStep),
	)
}

// validateKind checks what depends on the kind.
func (e Event) validateKind() error {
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
	if e.Outcome != OK && e.Outcome != Failed {
		return fmt.Errorf("outcome: must be %s or %s", OK, Failed)
	}
	if e.Ms < 0 {
		return fmt.Errorf("ms: missing or below 0")
	}
	return nil
}

func (a App) validate() error {
	return firstError(
		tooLong("app.release", a.Release, maxRelease),
		tooLong("app.environment", a.Environment, maxEnvironment),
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
	if f.Line < 0 || f.Column < 0 {
		return fmt.Errorf("line: line and column must be 0 or more")
	}
	return firstError(
		missingOrTooLong("file", f.File, maxFile),
		tooLong("function", f.Function, maxFunction),
	)
}

func (q Query) validate() error {
	if q.N < 1 {
		return fmt.Errorf("n: must be 1 or more")
	}
	if q.Ms < 0 {
		return fmt.Errorf("ms: below 0")
	}
	return missingOrTooLong("sql", q.SQL, maxSQL)
}

func (e Event) validateStep(s Step) error {
	if s.Ms < 0 {
		return fmt.Errorf("ms: below 0")
	}
	if s.Type == StepQuery && !isPlace(s.Ref, len(e.Queries)) {
		return fmt.Errorf("ref: must be a place in queries")
	}
	if s.Type == StepError && !isPlace(s.Ref, len(e.Errors)) {
		return fmt.Errorf("ref: must be a place in errors")
	}
	return firstError(
		missingOrTooLong("type", string(s.Type), maxStepType),
		tooLong("text", s.Text, maxStepText),
	)
}

func isPlace(ref *int, length int) bool {
	return ref != nil && *ref >= 0 && *ref < length
}

func isHexID(s string) bool {
	return len(s) == 32 && strings.Trim(s, "0123456789abcdef") == ""
}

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
