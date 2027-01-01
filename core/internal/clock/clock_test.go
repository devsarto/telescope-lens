package clock

import (
	"testing"
	"time"
)

func TestTheHourIsOneOfItsZone(t *testing.T) {
	for _, test := range []struct{ zone, now, last, next string }{
		{"Pacific/Auckland", "2027-01-05T20:30:00Z", "2027-01-05T20:00:00Z", "2027-01-06T20:00:00Z"}, // it is the 6th there
		{"Pacific/Auckland", "2027-01-05T19:30:00Z", "2027-01-04T20:00:00Z", "2027-01-05T20:00:00Z"},
		{"America/Los_Angeles", "2027-01-05T02:00:00Z", "2027-01-04T17:00:00Z", "2027-01-05T17:00:00Z"}, // it is the 4th there
		{"Europe/Berlin", "2027-07-05T07:00:00Z", "2027-07-05T07:00:00Z", "2027-07-06T07:00:00Z"},       // in summer
		{"Europe/Berlin", "2027-03-28T06:59:59Z", "2027-03-27T08:00:00Z", "2027-03-28T07:00:00Z"},
	} {
		now, err := time.Parse(time.RFC3339, test.now)
		if err != nil {
			t.Fatal(err)
		}
		last, err := Last("09:00", test.zone, now)
		if got := last.UTC().Format(time.RFC3339); err != nil || got != test.last {
			t.Errorf("the last one in %s at %s: got %s %v, want %s", test.zone, test.now, got, err, test.last)
		}
		next, err := Next("09:00", test.zone, now)
		if got := next.UTC().Format(time.RFC3339); err != nil || got != test.next {
			t.Errorf("the next one in %s at %s: got %s %v, want %s", test.zone, test.now, got, err, test.next)
		}
	}
	for _, wrong := range [][2]string{{"25:00", "UTC"}, {"09:00", "Nowhere/Else"}, {"", "UTC"}} {
		if _, err := Last(wrong[0], wrong[1], time.Now()); err == nil {
			t.Errorf("%v was taken", wrong)
		}
	}
}

// Ten minutes by ten minutes through the nights in which the clock changes: the hour between 2 and 3 is there twice, or not at all.
func TestOnceEachDay(t *testing.T) {
	for _, test := range []struct{ zone, from string }{
		{"Europe/Berlin", "2027-03-26T12:00:00Z"}, {"Europe/Berlin", "2027-10-29T12:00:00Z"},
		{"America/New_York", "2027-03-12T12:00:00Z"}, {"America/New_York", "2027-11-05T12:00:00Z"},
	} {
		for _, hour := range []string{"00:00", "01:30", "02:00", "02:30", "03:00", "23:59"} {
			now, err := time.Parse(time.RFC3339, test.from)
			if err != nil {
				t.Fatal(err)
			}
			before, err := Last(hour, test.zone, now)
			if err != nil {
				t.Fatal(err)
			}
			times := 0
			for range 4 * 24 * 6 {
				next, _ := Next(hour, test.zone, now)
				now = now.Add(10 * time.Minute)
				last, _ := Last(hour, test.zone, now)
				if last.Before(before) {
					t.Errorf("%s in %s: it went back from %v to %v", hour, test.zone, before, last)
				}
				if !last.Equal(before) {
					times++
					if !last.Equal(next) {
						t.Errorf("%s in %s: %v came, and %v was said to be next", hour, test.zone, last, next)
					}
				}
				before = last
			}
			if times != 4 {
				t.Errorf("%s in %s came %d times in 4 days", hour, test.zone, times)
			}
		}
	}
}
