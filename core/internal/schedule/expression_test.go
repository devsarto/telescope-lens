package schedule

import (
	"testing"
	"time"

	"lensd/internal/event"
)

func TestLastDue(t *testing.T) {
	now := time.Date(2026, 12, 31, 12, 7, 30, 0, time.UTC) // a Thursday
	for _, test := range []struct{ expression, zone, want string }{
		{"* * * * *", "UTC", "2026-12-31 12:07"},
		{"*/5 * * * *", "UTC", "2026-12-31 12:05"},
		{"10 * * * *", "UTC", "2026-12-31 11:10"},
		{"3-59/15 * * * *", "UTC", "2026-12-31 12:03"},
		{"0 3 * * *", "UTC", "2026-12-31 03:00"},
		{"0 13 * * *", "UTC", "2026-12-30 13:00"},
		{"0 13 * * *", "Africa/Cairo", "2026-12-31 11:00"},
		{"0 1,13 * * *", "", "2026-12-31 01:00"},
		{"0 0 * * 0", "UTC", "2026-12-27 00:00"},
		{"0 0 * * 7", "UTC", "2026-12-27 00:00"},
		{"0 8 * * mon-wed", "UTC", "2026-12-30 08:00"},
		{"0 0 1 1-12/3 *", "UTC", "2026-10-01 00:00"},
		{"0 0 31 DEC ?", "UTC", "2026-12-31 00:00"},
		{"0 0 1 * 5", "UTC", "2026-12-25 00:00"},   // the first of a month, or a Friday
		{"0 0 */2 * 1", "UTC", "2026-12-21 00:00"}, // both, because one begins with a star
		{"30 2 29 3 *", "Europe/Berlin", ""},       // the clock went from 2 to 3 in that night
		{"0 0 30 2 *", "UTC", ""},                  // never
		{"0 0 L * *", "UTC", ""}, {"60 * * * *", "UTC", ""}, {"* * * *", "UTC", ""}, {"*/0 * * * *", "UTC", ""}, {"5-1 * * * *", "UTC", ""},
		{"", "", ""}, {"@daily", "UTC", ""}, {"* * * * *", "Nowhere/None", ""}, {"-1 * * * *", "UTC", ""}, {"1-999999999999 * * * *", "UTC", ""},
	} {
		got := ""
		if due, ok := lastDue(test.expression, test.zone, now); ok {
			got = due.UTC().Format("2006-01-02 15:04")
		}
		if got != test.want {
			t.Errorf("%q in %q: %q, want %q", test.expression, test.zone, got, test.want)
		}
	}
}

func TestMissed(t *testing.T) {
	s, process := setUp(t)
	process(run("daily", -9*time.Hour, event.OK), run("other", 0, event.OK), run("other", 15*time.Hour, event.OK)) // 03:00
	state := func(after time.Duration) string {
		for _, one := range tasks(t, s, noon.Add(after)) {
			if one.Name == "daily" {
				return one.Missed.UTC().Format("2 15:04")
			}
		}
		return "gone"
	}
	for after, want := range map[time.Duration]string{0: "1 00:00", 15*time.Hour + 4*time.Minute: "1 00:00", 15*time.Hour + 6*time.Minute: "1 03:00"} {
		if got := state(after); got != want {
			t.Errorf("after %s: %s, want %s", after, got, want)
		}
	}
	process(run("daily", 15*time.Hour, event.Skipped))
	if got := state(16 * time.Hour); got != "1 00:00" {
		t.Errorf("it was skipped, and missed %s", got)
	}
	// Nothing runs any more: then it stays. Others do: then it was taken out of the schedule.
	if got := state(9 * 24 * time.Hour); got != "9 03:00" {
		t.Errorf("the scheduler stopped: %s", got)
	}
	process(run("other", 9*24*time.Hour, event.OK))
	if got := state(9 * 24 * time.Hour); got != "gone" {
		t.Errorf("only others ran: %s", got)
	}
}
