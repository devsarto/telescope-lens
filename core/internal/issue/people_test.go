package issue

import (
	"errors"
	"fmt"
	"testing"
	"time"

	"lensd/internal/event"
)

func at(ms int64) time.Time { return time.UnixMilli(start + ms) }

// seen is the same failure in a release and by somebody.
func seen(ms int64, release, user string) event.Event {
	e := failure(ms, "no stock")
	e.App.Release, e.User = release, user
	return e
}

func actions(i Issue) (names []string) {
	for _, entry := range i.Activity() {
		names = append(names, entry.Action)
	}
	return names
}

func TestUsersAreCountedOnce(t *testing.T) {
	i, _ := setUp(t)
	for n := range 300 {
		process(t, i, seen(int64(n), "1", fmt.Sprint("user", n%120)), seen(int64(1000+n), "1", ""))
	}
	if one := only(t, i, Open); one.Users != 120 || one.Count != 600 {
		t.Errorf("%d users of %d, want 120 of 600", one.Users, one.Count)
	}
}

func TestSnooze(t *testing.T) {
	for name, test := range map[string]struct {
		until Snooze
		still event.Event
		wakes event.Event
	}{
		"after some more": {Snooze{Count: 2}, seen(20, "1", "a"), seen(30, "1", "a")},
		"more users":      {Snooze{Users: 1}, seen(20, "1", "a"), seen(30, "1", "b")},
	} {
		t.Run(name, func(t *testing.T) {
			i, _ := setUp(t)
			process(t, i, seen(1, "1", "a"))
			id := only(t, i, Open).ID
			if err := i.Ignore(t.Context(), id, "jane", test.until, at(10)); err != nil {
				t.Fatal(err)
			}
			process(t, i, test.still)
			only(t, i, Ignored)
			process(t, i, test.wakes)
			if one := only(t, i, Open); fmt.Sprint(actions(one)) != "[unsnoozed snoozed]" || one.Snooze != (Snooze{}) {
				t.Errorf("%v %+v", actions(one), one.Snooze)
			}
		})
	}
}

func TestSnoozeUntilATime(t *testing.T) {
	i, _ := setUp(t)
	process(t, i, seen(1, "1", "a"))
	id := only(t, i, Open).ID
	if err := i.Ignore(t.Context(), id, "jane", Snooze{Until: start + 1000}, at(10)); err != nil {
		t.Fatal(err)
	}
	for _, test := range []struct {
		now  int64
		want Status
	}{{999, Ignored}, {1000, Open}} {
		if err := i.WakeRested(t.Context(), at(test.now)); err != nil {
			t.Fatal(err)
		}
		only(t, i, test.want)
	}

	if err := i.Ignore(t.Context(), id, "jane", Snooze{}, at(2000)); err != nil { // for good
		t.Fatal(err)
	}
	if err := i.WakeRested(t.Context(), at(1<<40)); err != nil {
		t.Fatal(err)
	}
	process(t, i, seen(3000, "2", "b"))
	only(t, i, Ignored)
}

func TestResolvedInTheNextRelease(t *testing.T) {
	i, _ := setUp(t)
	process(t, i, seen(1, "1.0", "a"))
	id := only(t, i, Open).ID
	if err := i.Resolve(t.Context(), id, "jane", true, at(10)); err != nil {
		t.Fatal(err)
	}
	process(t, i, seen(20, "1.0", "a")) // the old release still runs
	if one := only(t, i, Resolved); one.Count != 2 || one.ResolvedBy != "jane" || one.ResolvedIn != "1.0" {
		t.Errorf("%+v", one)
	}
	process(t, i, seen(30, "1.1", "a"))
	if one := only(t, i, Open); one.Regressions != 1 || one.LastRelease != "1.1" || one.FirstRelease != "1.0" || one.NextRelease || fmt.Sprint(actions(one)) != "[regressed resolved]" {
		t.Errorf("%+v", one)
	}
	list, all, err := i.Page(t.Context(), Filter{BackIn: "1.1", Back: at(25)}, ByCount, 0, 10)
	if err != nil || all != 1 || len(list) != 1 {
		t.Errorf("%d %v", all, err)
	}
}

func TestPeopleAndTheirWords(t *testing.T) {
	i, store := setUp(t)
	process(t, i, seen(1, "1", "a"), failure(2, "another one entirely"))
	id := int64(1)
	for _, err := range []error{
		i.Assign(t.Context(), id, "jane", " joe ", at(10)), i.Comment(t.Context(), id, "jane", "look at the <b>stock</b>", at(11)),
		i.Resolve(t.Context(), id, "joe", false, at(12)), i.Reopen(t.Context(), id, "joe", at(13)),
	} {
		if err != nil {
			t.Fatal(err)
		}
	}
	one, err := i.Get(t.Context(), id)
	if err != nil || one.Assignee != "joe" || one.Status != Open || fmt.Sprint(actions(one)) != "[reopened resolved comment assigned]" || one.Activity()[2].Body != "look at the <b>stock</b>" {
		t.Errorf("%+v %v", one, err)
	}
	for filter, want := range map[Filter]int{{}: 2, {Assignee: "joe"}: 1, {Assignee: None}: 1, {Words: "STOCK"}: 1, {Words: "100%"}: 0, {Tag: "release:1"}: 1, {Tag: "release:2"}: 0, {FirstIn: "1"}: 1, {Status: Resolved}: 0} {
		if list, all, err := i.Page(t.Context(), filter, ByLastSeen, 0, 10); err != nil || all != want || len(list) != want {
			t.Errorf("%+v: %d of %d %v, want %d", filter, len(list), all, err, want)
		}
	}
	if by, err := i.CountBy(t.Context(), Filter{}, "status"); err != nil || by["open"] != 2 {
		t.Errorf("%v %v", by, err)
	}

	if err := i.Delete(t.Context(), id); err != nil {
		t.Fatal(err)
	}
	var left int
	if err := store.QueryRow("SELECT count(*) FROM events WHERE issue_id = ?", id).Scan(&left); err != nil || left != 0 {
		t.Errorf("%d occurrences are left %v", left, err)
	}
	for _, err := range []error{i.Delete(t.Context(), id), i.Comment(t.Context(), id, "jane", "x", at(20))} {
		if !errors.Is(err, ErrNotFound) {
			t.Errorf("%v, want that it is not there", err)
		}
	}
}
