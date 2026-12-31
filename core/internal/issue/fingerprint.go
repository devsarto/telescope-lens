package issue

import (
	"crypto/sha256"
	"encoding/hex"
	"strconv"
	"strings"

	"lensd/internal/event"
)

// fingerprint is the same for two errors that belong to one issue, and spot for all errors of one class that
// come from one function. text is the message without its values. doc.go explains the rule.
func fingerprint(e event.Error, text string) (print, spot string) {
	frame := origin(e.Frames)
	spot = hash(e.Class, frame.File, frame.Function)
	return hash(spot, text), spot
}

// restOf is the fingerprint of the one issue that takes what a spot has over its limit. No other has one part.
func restOf(spot string) string { return hash(spot) }

func hash(parts ...string) string {
	sum := sha256.Sum256([]byte(strings.Join(parts, "\x00")))
	return hex.EncodeToString(sum[:16])
}

// origin is the first frame of the application's own code, or else the first frame that says anything.
func origin(frames []event.Frame) event.Frame {
	var first event.Frame
	for _, f := range frames {
		if f.File == "" && f.Function == "" {
			continue
		}
		if f.InApp {
			return f
		}
		if first == (event.Frame{}) {
			first = f
		}
	}
	return first
}

// place is where a person should look: file:line, or the function when the file is not known.
func place(e event.Error) string {
	frame := origin(e.Frames)
	switch {
	case frame.File == "":
		return frame.Function
	case frame.Line == 0:
		return frame.File
	}
	return frame.File + ":" + strconv.Itoa(frame.Line)
}
