package issue

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"slices"
	"strings"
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
	process(t, i, in(1, "production"), in(2, ""), in(3, "Production"), in(4, "staging"), in(5, "staging"))
	if len(told) != 1 || told[0].App.Environment != "staging" || told[0].Before != nil ||
		len(told[0].AlsoIn) != 2 || told[0].AlsoIn[0].Environment != "Production" || told[0].AlsoIn[1].Environment != "" {
		t.Errorf("got %+v", told)
	}
}

func TestTellsOfAnotherEnvironmentOnce(t *testing.T) {
	i, store := setUp(t)
	var told []string
	i.tell = func(_ context.Context, _ *sql.Tx, news []News) error {
		for _, n := range news {
			told = append(told, fmt.Sprintf("%s after %q back=%v", n.App.Environment, n.Before, n.CameBack))
		}
		return nil
	}
	at := int64(0)
	happens := func(want string, environments ...string) {
		t.Helper()
		var batch []event.Event
		for _, name := range environments {
			at++
			e := failure(at, "one")
			e.App.Environment = name
			batch = append(batch, e)
		}
		told = nil
		process(t, i, batch...)
		if got := strings.Join(told, ", "); got != want {
			t.Errorf("%q: got %s, want %s", environments, got, want)
		}
	}
	happens(`staging after [] back=false`, "staging")
	happens("", "staging", "Staging")
	happens(`production after ["staging"] back=false`, "staging", "production")
	happens("", "production", "staging", "PRODUCTION")
	happens(` after ["staging" "production"] back=false`, "")
	happens("", "")
	if err := i.Resolve(t.Context(), 1, time.UnixMilli(start+at)); err != nil {
		t.Fatal(err)
	}
	happens(`production after [] back=true`, "production")
	if err := i.Resolve(t.Context(), 1, time.UnixMilli(start+at)); err != nil {
		t.Fatal(err)
	}
	happens(`qa after ["staging" "production" ""] back=true`, "qa")

	// Nobody has noted it for an issue from before, and a damaged row must not stop storing.
	for _, row := range []any{nil, "{"} {
		if _, err := store.Exec("UPDATE issues SET environments = ?", row); err != nil {
			t.Fatal(err)
		}
		happens("", "elsewhere", "production")
	}
}

// Somebody can give each branch an environment. What is over the limit is never told, also not again and again.
func TestAnIssueHoldsSoManyEnvironments(t *testing.T) {
	i, store := setUp(t)
	told := 0
	i.tell = func(_ context.Context, _ *sql.Tx, news []News) error { told += len(news); return nil }
	for range 2 {
		for n := range maxEnvironments + 10 {
			e := failure(int64(n), "one")
			e.App.Environment = fmt.Sprint("branch-", n)
			process(t, i, e)
		}
	}
	var held int
	if err := store.QueryRow("SELECT json_array_length(environments) FROM issues").Scan(&held); err != nil || held != maxEnvironments || told != maxEnvironments {
		t.Errorf("holds %d and told %d times, want %d: %v", held, told, maxEnvironments, err)
	}
}
