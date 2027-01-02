package event

import (
	"bytes"
	"encoding/json/v2"
	"errors"
	"fmt"
)

// MaxLine is the longest line Parse accepts, in bytes, without its newline.
const MaxLine = 1 << 20

// Parse reads one line of the inbox. The event it returns has passed Check.
func Parse(line []byte) (Event, error) {
	e, err := decode(line)
	if err != nil {
		return Event{}, err
	}
	if err := e.Check(); err != nil {
		return Event{}, err
	}
	return e, nil
}

func decode(line []byte) (Event, error) {
	line = bytes.TrimSuffix(line, []byte("\n"))
	if len(line) > MaxLine {
		return Event{}, fmt.Errorf("line: %d bytes, the limit is %d", len(line), MaxLine)
	}
	// This ms hides the one in Event. It is a pointer because 0 is a real duration, and a missing one
	// must not pass for it.
	var message struct {
		Event
		Ms *float64 `json:"ms"`
	}
	if err := json.Unmarshal(line, &message); err != nil {
		return Event{}, fmt.Errorf("json: %w", err)
	}
	e := message.Event
	if message.Ms != nil {
		e.Ms = *message.Ms
	} else if e.Kind != Failure {
		return Event{}, errors.New("ms: missing")
	}
	for _, failure := range e.Errors {
		for i := range failure.Frames {
			f := &failure.Frames[i]
			f.NoMap = "" // only lensd knows this
			if cutText(&f.Code, maxCode); f.CodeFrom < 0 || f.CodeFrom > maxPosition {
				f.Code, f.CodeFrom = "", 0
			}
		}
	}
	return e, nil
}
