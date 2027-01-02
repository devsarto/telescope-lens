package issue

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"testing"

	"lensd/internal/event"
)

// other is another failure than seen's, in the same way.
func other(ms int64, release, user string) event.Event {
	e := seen(ms, release, user)
	e.Errors[0].Message = "the shelf is empty"
	return e
}

func TestMerge(t *testing.T) {
	i, store := setUp(t)
	var told [][2]int64
	i.Merged = func(_ context.Context, _ *sql.Tx, from, into int64) error {
		told = append(told, [2]int64{from, into})
		return nil
	}
	process(t, i, seen(10, "1.1", "a"), seen(11, "1.1", "b"), other(5, "1.0", "b"), other(20, "1.2", "c"), failure(30, "a third one"))
	for _, err := range []error{i.Comment(t.Context(), 2, "joe", "of the second", at(40)), i.Comment(t.Context(), 1, "jane", "of the first", at(41))} {
		if err != nil {
			t.Fatal(err)
		}
	}
	if n, err := i.Merge(t.Context(), 1, []int64{1, 2, 2, 99}, "jane", at(50)); n != 1 || err != nil {
		t.Fatalf("%d %v", n, err)
	}
	one, err := i.Get(t.Context(), 1)
	if err != nil || one.Count != 4 || one.Users != 3 || one.FirstSeen != at(5) || one.LastSeen != at(20) || one.FirstRelease != "1.0" || one.LastRelease != "1.2" ||
		fmt.Sprint(actions(one)) != "[merged comment comment]" || one.Activity()[2].Body != "of the second" {
		t.Errorf("%+v %v", one, err)
	}
	if got := occurrences(t, i, 1); len(got) != 4 {
		t.Errorf("%d occurrences", len(got))
	}
	if _, err := i.Get(t.Context(), 2); !errors.Is(err, ErrNotFound) {
		t.Errorf("the other one is still there: %v", err)
	}
	if fmt.Sprint(told) != "[[2 1]]" {
		t.Errorf("told %v", told)
	}

	// What happens later is counted there, and found there.
	late := other(60, "1.2", "d")
	process(t, i, late)
	if one, _ := i.Get(t.Context(), 1); one.Count != 5 || one.Users != 4 {
		t.Errorf("%d of %d users", one.Count, one.Users)
	}
	if members, err := i.OfMessage(t.Context(), late); err != nil || members[0].IssueID != 1 {
		t.Errorf("%+v %v", members, err)
	}

	// The one that has it goes into a third: everything follows.
	if n, err := i.Merge(t.Context(), 3, []int64{1}, "jane", at(70)); n != 1 || err != nil {
		t.Fatalf("%d %v", n, err)
	}
	process(t, i, other(80, "1.2", "e"), seen(81, "1.2", "e"))
	folds, err := i.Folds(t.Context(), 3)
	if one := only(t, i, Open); err != nil || one.ID != 3 || one.Count != 8 || len(folds) != 2 || folds[0].Title != "Failure: the shelf is empty" {
		t.Errorf("%+v %+v %v", one, folds, err)
	}

	if err := i.SplitOff(t.Context(), 3, folds[0].Fingerprint, "jane", at(90)); err != nil {
		t.Fatal(err)
	}
	if err := i.SplitOff(t.Context(), 3, folds[0].Fingerprint, "jane", at(90)); !errors.Is(err, ErrNotFound) {
		t.Errorf("split off twice: %v", err)
	}
	process(t, i, other(100, "1.2", "e"))
	if list, all, err := i.Page(t.Context(), Filter{}, ByLastSeen, 0, 10); err != nil || all != 2 || list[0].Count != 1 || list[1].Count != 8 {
		t.Errorf("%+v %v", list, err)
	}

	// Who deletes it wants to hear of all of it again.
	if err := i.Delete(t.Context(), 3); err != nil {
		t.Fatal(err)
	}
	var left int
	if err := store.QueryRow("SELECT count(*) FROM state WHERE key LIKE 'issue.folded.%'").Scan(&left); err != nil || left != 0 {
		t.Errorf("%d are left %v", left, err)
	}
	if _, err := i.Merge(t.Context(), 99, []int64{1}, "jane", at(110)); err != nil && !errors.Is(err, ErrNotFound) {
		t.Errorf("%v", err)
	}
}

// An id belongs to one issue for good: numbers, explanations and links have it.
func TestIDsAreNotUsedAgain(t *testing.T) {
	i, _ := setUp(t)
	process(t, i, failure(1, "one"), failure(2, "two"), failure(3, "three"))
	if err := i.Delete(t.Context(), 3); err != nil {
		t.Fatal(err)
	}
	process(t, i, failure(4, "four"))
	if _, err := i.Merge(t.Context(), 1, []int64{4}, "jane", at(5)); err != nil {
		t.Fatal(err)
	}
	if err := i.Delete(t.Context(), 2); err != nil { // a lower one changes nothing
		t.Fatal(err)
	}
	process(t, i, failure(6, "five"), failure(7, "six"))
	for id, message := range map[int64]string{1: "one", 5: "five", 6: "six"} {
		if one, err := i.Get(t.Context(), id); err != nil || one.Message != message {
			t.Errorf("issue %d: %q %v", id, one.Message, err)
		}
	}
}

// What an issue had before it was merged into another one is not new in the next summary.
func TestChangeSinceAMerge(t *testing.T) {
	i, store := setUp(t)
	process(t, i, failure(1, "one"), failure(2, "two"), failure(3, "two"), failure(4, "two"))
	before, err := ChangeSince(t.Context(), store, nil, 3)
	if err != nil {
		t.Fatal(err)
	}
	process(t, i, failure(5, "two"), failure(6, "new"), failure(7, "new"))
	for from, into := range map[int64]int64{2: 1, 3: 1} {
		if _, err := i.Merge(t.Context(), into, []int64{from}, "jane", at(8)); err != nil {
			t.Fatal(err)
		}
	}
	c, err := ChangeSince(t.Context(), store, before.Counts, 3)
	if err != nil || len(c.Most) != 1 || c.Most[0].Times != 3 {
		t.Errorf("%+v %v", c, err)
	}
	if c, err = ChangeSince(t.Context(), store, c.Counts, 3); err != nil || len(c.Most) != 0 {
		t.Errorf("nothing happened since: %+v %v", c, err)
	}
}
