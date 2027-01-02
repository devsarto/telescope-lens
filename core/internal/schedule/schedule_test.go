package schedule

import (
	"encoding/json/jsontext"
	"fmt"
	"path/filepath"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
)

var noon = time.Date(2026, 12, 31, 12, 0, 0, 0, time.UTC)

func setUp(t *testing.T) (*Schedule, func(batch ...event.Event)) {
	t.Helper()
	store, err := db.Open(filepath.Join(t.TempDir(), "lens.sqlite"))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { store.Close() })
	s := New(store)
	return s, func(batch ...event.Event) {
		t.Helper()
		tx, err := store.Begin()
		if err != nil {
			t.Fatal(err)
		}
		defer tx.Rollback()
		if err := s.Process(t.Context(), tx, batch); err != nil {
			t.Fatal(err)
		}
		if err := tx.Commit(); err != nil {
			t.Fatal(err)
		}
	}
}

func run(name string, after time.Duration, outcome event.Outcome) event.Event {
	e := event.Event{Kind: event.Cron, Name: name, Time: noon.Add(after).UnixMilli(), Ms: 20, Outcome: outcome, Facts: jsontext.Value(`{"expression":"0 3 * * *"}`)}
	if outcome == event.Failed {
		e.Errors = []event.Error{{Class: "E", Message: fmt.Sprintf("broke after %s", after)}}
	}
	return e
}

func tasks(t *testing.T, s *Schedule, now time.Time) []Task {
	t.Helper()
	list, err := s.Tasks(t.Context(), now)
	if err != nil {
		t.Fatal(err)
	}
	return list
}

func TestTasks(t *testing.T) {
	s, process := setUp(t)
	process(run("backup", 0, event.OK), run("backup", 2*time.Hour, event.Failed), run("a", time.Hour, event.OK), event.Event{Kind: event.Job, Name: "job"})
	process(run("backup", 3*time.Hour, event.Failed), run("backup", time.Hour, event.Failed), run("backup", 4*time.Hour, event.Skipped))
	list := tasks(t, s, noon.Add(5*time.Hour))
	if len(list) != 2 || list[0].Name != "backup" || list[1].Name != "a" || list[1].FailedRuns != 0 || list[1].Error != "" {
		t.Fatalf("%+v", list)
	}
	b := list[0]
	if b.FailedRuns != 2 || b.Since != noon.Add(2*time.Hour).UnixMilli() || b.Error != "E: broke after 3h0m0s" || b.Expression != "0 3 * * *" || b.Last != noon.Add(3*time.Hour).UnixMilli() {
		t.Errorf("%+v", b)
	}
	if len(b.Runs) != 4 || b.Runs[0].Failed || b.Runs[1].At != noon.Add(time.Hour).UnixMilli() || b.Runs[3].Ms != 20 {
		t.Errorf("%+v", b.Runs)
	}
	process(run("backup", 5*time.Hour, event.OK))
	if b := tasks(t, s, noon.Add(5*time.Hour))[0]; b.Name != "a" {
		t.Errorf("it works again, and is still first: %+v", b)
	}
	if list := tasks(t, s, noon.AddDate(0, 0, 30).Add(2*time.Hour)); len(list) != 1 || list[0].Name != "backup" {
		t.Errorf("one did not run for a month: %+v", list)
	}
}

// What is kept has a limit, and that of a task that runs once a day does not depend on how often the others ran.
func TestLimits(t *testing.T) {
	s, process := setUp(t)
	process(run("daily", 0, event.Failed))
	var often []event.Event
	for n := range 3 * maxRuns {
		often = append(often, run("often", time.Duration(n)*time.Minute, event.Failed))
	}
	process(often...)
	list := tasks(t, s, noon)
	if len(list) != 2 || list[0].FailedRuns != 3*maxRuns || list[0].Since != noon.UnixMilli() || len(list[0].Runs) != maxRuns || list[1].FailedRuns != 1 {
		t.Errorf("%+v", list)
	}
	for n := range maxTasks {
		process(run(fmt.Sprintf("import %d", n), time.Duration(n+200)*time.Minute, event.OK))
	}
	if list := tasks(t, s, noon); len(list) != maxTasks || list[0].Name == "daily" {
		t.Errorf("%d tasks, the first %+v", len(list), list[0])
	}
}
