package issue

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"slices"
	"testing"
	"time"

	"lensd/internal/event"
)

func TestTellsWhatIsNewOrCameBack(t *testing.T) {
	i, _ := setUp(t)
	var told []string
	i.tell = func(_ context.Context, _ *sql.Tx, news []News) error {
		for _, n := range news {
			told = append(told, fmt.Sprintf("%d %s x%d back=%v %s", n.Issue.ID, n.Issue.Message, n.Issue.Count, n.CameBack, n.App.Release))
		}
		return nil
	}
	check := func(what string, want ...string) {
		t.Helper()
		if !slices.Equal(told, want) {
			t.Errorf("%s: got %q, want %q", what, told, want)
		}
		told = nil
	}
	resolve := func(id, at int64) {
		t.Helper()
		if err := i.Resolve(t.Context(), id, time.UnixMilli(start+at)); err != nil {
			t.Fatal(err)
		}
	}
	first := failure(1, "one")
	first.App.Release = "1.4"
	process(t, i, first, failure(2, "one"), failure(3, "two"))
	check("two new", "1 one x2 back=false ", "2 two x1 back=false ")
	process(t, i, failure(4, "one"), failure(5, "two"))
	check("the same again")
	resolve(1, 10)
	process(t, i, failure(9, "one"))
	check("a late one from before it was resolved")
	back := failure(11, "one")
	back.App.Release = "1.5"
	process(t, i, back, failure(12, "two"))
	check("came back", "1 one x5 back=true 1.5")
	process(t, i, failure(13, "one"))
	check("the same after it came back")
	resolve(1, 20)
	process(t, i, failure(21, "one"))
	check("came back once more", "1 one x7 back=true ")
}

func TestTellsOfAMixedIssue(t *testing.T) {
	i, _ := setUp(t)
	var told []News
	i.tell = func(_ context.Context, _ *sql.Tx, news []News) error {
		told = append(told, news...)
		return nil
	}
	word := func(n int) string { return "page " + string(rune('a'+n)) }
	for n := range maxAtSpot + 5 {
		process(t, i, failure(int64(n), word(n)))
	}
	if len(told) != maxAtSpot+1 || !told[maxAtSpot].Issue.Mixed {
		t.Fatalf("told %d times, want %d, the mixed one last", len(told), maxAtSpot+1)
	}
	if err := i.Resolve(t.Context(), told[maxAtSpot].Issue.ID, time.UnixMilli(start+100)); err != nil {
		t.Fatal(err)
	}
	told = nil
	process(t, i, failure(101, "page z"))
	if len(told) != 1 || !told[0].CameBack || told[0].Issue.Regressed {
		t.Errorf("got %+v", told)
	}
}

func TestNothingIsStoredWhenTellingFails(t *testing.T) {
	i, store := setUp(t)
	odd := errors.New("odd")
	i.tell = func(context.Context, *sql.Tx, []News) error { return odd }
	tx, err := store.Begin()
	if err != nil {
		t.Fatal(err)
	}
	defer tx.Rollback()
	if err := i.Process(t.Context(), tx, []event.Event{failure(1, "one")}); !errors.Is(err, odd) {
		t.Errorf("got %v", err)
	}
}

// Somebody who wants to hear of production only must not miss one that came from both in the same moment.
func TestTellsTheOtherEnvironments(t *testing.T) {
	i, _ := setUp(t)
	var told []News
	i.tell = func(_ context.Context, _ *sql.Tx, news []News) error {
		told = append(told, news...)
		return nil
	}
	in := func(at int64, environment string) event.Event {
		e := failure(at, "one")
		e.App.Environment = environment
		return e
	}
	process(t, i, in(1, "production"), in(2, ""), in(3, "production"), in(4, "staging"), in(5, "staging"))
	if len(told) != 1 || told[0].App.Environment != "staging" || !slices.Equal(told[0].AlsoIn, []string{"production", ""}) {
		t.Errorf("got %+v", told)
	}
}
