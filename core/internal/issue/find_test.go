package issue

import (
	"fmt"
	"slices"
	"strings"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
)

func TestFind(t *testing.T) {
	i, store := setUp(t)
	for n, class := range []string{"Old", "Solved", "New"} {
		e := failure(int64(n), "the Card was declined at 100%")
		e.Errors[0].Class = class
		process(t, i, e)
	}
	if _, err := store.Exec("UPDATE issues SET status = 'resolved' WHERE class = 'Solved'"); err != nil {
		t.Fatal(err)
	}
	find := func(text string) string {
		t.Helper()
		f, err := i.Find(t.Context(), Search{Words: db.NewWords(text), Limit: 10, Within: time.Hour})
		if err != nil || f.Cut || f.Looked != 3 {
			t.Errorf("%s: %+v %v", text, f, err)
		}
		var found []string
		for _, one := range f.List {
			found = append(found, one.Class+" "+string(one.Status))
		}
		return strings.Join(found, ", ")
	}
	const all = "New open, Solved resolved, Old open"
	for text, want := range map[string]string{"": all, "CARD declined": all, "solved": "Solved resolved", "src/a.x:3": "New open", "new card a.x": "New open",
		"100%": all, "%": all, "c_rd": "", "card stolen": ""} {
		if got := find(text); got != want {
			t.Errorf("%q: got %s, want %s", text, got, want)
		}
	}
}

func TestFindLess(t *testing.T) {
	i, store := setUp(t)
	happen := func(class, environment string, at int64) {
		e := failure(at, "")
		e.Errors[0].Class, e.App.Environment = class, environment
		process(t, i, e)
	}
	happen("Old", "staging", 1)
	happen("Solved", "production", 2)
	if _, err := store.Exec("UPDATE issues SET status = 'resolved', resolved_at = ?", start+2); err != nil {
		t.Fatal(err)
	}
	happen("Old", "Production", 3) // it came back, so staging does not count any more
	happen("New", "", 4)
	happen("Unknown", "production", 5)
	if _, err := store.Exec("UPDATE issues SET environments = NULL WHERE class = 'Unknown'"); err != nil {
		t.Fatal(err)
	}
	for want, search := range map[string]Search{
		"Unknown New Old":        {Status: Open},
		"Solved":                 {Status: Resolved},
		"Unknown New":            {Since: time.UnixMilli(start + 3), New: true},
		"Unknown New Old Solved": {Since: time.UnixMilli(start + 2)},
		"Old Solved":             {Environment: "production"},
		"Old":                    {Environment: "production", Status: Open},
		"":                       {Environment: "staging"},
	} {
		search.Limit, search.Within = 10, time.Hour
		f, err := i.Find(t.Context(), search)
		var got []string
		for _, one := range f.List {
			got = append(got, one.Class)
		}
		if err != nil || strings.Join(got, " ") != want {
			t.Errorf("%+v: got %v %v, want %s", search, got, err, want)
		}
	}
}

// Going on from each place gives every issue once, open and resolved, whatever the limits are.
func TestFindGoesOn(t *testing.T) {
	i, store := setUp(t)
	var want []string
	for n := range 23 {
		e := failure(int64(100-n/5), "")
		e.Errors[0].Class = fmt.Sprint("class ", n)
		process(t, i, e)
	}
	if _, err := store.Exec("UPDATE issues SET status = 'resolved' WHERE id % 3 = 0"); err != nil {
		t.Fatal(err)
	}
	list, err := i.Find(t.Context(), Search{Limit: 100, Within: time.Hour})
	if err != nil || len(list.List) != 23 {
		t.Fatalf("%+v %v", list, err)
	}
	for _, one := range list.List {
		want = append(want, one.Class)
	}
	for name, s := range map[string]Search{"by its limit": {Limit: 4, Within: time.Hour}, "by its time": {Limit: 4, Within: 0}} {
		var got []string
		for parts := 0; parts < 30; parts++ {
			f, err := i.Find(t.Context(), s)
			if err != nil {
				t.Fatal(err)
			}
			for _, one := range f.List {
				got = append(got, one.Class)
			}
			if f.Older.ID == 0 {
				break
			}
			s.After = f.Older.Position()
		}
		if !slices.Equal(got, want) {
			t.Errorf("%s: got %v, want %v", name, got, want)
		}
	}
}

func TestByMessage(t *testing.T) {
	i, _ := setUp(t)
	e := failure(1, "one")
	e.Errors = append(e.Errors, event.Error{Class: "Second", Message: "two"})
	process(t, i, e, failure(2, "another message"))
	list, err := i.ByMessage(t.Context(), e.ID)
	if err != nil || len(list) != 2 || list[0].Errors[0].Message != "one" || list[1].Errors[0].Message != "two" {
		t.Errorf("got %+v %v", list, err)
	}
	if list, err := i.ByMessage(t.Context(), "none"); err != nil || len(list) != 0 {
		t.Errorf("got %+v %v", list, err)
	}
}
