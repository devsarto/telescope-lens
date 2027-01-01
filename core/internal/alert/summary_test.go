package alert

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"testing"
	"testing/synctest"
	"time"
)

var daily = Rules{Summary: "09:00", Zone: "Europe/Berlin"}

// withNumbers answers as main does. It returns since when it was asked.
func (x *test) withNumbers() *[]string {
	var asked []string
	x.settings.Numbers = func(_ context.Context, since time.Time, most int) (Numbers, error) {
		asked = append(asked, since.Format("2 Jan 15:04"))
		return Numbers{Open: 12, Most: []Issue{{ID: 7, Class: "Often", Count: 50, AtLeast: true}}}, nil
	}
	return &asked
}

// summaries checks those that came since the last call, and that nothing else did.
func (x *test) summaries(want ...string) {
	x.Helper()
	var got []string
	for _, n := range x.service.got {
		if n.Summary == nil {
			got = append(got, fmt.Sprintf("%d issues", len(n.Issues)))
			continue
		}
		got = append(got, fmt.Sprintf("%s: %d %d %d", n.Summary.Since.Format("2 Jan 15:04"), n.Summary.New, n.Summary.CameBack, n.Summary.Open))
	}
	if fmt.Sprint(got) != fmt.Sprint(want) {
		x.Errorf("got %q, want %q", got, want)
	}
	x.service.got = nil
}

func (x *test) cameBack(id int64) {
	x.Helper()
	x.inTransaction(func(tx *sql.Tx) error {
		return x.Note(x.Context(), tx, []Issue{{ID: id, CameBack: true, Environment: "staging"}})
	})
}

func TestOneSummaryADay(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		x := setUp(t)
		asked := x.withNumbers()
		x.at("2027-01-04", "12:00")
		rules := daily
		rules.News, rules.Environments = NewOnly, []string{"production"}
		x.rule(rules)
		x.note(1, 3)
		x.cameBack(4) // it is not told of this, and it counts
		x.after(0)
		x.summaries("3 issues")
		x.at("2027-01-05", "08:59")
		x.summaries()
		x.workers = map[string]*worker{} // lensd starts again
		x.at("2027-01-05", "09:00")
		if n := x.service.got[0]; n.Link != "https://lens.test/issues" || n.Issues[0].Link != "https://lens.test/issues/7" || !n.Issues[0].AtLeast {
			t.Errorf("got %+v", n)
		}
		x.summaries("4 Jan 12:00: 3 1 12")
		x.at("2027-01-05", "12:00")
		x.cameBack(5)
		x.at("2027-01-06", "08:59")
		x.summaries()
		x.at("2027-01-06", "15:00") // lensd did not run at 9:00
		x.summaries("5 Jan 09:00: 0 1 12")
		x.at("2027-01-07", "09:00")
		x.summaries("6 Jan 15:00: 0 0 12")
		if fmt.Sprint(*asked) != "[4 Jan 12:00 5 Jan 09:00 6 Jan 15:00]" {
			t.Errorf("asked for the numbers since %v", *asked)
		}
		x.rule(Rules{})
		x.at("2027-01-08", "09:00")
		x.summaries()
		if row := x.row(keySummary); row != "" {
			t.Errorf("still counted: %s", row)
		}
	})
}

func TestASummaryWhenTheClockChanges(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		x := setUp(t)
		x.withNumbers()
		for _, clock := range []string{"09:00", "02:30"} { // there is no 2:30 on 28 March, and there are two on 31 October
			for _, first := range []time.Time{time.Date(2027, 3, 26, 12, 0, 0, 0, berlin), time.Date(2027, 10, 29, 12, 0, 0, 0, berlin)} {
				if clock == "02:30" {
					first = first.AddDate(1, 0, -2) // 26 March and 29 October 2028 are the Sundays
				}
				time.Sleep(time.Until(first))
				x.rule(Rules{Summary: clock, Zone: "Europe/Berlin"})
				for time.Since(first) < 72*time.Hour {
					time.Sleep(10 * time.Minute)
					x.now = time.Now()
					x.after(0)
				}
				if n := len(x.service.got); n != 3 {
					t.Errorf("%s, from %v: %d summaries in 3 days", clock, first, n)
				}
				x.service.got = nil
				x.rule(Rules{})
			}
		}
	})
}

func TestASummaryWaitsForQuietHoursAndNews(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		x := setUp(t)
		x.withNumbers()
		x.at("2027-01-04", "12:00")
		rules := night
		rules.Summary = "07:00"
		x.rule(rules)
		x.at("2027-01-04", "23:00")
		x.note(1, 2)
		x.at("2027-01-05", "07:00")
		x.summaries()
		x.at("2027-01-05", "08:00")
		x.at("2027-01-05", "08:01")
		x.summaries("2 issues", "4 Jan 12:00: 2 0 12")
	})
}

