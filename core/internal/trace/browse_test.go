package trace

import (
	"fmt"
	"strings"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
)

func TestEach(t *testing.T) {
	tr, _ := setUp(t)
	began := time.Now().Add(-time.Hour)
	var batch []event.Event
	for n := range 250 {
		kind := event.Request
		if n%2 == 1 {
			kind = event.Job
		}
		e := event.Event{ID: fmt.Sprintf("%032x", n+1), Kind: kind, Time: began.Add(time.Duration(n) * time.Second).UnixMilli(), Name: fmt.Sprint("work ", n), Outcome: event.OK, Ms: 1}
		if n == 3 {
			e.Name = "a Rare one"
		}
		batch = append(batch, e)
	}
	process(t, tr, batch...)
	read := func(b Browse, most int) (names []string, b2 Browsed) {
		t.Helper()
		if b.Within == 0 {
			b.Within = time.Minute
		}
		b2, err := tr.Each(t.Context(), b, func(_ Position, e *event.Event) bool {
			names = append(names, e.Name)
			return len(names) < most
		})
		if err != nil {
			t.Fatal(err)
		}
		return names, b2
	}

	if all, _ := read(Browse{}, 1000); len(all) != 250 || all[0] != "work 249" || all[249] != "work 0" {
		t.Errorf("%d, %v", len(all), all)
	}
	if jobs, _ := read(Browse{Kinds: []event.Kind{event.Job}}, 1000); len(jobs) != 125 {
		t.Errorf("%d jobs", len(jobs))
	}
	first, where := read(Browse{}, 100)
	rest, _ := read(Browse{After: where.Last}, 1000)
	if got := strings.Join(append(first, rest...), ","); len(rest) != 150 || rest[0] != "work 149" {
		t.Errorf("it does not go on where it was: %s", got)
	}
	if some, _ := read(Browse{Since: began.Add(10 * time.Second), Until: began.Add(20 * time.Second)}, 1000); len(some) < 10 || len(some) > 11 {
		t.Errorf("%d in ten seconds: %v", len(some), some)
	}
	if rare, _ := read(Browse{Containing: db.NewWords("rare")}, 1000); fmt.Sprint(rare) != "[a Rare one]" {
		t.Errorf("%v", rare)
	}
	if _, where := read(Browse{Within: time.Nanosecond, Containing: db.NewWords("nothing like it")}, 1000); !where.Cut {
		t.Error("it does not say that it did not look at everything")
	}
}
