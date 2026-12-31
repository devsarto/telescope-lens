package event

import (
	"bytes"
	"encoding/json/v2"
	"fmt"
)

// MaxLine is the longest line Parse accepts, in bytes, without its newline.
const MaxLine = 1 << 20

// Parse reads one line of the inbox. The event it returns is valid.
func Parse(line []byte) (Event, error) {
	line = bytes.TrimSuffix(line, []byte("\n"))
	if len(line) > MaxLine {
		return Event{}, fmt.Errorf("line: %d bytes, the limit is %d", len(line), MaxLine)
	}
	e := Event{Ms: -1} // so that a missing ms is seen as missing, not as 0
	if err := json.Unmarshal(line, &e); err != nil {
		return Event{}, fmt.Errorf("json: %w", err)
	}
	if e.Kind == Failure {
		e.Ms = 0
	}
	if err := e.Validate(); err != nil {
		return Event{}, err
	}
	return e, nil
}
