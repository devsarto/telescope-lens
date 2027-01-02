package alert

import (
	"errors"
	"fmt"
	"testing"
	"time"
)

func TestHistory(t *testing.T) {
	x := setUp(t)
	history := func() (list []string) {
		t.Helper()
		all, err := x.History(t.Context(), time.Now().Add(-time.Hour), 100)
		if err != nil {
			t.Fatal(err)
		}
		for _, s := range all {
			list = append(list, fmt.Sprintf("%s %d %s %q", s.Connection, s.Issue, s.Reason, s.Error))
		}
		return list
	}
	x.noteAll([]Issue{{ID: 1, Class: "A", Count: 1}, {ID: 2, Class: "B", Count: 9, CameBack: true}})
	x.after(0)
	want := []string{`one 2 regression ""`, `one 1 new ""`}
	if got := history(); fmt.Sprint(got) != fmt.Sprint(want) {
		t.Errorf("got %q, want %q", got, want)
	}

	// A service that is dead for long has one line, and one more when it takes the alert at last.
	x.service.answer = func(Notice) error { return errors.New("no answer") }
	x.note(3, 3)
	for range 4 {
		x.after(time.Hour)
	}
	if got := history(); len(got) != 3 || got[0] != `one 3 new "no answer"` {
		t.Errorf("got %q", got)
	}
	x.service.answer = nil
	x.after(time.Hour)
	if got := history(); len(got) != 4 || got[0] != `one 3 new ""` {
		t.Errorf("got %q", got)
	}

	if some, err := x.DeleteOld(t.Context(), time.Now().Add(-time.Hour)); some || err != nil {
		t.Errorf("deleted what is new: %v", err)
	}
	if some, err := x.DeleteOld(t.Context(), time.Now().Add(time.Hour)); !some || err != nil || len(history()) != 0 {
		t.Errorf("%v %v, left %q", some, err, history())
	}
}
