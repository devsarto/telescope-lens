package metric

import (
	"context"
	"fmt"
	"slices"
	"testing"
	"time"

	"lensd/internal/event"
)

const day = 24 * hour

// midnight is the day of noon.
var midnight = noon.Truncate(24 * time.Hour)

func allToDays(t *testing.T, m *Metrics, now time.Time) (steps int) {
	t.Helper()
	for {
		some, err := m.HoursToDays(t.Context(), now)
		if err != nil {
			t.Fatal(err)
		}
		if !some {
			return steps
		}
		steps++
	}
}

func TestHoursToDays(t *testing.T) {
	m, store := setUp(t)
	const begin = -12 * hour // midnight, seen from noon
	process(t, m,
		run(event.Request, "GET /a", begin, 10, event.OK), // the first hour, whose row becomes that of the day
		run(event.Request, "GET /a", begin+5*hour, 30, event.Failed),
		run(event.Request, "GET /a", begin+day-1, 20, event.OK),
		run(event.Request, "GET /b", begin+7*hour, 1, event.OK),
		run(event.Job, "GET /a", begin+7*hour, 2, event.OK),
		run(event.Request, "GET /a", begin+day, 5, event.OK), // the next day
		run(event.Request, "GET /a", begin+day+hour, 6, event.OK),
	)
	before := all(t, store)
	if steps := allToDays(t, m, midnight.Add(24*time.Hour+keepHours-time.Millisecond)); steps != 0 {
		t.Errorf("%d steps before the whole day was old enough", steps)
	}
	compare(t, store, before...)

	want := []string{
		"attempt -12 GET /a\x1f\x1f: 1 0 2 2",
		"job -12 GET /a: 1 0 2 2",
		"request -12 GET /a: 3 1 60 30",
		"request -12 GET /b: 1 0 1 1",
		"request 12 GET /a: 1 0 5 5",
		"request 13 GET /a: 1 0 6 6",
	}
	for range 2 { // the second time there is nothing to do
		allToDays(t, m, midnight.Add(24*time.Hour+keepHours))
		compare(t, store, want...)
	}

	// A message that comes this late is counted in the day.
	process(t, m, run(event.Request, "GET /a", begin+9*hour, 99, event.OK), run(event.Request, "GET /c", begin+9*hour, 1, event.OK))
	allToDays(t, m, midnight.Add(24*time.Hour+keepHours))
	want[2] = "request -12 GET /a: 4 1 159 99"
	compare(t, store, slices.Insert(want, 4, "request -12 GET /c: 1 0 1 1")...)
}

func TestEveryKindBecomesDays(t *testing.T) {
	m, store := setUp(t)
	first := 0
	e := run(event.Request, "a", hour, 1, event.OK)
	e.Queries = []event.Query{{SQL: "a", N: 1, Ms: 1}}
	e.Timeline = []event.Step{{Type: event.StepQuery, Ref: &first, Ms: 1}}
	process(t, m, e, run(event.Job, "a", 2*hour, 1, event.OK), run(event.Command, "a", 3*hour, 1, event.OK), run(event.Cron, "a", 4*hour, 1, event.OK))
	allToDays(t, m, noon.Add(2*keepHours))
	compare(t, store, "attempt -12 a\x1f\x1f: 1 0 1 1", "command -12 a: 1 0 1 1", "cron -12 a: 1 0 1 1", "job -12 a: 1 0 1 1", "query -12 a: 1 0 1 1", "request -12 a: 1 0 1 1", "step -12 query: 1 0 0 0")
}

