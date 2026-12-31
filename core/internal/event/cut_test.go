package event

import (
	"strings"
	"testing"
	"unicode/utf8"
)

func TestCutMakesAnEventValid(t *testing.T) {
	long := strings.Repeat("aé€😀", 1000)
	e := Event{
		V: Version, ID: strings.Repeat("a", 32), Kind: Failure, Time: minTime, Name: long, Path: long, User: long,
		App: App{Release: long, Environment: long, SDK: SDK{long, long}},
	}
	for range maxErrors + 1 {
		failure := Error{Class: long, Message: long}
		for range maxFrames + 1 {
			failure.Frames = append(failure.Frames, Frame{File: long, Function: long})
		}
		e.Errors = append(e.Errors, failure)
	}
	for range maxSteps + 1 {
		e.Timeline = append(e.Timeline, Step{Type: StepType(long), Text: long})
	}
	e.Errors[0].Class, e.Errors[maxErrors].Class = "first", "last"

	e.Cut()
	if err := e.Check(); err != nil {
		t.Fatal(err)
	}
	if len(e.Errors) != maxErrors || e.Errors[0].Class != "first" || len(e.Timeline) != maxSteps || !e.DetailsDropped {
		t.Errorf("%d errors, %d steps, dropped %v", len(e.Errors), len(e.Timeline), e.DetailsDropped)
	}
	for _, text := range []string{e.Name, e.Path, e.App.SDK.Name, e.Errors[1].Class, e.Timeline[0].Text} {
		if !utf8.ValidString(text) || len(text) < 90 {
			t.Errorf("cut badly to %d bytes", len(text))
		}
	}
}

func TestCutLeavesAShortEventAlone(t *testing.T) {
	e := Event{Name: "é", Errors: []Error{{Class: "E", Frames: []Frame{{File: "a.js"}}}}}
	e.Cut()
	if e.Name != "é" || len(e.Errors) != 1 || len(e.Errors[0].Frames) != 1 || e.DetailsDropped {
		t.Errorf("changed to %+v", e)
	}
}
