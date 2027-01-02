package issue

import (
	"fmt"
	"strings"
	"testing"
	"time"
)

// What is stored after the last look counts, whenever it happened, and also what is not kept.
func TestChangeSince(t *testing.T) {
	i, store := setUp(t)
	happens := func(class string, from, times int64) {
		for n := range times {
			process(t, i, failure(from+n, class))
		}
	}
	changes := func(before map[int64]int64, want string) map[int64]int64 {
		t.Helper()
		c, err := ChangeSince(t.Context(), store, before, 3)
		if err != nil {
			t.Fatal(err)
		}
		got := []string{fmt.Sprintf("%d new, %d open", c.New, c.Open)}
		for _, o := range c.Most {
			got = append(got, fmt.Sprintf("%s %d", o.Issue.Message, o.Times))
		}
		if strings.Join(got, ", ") != want {
			t.Errorf("got  %s\nwant %s", strings.Join(got, ", "), want)
		}
		return c.Counts
	}
	changes(nil, "0 new, 0 open")
	happens("quiet", 5000, 10)
	happens("steady", 5000, 1)
	before := changes(nil, "2 new, 2 open, quiet 10, steady 1")
	changes(before, "0 new, 2 open")

	happens("steady", 100, 20) // all of these happened before the last look
	happens("flood", 1000, 80) // 50 are kept
	happens("late", 1, 1)
	happens("rare", 2, 2)
	if err := i.Resolve(t.Context(), 1, "", false, time.UnixMilli(start+9000)); err != nil {
		t.Fatal(err)
	}
	before = changes(before, "3 new, 4 open, flood 80, steady 20, rare 2")

	// The newest row is old by its time, so it is deleted first, and the next one gets its id.
	if _, err := store.Exec("DELETE FROM events WHERE id = (SELECT max(id) FROM events)"); err != nil {
		t.Fatal(err)
	}
	happens("late", 3, 1)
	changes(before, "0 new, 4 open, late 1")
}