// At every step, and in any range of whole days or of hours that are still apart, the numbers are the same.
func TestRangesStayRightWhileHoursAreAdded(t *testing.T) {
	m, _ := setUp(t)
	var batch []event.Event
	for h := range int64(4 * 24) {
		batch = append(batch, run(event.Request, fmt.Sprint("GET /", h%3), -12*hour+h*hour, float64(h), event.OK))
	}
	process(t, m, batch...)
	at := func(days, hours int) time.Time {
		return midnight.Add(time.Duration(days*24+hours) * time.Hour)
	}
	ranges := [][2]time.Time{{at(0, 0), at(4, 0)}, {at(0, 0), at(1, 0)}, {at(1, 0), at(2, 0)}, {at(1, 0), at(3, 5)}, {at(2, 0), at(2, 1)}, {at(2, 3), at(3, 7)}, {at(-1, 0), at(0, 0)}}
	read := func() (list []string) {
		for _, r := range ranges {
			names, err := m.Names(t.Context(), "request", r[0], r[1], ByTotal, 10)
			if err != nil {
				t.Fatal(err)
			}
			list = append(list, fmt.Sprint(names.List, names.All, names.Count, names.Failed))
		}
		return list
	}
	want := read()
	now := at(2, 0).Add(keepHours) // two days are old enough
	steps := 0
	for some := true; some; steps++ {
		var err error
		if some, err = m.HoursToDays(t.Context(), now); err != nil {
			t.Fatal(err)
		}
		if got := read(); !slices.Equal(got, want) {
			t.Fatalf("step %d: got\n%s\nwant\n%s", steps, got, want)
		}
	}
	if steps != 2*24+1 {
		t.Errorf("%d steps", steps)
	}

	// A range that begins or ends inside a day whose hours are gone has the whole day.
	whole, err := m.Names(t.Context(), "request", at(1, 0), at(2, 0), ByTotal, 10)
	if err != nil {
		t.Fatal(err)
	}
	for _, r := range [][2]time.Time{{at(1, 9), at(2, 0)}, {at(1, 0), at(1, 3)}, {at(1, 9), at(1, 10)}} {
		if got, err := m.Names(t.Context(), "request", r[0], r[1], ByTotal, 10); err != nil || !slices.Equal(got.List, whole.List) || !got.Day || !got.From.Equal(at(1, 0)) {
			t.Errorf("%v: got %v %v, want %v", r, got, err, whole)
		}
	}
	if got, err := m.Names(t.Context(), "request", at(2, 0), at(3, 0), ByTotal, 10); err != nil || got.Day || !got.From.Equal(at(2, 0)) {
		t.Errorf("the first day that still has its hours: %v %v", got, err)
	}
	if began, ended, ok, err := m.LastLike(t.Context(), "request", Like{}, at(1, 20)); err != nil || !ok || !began.Equal(at(1, 0)) || !ended.Equal(at(2, 0)) {
		t.Errorf("the last one before the evening: from %v to %v %v %v", began, ended, ok, err)
	}
	hours, err := m.Hours(t.Context(), "request", "GET /0", at(1, 12), at(2, 6))
	if err != nil || len(hours) != 3 || !hours[0].Day || !hours[0].Began.Equal(at(1, 0)) || hours[0].Count != 8 || hours[1].Day || !hours[1].Began.Equal(at(2, 0)) {
		t.Errorf("got %+v %v", hours, err)
	}
}

// Stopped in the middle, nothing of the hour is changed.
func TestHoursToDaysIsAllOrNothing(t *testing.T) {
	m, store := setUp(t)
	process(t, m, run(event.Request, "a", 0, 1, event.OK), run(event.Job, "a", 0, 1, event.OK), run(event.Request, "a", hour, 1, event.OK))
	before := all(t, store)
	if _, err := store.Exec("CREATE TRIGGER fail BEFORE INSERT ON state BEGIN SELECT RAISE(FAIL, 'no'); END"); err != nil {
		t.Fatal(err)
	}
	if some, err := m.HoursToDays(t.Context(), noon.Add(2*keepHours)); some || err == nil {
		t.Errorf("got %v %v", some, err)
	}
	compare(t, store, before...)
	stopped, stop := context.WithCancel(t.Context())
	stop()
	if _, err := m.HoursToDays(stopped, noon.Add(2*keepHours)); err == nil {
		t.Error("it did not stop")
	}
	compare(t, store, before...)
}
