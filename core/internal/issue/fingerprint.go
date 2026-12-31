package issue

import (
	"crypto/sha256"
	"encoding/hex"
	"regexp"
	"strconv"
	"strings"

	"lensd/internal/event"
)

// fingerprint is the same for two errors with the same cause. doc.go explains the rule.
func fingerprint(e event.Error) string {
	frame, found := cause(e.Frames)
	function := functionName(frame.Function)
	parts := []string{className(e.Class), frame.File, function}
	if !found || !frame.InApp || !isNamed(function) {
		parts = append(parts, template(e.Message))
	}
	sum := sha256.Sum256([]byte(strings.Join(parts, "\x00")))
	return hex.EncodeToString(sum[:16])
}

// cause is the first frame of the application's own code, or else the first frame that says anything.
func cause(frames []event.Frame) (frame event.Frame, found bool) {
	for _, f := range frames {
		if f.File == "" && f.Function == "" {
			continue
		}
		if f.InApp {
			return f, true
		}
		if !found {
			frame, found = f, true
		}
	}
	return frame, found
}

// place is where a person should look: file:line, or the function when the file is not known.
func place(e event.Error) string {
	frame, _ := cause(e.Frames)
	switch {
	case frame.File == "":
		return functionName(frame.Function)
	case frame.Line == 0:
		return frame.File
	}
	return frame.File + ":" + strconv.Itoa(frame.Line)
}

// className leaves out what follows a zero byte: there, some languages put the file and line of a class
// that has no name.
func className(class string) string {
	name, _, _ := strings.Cut(class, "\x00")
	return name
}

var position = regexp.MustCompile(`:\d+`)

// functionName leaves out a line number, which some languages put in the name of a closure.
func functionName(function string) string {
	return position.ReplaceAllString(className(function), "")
}

// isNamed is false for {closure}, <anonymous>, <lambda> and the like.
func isNamed(function string) bool {
	return function != "" && !strings.ContainsAny(function, "{<(")
}

// The parts of a message that differ each time: a UUID, and any word with a digit in it, which covers
// numbers, hashes and ids. Several joined by . , : or - are one value, such as a date.
var values = regexp.MustCompile(`(?i)\b[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\b|-?[\pL_]*\d[\pL\d_]*(?:[.,:-][\pL_]*\d[\pL\d_]*)*`)

func template(message string) string {
	return values.ReplaceAllString(message, "#")
}
