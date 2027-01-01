package issue

import (
	"fmt"
	"strings"
	"testing"
	"time"

	"lensd/internal/db"
)

func TestTheMostFrequentSinceATime(t *testing.T) {
	i, store := setUp(t)
	happens := func(class string, from, times int64) {
		for n := range times {
			process(t, i, failure(from+n, class))
		}
	}
	happens("old", 1, 10)    // not since then
	happens("steady", 1, 10) // and 20 since
	happens("steady", 2000, 20)
	happens("flood", 1, 10) // and 70 since, of which 50 are kept
	happens("flood", 3000, 70)
	happens("slow flood", 1, 1) // the same, over a longer time
	for n := range int64(60) {
		process(t, i, failure(2000+30*n, "slow flood"))
	}
	happens("new", 2000, 80) // of which 50 are kept too
	if err := i.Resolve(t.Context(), 2, time.UnixMilli(start+9000)); err != nil {
		t.Fatal(err)
	}
	often, err := i.MostSince(t.Context(), time.UnixMilli(start+1000), 4)
	if err != nil {
		t.Fatal(err)
	}
	var got []string
	for _, o := range often {
		got = append(got, fmt.Sprintf("%s %d %v", o.Issue.Message, o.Times, o.AtLeast))
	}
	if want := "new 80 false, flood 50 true, slow flood 50 true, steady 20 false"; strings.Join(got, ", ") != want {
		t.Errorf("got  %s\nwant %s", strings.Join(got, ", "), want)
	}
	if n, err := i.CountOpen(t.Context()); err != nil || n != 4 {
		t.Errorf("%d open, %v", n, err)
	}
	if plan, err := db.QueryPlan(t.Context(), store, strings.NewReplacer("?1", "?", "?2", "?").Replace(selectOften)); err != nil || strings.Contains(plan, "SCAN events") || strings.Contains(plan, "SCAN issues") {
		t.Errorf("%s %v", plan, err)
	}
}