// Its numbers come later, and news goes on.
func TestASummaryThatCannotBeSent(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		x := setUp(t)
		x.withNumbers()
		x.at("2027-01-04", "12:00")
		x.rule(daily)
		x.note(1, 2)
		x.after(0)
		x.summaries("2 issues")
		x.service.answer = func(n Notice) error {
			if n.Summary != nil {
				return ErrRefused
			}
			return nil
		}
		x.at("2027-01-05", "09:00")
		for range maxRefusals + 3 {
			x.now = x.now.Add(time.Hour)
			x.after(0)
		}
		if n := len(x.service.got); n != maxRefusals {
			t.Errorf("tried %d times", n)
		}
		x.service.got = nil
		x.note(3, 3)
		x.after(time.Hour)
		x.summaries("1 issues")
		x.service.answer = func(n Notice) error {
			x.note(4, 5) // while it is sent
			return nil
		}
		x.at("2027-01-06", "09:00")
		x.service.answer = nil
		x.summaries("4 Jan 12:00: 3 0 12")
		x.at("2027-01-06", "09:01")
		x.summaries("2 issues")

		x.settings.Numbers = func(context.Context, time.Time, int) (Numbers, error) { return Numbers{}, errors.New("slow disk") }
		x.at("2027-01-07", "09:00")
		x.note(6, 6)
		x.at("2027-01-07", "09:01")
		x.summaries("1 issues")
		x.withNumbers()
		x.at("2027-01-07", "09:02")
		x.summaries("6 Jan 09:00: 3 0 12")
	})
}

// It is sent once, also when the database takes nothing for a while.
func TestASummaryIsNotSentAgain(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		x := setUp(t)
		x.withNumbers()
		x.at("2027-01-04", "12:00")
		x.rule(daily)
		if _, err := x.db.Exec("CREATE TRIGGER stuck BEFORE UPDATE ON state BEGIN SELECT raise(ABORT, 'stuck'); END"); err != nil {
			t.Fatal(err)
		}
		for _, clock := range []string{"09:00", "09:01", "09:02"} {
			x.at("2027-01-05", clock)
		}
		if _, err := x.db.Exec("DROP TRIGGER stuck"); err != nil {
			t.Fatal(err)
		}
		x.at("2027-01-05", "09:03")
		x.at("2027-01-05", "09:04")
		x.summaries("4 Jan 12:00: 0 0 12")
	})
}

// A damaged row must not keep an error from being stored, and the next day is right again.
func TestADamagedTally(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		x := setUp(t)
		x.withNumbers()
		x.at("2027-01-04", "12:00")
		x.rule(daily)
		for _, row := range []any{"{", 7, []byte{0xff}, "{}", "null", "[]"} {
			if _, err := x.db.Exec("UPDATE state SET value = ? WHERE key = ?", row, keySummary+x.id); err != nil {
				t.Fatal(err)
			}
			x.note(1, 1)
			x.now = x.now.Add(time.Minute)
			x.after(0)
			x.now = x.now.Add(time.Minute)
			x.after(0)
		}
		x.service.got = nil
		x.note(2, 2)
		x.at("2027-01-05", "08:00")
		x.service.got = nil
		x.at("2027-01-05", "09:00")
		if got := x.service.got; len(got) != 1 || got[0].Summary == nil || got[0].Summary.New != 1 {
			t.Errorf("got %+v", got)
		}
	})
}

// Saving the same rules again must not put the summary off, or forget its numbers.
func TestNewRulesKeepTheNumbers(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		x := setUp(t)
		x.withNumbers()
		x.at("2027-01-04", "12:00")
		x.rule(daily)
		x.note(1, 1)
		x.at("2027-01-05", "08:00")
		x.service.got = nil
		rules := daily
		rules.News = BackOnly
		x.rule(rules)
		x.at("2027-01-05", "09:00")
		x.summaries("4 Jan 12:00: 1 0 12")
		rules.Summary = "10:00"
		x.rule(rules)
		x.at("2027-01-05", "09:30")
		x.summaries()
		x.at("2027-01-05", "10:00")
		x.summaries("5 Jan 09:00: 0 0 12")
		x.remove(x.id)
		if row := x.row(keySummary); row != "" {
			t.Errorf("after it was removed: %s", row)
		}
	})
}

// Somebody saves something else while today's waits for the end of the quiet hours.
func TestSavingDoesNotPutASummaryOff(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		x := setUp(t)
		x.withNumbers()
		x.at("2027-01-04", "12:00")
		rules := night
		rules.Summary = "07:00"
		x.rule(rules)
		x.at("2027-01-05", "07:30")
		rules.News = NewOnly
		x.rule(rules)
		x.at("2027-01-05", "08:00")
		x.summaries("4 Jan 12:00: 0 0 12")
	})
}

func TestTheHourIsOneOfItsZone(t *testing.T) {
	for _, test := range []struct{ zone, now, want string }{
		{"Pacific/Auckland", "2027-01-05T20:30:00Z", "2027-01-05T20:00:00Z"}, // it is the 6th there
		{"Pacific/Auckland", "2027-01-05T19:30:00Z", "2027-01-04T20:00:00Z"},
		{"America/Los_Angeles", "2027-01-05T02:00:00Z", "2027-01-04T17:00:00Z"}, // it is the 4th there
		{"Europe/Berlin", "2027-07-05T07:00:00Z", "2027-07-05T07:00:00Z"},       // in summer
		{"Europe/Berlin", "2027-03-28T06:59:59Z", "2027-03-27T08:00:00Z"},
	} {
		now, err := time.Parse(time.RFC3339, test.now)
		if err != nil {
			t.Fatal(err)
		}
		last, err := Rules{Summary: "09:00", Zone: test.zone}.lastSummary(now)
		if got := last.UTC().Format(time.RFC3339); err != nil || got != test.want {
			t.Errorf("%s at %s: got %s %v, want %s", test.zone, test.now, got, err, test.want)
		}
	}
}
