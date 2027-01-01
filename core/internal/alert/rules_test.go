package alert

import (
	"database/sql"
	"errors"
	"fmt"
	"os"
	"strings"
	"testing"
	"testing/synctest"
	"time"

	"lensd/internal/db"
)

func (x *test) rule(rules Rules) {
	x.Helper()
	if err := x.SetRules(x.Context(), x.id, rules); err != nil {
		x.Fatal(err)
	}
}

// at is for a test with a made-up clock: it is a day in 2027 then, and lensd looks for what to send.
func (x *test) at(day, clock string) {
	x.Helper()
	to, err := time.ParseInLocation("2006-01-02 15:04", day+" "+clock, berlin)
	if err != nil {
		x.Fatal(err)
	}
	time.Sleep(time.Until(to))
	x.now = time.Now()
	x.after(0)
}

var (
	berlin, _ = time.LoadLocation("Europe/Berlin")
	night     = Rules{Quiet: QuietHours{From: "22:00", To: "08:00"}, Zone: "Europe/Berlin"}
)

func TestWhatAConnectionHearsOf(t *testing.T) {
	for _, test := range []struct {
		rules Rules
		want  string // ids
	}{
		{Rules{}, "[1 2 3 4 5 6]"},
		{Rules{News: NewOnly}, "[1 3 5 6]"},
		{Rules{News: BackOnly}, "[2 4]"},
		{Rules{Environments: []string{"Production", "qa"}}, "[1 2 5 6]"}, // 5 does not say where it was
		{Rules{News: NewOnly, Environments: []string{"staging"}}, "[3 5 6]"},
		{Rules{Environments: []string{"elsewhere"}}, "[5]"},
	} {
		x := setUp(t)
		x.rule(test.rules)
		x.inTransaction(func(tx *sql.Tx) error {
			return x.Note(t.Context(), tx, []Issue{{ID: 1, Environment: "production"}, {ID: 2, Environment: "production", CameBack: true},
				{ID: 3, Environment: "staging"}, {ID: 4, Environment: "staging", CameBack: true}, {ID: 5},
				{ID: 6, Environment: "staging", AlsoIn: []Seen{{"production", "1.4"}}}})
		})
		x.after(0)
		var got []int64
		for _, n := range x.service.got {
			for _, issue := range n.Issues {
				got = append(got, issue.ID)
			}
		}
		if fmt.Sprint(got) != test.want {
			t.Errorf("%+v: told of %v, want %s", test.rules, got, test.want)
		}
	}
}

// A known issue in an environment that is new for it.
func TestAKnownIssueReachesAnEnvironment(t *testing.T) {
	from := func(before ...string) Issue { return Issue{ID: 1, Environment: "production", Before: before} }
	back := from("staging")
	back.CameBack = true
	unknown := from("staging")
	unknown.Environment = ""
	for _, test := range []struct {
		what  string
		rules Rules
		issue Issue
		want  string
	}{
		{"all environments", Rules{}, from("staging"), "nothing"},
		{"the chosen one", Rules{Environments: []string{"Production"}}, from("staging"), "reached production"},
		{"another one", Rules{Environments: []string{"qa"}}, from("staging"), "nothing"},
		{"it was told because of another chosen one", Rules{Environments: []string{"production", "QA"}}, from("staging", "qa"), "nothing"},
		{"it was told because nobody knew where it was", Rules{Environments: []string{"production"}}, from("staging", ""), "nothing"},
		{"nobody knows where it is now", Rules{Environments: []string{"production"}}, unknown, "reached "},
		{"new ones only", Rules{News: NewOnly, Environments: []string{"production"}}, from("staging"), "reached production"},
		{"those that came back only", Rules{News: BackOnly, Environments: []string{"production"}}, from("staging"), "nothing"},
		{"it came back elsewhere", Rules{Environments: []string{"production"}}, back, "reached production"},
		{"it came back elsewhere, new ones only", Rules{News: NewOnly, Environments: []string{"production"}}, back, "nothing"},
		{"it came back elsewhere, those only", Rules{News: BackOnly, Environments: []string{"production"}}, back, "reached production"},
		{"it came back elsewhere, all environments", Rules{}, back, "nothing"},
		{"it came back in another chosen one", Rules{Environments: []string{"production", "staging"}}, back, "nothing"},
	} {
		got := "nothing"
		if heard, ok := test.rules.heard(test.issue); ok {
			got = "told of " + heard.Environment
			if heard.Reached {
				got = "reached " + heard.Environment
			}
		}
		if got != test.want {
			t.Errorf("%s: got %q, want %q", test.what, got, test.want)
		}
	}
}

// The newest error can be from an environment that the connection did not choose. The release is of the one it names.
func TestANoticeNamesAChosenEnvironment(t *testing.T) {
	x := setUp(t)
	x.rule(Rules{Environments: []string{"production", "qa"}})
	all := x.add("all")
	x.inTransaction(func(tx *sql.Tx) error {
		return x.Note(t.Context(), tx, []Issue{
			{ID: 1, Environment: "staging", Release: "2", AlsoIn: []Seen{{"", "3"}, {"production", "1"}, {"qa", "0"}}},
			{ID: 2, Environment: "staging", Release: "2", AlsoIn: []Seen{{"", "3"}}},
			{ID: 3, Environment: "qa", Release: "2", AlsoIn: []Seen{{"production", "1"}}},
		})
	})
	x.after(0)
	for name, want := range map[string]string{"one": "production 1,  3, qa 2", "all": "staging 2, staging 2, qa 2"} {
		var got []string
		for _, issue := range x.services[name].got[0].Issues {
			got = append(got, issue.Environment+" "+issue.Release)
		}
		if strings.Join(got, ", ") != want {
			t.Errorf("%s (%s): got %q, want %q", name, all, strings.Join(got, ", "), want)
		}
	}
}

// Such as one from before there were rules, or after a newer lensd.
func TestWithoutRulesItHearsOfAll(t *testing.T) {
	for _, row := range []any{nil, `{"news":"some","changed":1}`, `{"quiet":{"from":"22:00"},"zone":"UTC"}`, `{"quiet":{"from":"22:00","to":"08:00"},"zone":"Moon/Crater"}`, "{", 7, []byte{0xff}} {
		x := setUp(t)
		if row != nil {
			if _, err := x.db.Exec("INSERT INTO state VALUES (?, ?)", keyRules+x.id, row); err != nil {
				t.Fatal(err)
			}
		}
		x.note(1, 2)
		x.after(0)
		x.sent("1 2+0")
		if c := x.connections()[0]; c.RulesLost != (row != nil) || !strings.Contains(c.Hears(), "at any time") {
			t.Errorf("%v: %v %s", row, c.RulesLost, c.Hears())
		}
	}
}

func TestQuietHoursOverMidnight(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		x := setUp(t)
		x.add("awake")
		x.rule(night)
		x.at("2027-01-04", "21:59")
		x.note(1, 1)
		x.after(0)
		x.sent("1 1+0")
		x.at("2027-01-04", "22:00")
		x.note(2, 2)
		x.at("2027-01-04", "23:59")
		x.note(3, 3)
		x.at("2027-01-05", "00:00")
		x.workers = map[string]*worker{} // lensd starts again
		x.at("2027-01-05", "03:00")
		x.note(4, 4)
		x.at("2027-01-05", "07:59")
		x.sent()
		if c, err := x.Connection(t.Context(), x.id); err != nil || c.Waiting != 3 || c.QuietUntil.Format("2 15:04") != "5 08:00" {
			t.Errorf("in the night: %+v %v", c, err)
		}
		x.at("2027-01-05", "08:00")
		x.sent("2 3+0")
		x.counts(0, 8, 0)
		x.sentTo(x.services["awake"], "1 1+0", "2 1+0", "3 1+0", "4 1+0")
		if c, err := x.Connection(t.Context(), x.id); err != nil || !c.QuietUntil.IsZero() {
			t.Errorf("in the morning: %+v %v", c, err)
		}
	})
}

// In Berlin the clock goes from 2:00 to 3:00 on 28 March 2027, and from 3:00 back to 2:00 on 31 October.
func TestQuietHoursWhenTheClockChanges(t *testing.T) {
	for _, test := range []struct{ from, to, now, end string }{
		{"22:00", "08:00", "2027-03-27T22:00:00+01:00", "2027-03-28T08:00:00+02:00"},
		{"22:00", "08:00", "2027-10-30T22:00:00+02:00", "2027-10-31T08:00:00+01:00"},
		{"22:00", "02:30", "2027-03-28T01:59:59+01:00", "2027-03-28T03:00:00+02:00"}, // there is no 2:30
		{"02:15", "02:45", "2027-03-28T01:59:59+01:00", ""},
		{"02:15", "02:45", "2027-03-28T03:00:00+02:00", ""},
		{"22:00", "02:30", "2027-10-31T01:00:00+02:00", "2027-10-31T02:30:00+02:00"}, // the first of two
		{"09:00", "17:00", "2027-03-28T16:59:59+02:00", "2027-03-28T17:00:00+02:00"},
		{"09:00", "17:00", "2027-03-28T17:00:00+02:00", ""},
		{"09:00", "17:00", "2027-03-28T08:59:59+02:00", ""},
	} {
		now, err := time.Parse(time.RFC3339, test.now)
		if err != nil {
			t.Fatal(err)
		}
		got := ""
		if end := (Rules{Quiet: QuietHours{test.from, test.to}, Zone: "Europe/Berlin"}).quietTime().end(now); !end.IsZero() {
			got = end.Format(time.RFC3339)
		}
		if got != test.end {
			t.Errorf("%s to %s, at %s: until %q, want %q", test.from, test.to, test.now, got, test.end)
		}
	}
}

func TestTheNightOfTheClockChange(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		x := setUp(t)
		x.rule(night)
		for n, days := range [][2]string{{"2027-03-27", "2027-03-28"}, {"2027-10-30", "2027-10-31"}} {
			x.at(days[0], "23:00")
			x.note(int64(2*n+1), int64(2*n+2))
			x.at(days[1], "07:59")
			x.sent()
			x.at(days[1], "08:00")
			x.sent(fmt.Sprintf("%d 2+0", 2*n+1))
		}
	})
}

// A day of trying is a day outside of the quiet hours.
func TestWaitingThroughQuietHoursGivesNothingUp(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		x := setUp(t)
		x.service.answer = func(Notice) error { return errors.New("down") }
		x.rule(night)
		x.at("2027-01-04", "22:30")
		x.note(1, 1)
		for day := 5; day < 7; day++ { // 14 hours of trying a day
			x.at(fmt.Sprintf("2027-01-%02d", day), "08:00")
			x.at(fmt.Sprintf("2027-01-%02d", day), "17:59")
			x.counts(1, 0, 0)
		}
		x.at("2027-01-06", "19:00")
		x.counts(0, 0, 1)
	})
}

// Whoever had quiet hours all week and ends them does not lose what waited.
func TestNewRulesGiveWhatWaitsAnotherDay(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		x := setUp(t)
		x.service.answer = func(Notice) error { return errors.New("down") }
		x.rule(Rules{Quiet: QuietHours{From: "00:00", To: "23:59"}, Zone: "Europe/Berlin"})
		x.at("2027-01-04", "12:00")
		x.note(1, 1)
		x.at("2027-01-08", "12:00")
		x.sent()
		x.rule(Rules{})
		x.after(0)
		x.at("2027-01-09", "11:00")
		x.sent("1 1+0", "1 1+0")
		x.counts(1, 0, 0)
		x.at("2027-01-09", "13:00")
		x.counts(0, 0, 1)
	})
}

// Each is sent, or counted for its connection.
func TestMoreThanFitInAQuietNight(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		x := setUp(t)
		x.rule(night)
		x.at("2027-01-04", "22:00")
		x.note(1, maxWaiting+7)
		x.at("2027-01-05", "08:00")
		x.sent(fmt.Sprintf("1 %d+%d", maxListed, maxWaiting-maxListed))
		x.counts(0, maxWaiting, 7)
		if c := x.connections()[0]; c.GivenUp != 7 {
			t.Errorf("%d given up", c.GivenUp)
		}
	})
}

// The rules can change while a service does not work, or while it is asked.
func TestNewRulesChangeNothingElse(t *testing.T) {
	x := setUp(t)
	x.settings.OnServer = true
	x.id = x.add("near")
	x.settings.OnServer = false
	x.service = x.services["near"]
	x.service.answer = func(Notice) error { return errors.New("closed") }
	x.note(1, 1)
	x.after(0)
	x.sent("1 1+0")
	before, result := x.row(keyConnection), x.result(x.id)
	x.rule(Rules{News: NewOnly})
	x.after(time.Second)
	x.sent() // it is not asked again sooner
	if x.row(keyConnection) != before || x.result(x.id) != result || result == "" {
		t.Errorf("changed from\n%s %s to\n%s %s", before, result, x.row(keyConnection), x.result(x.id))
	}
	x.service.answer = func(Notice) error { x.rule(Rules{News: BackOnly}); return nil }
	x.after(time.Hour)
	if c, err := x.Connection(t.Context(), x.id); err != nil || c.Worked.IsZero() || !c.Near || c.Waiting != 0 || c.Rules.News != BackOnly {
		t.Errorf("how it went while the rules changed is not kept: %+v %v", c, err)
	}
	if err := errors.Join(x.Change(t.Context(), x.id, "near", map[string]string{"place": "near"}), os.Remove(x.key.Path)); err != nil {
		t.Fatal(err)
	}
	if c, err := x.Connection(t.Context(), x.id); err != nil || c.Rules.News != BackOnly {
		t.Errorf("new settings changed the rules: %+v %v", c, err)
	}
	x.rule(Rules{}) // it needs no key
	x.remove(x.id)
	if row := x.row(keyRules); row != "" {
		t.Errorf("after it was removed: %s", row)
	}
	if err := x.SetRules(t.Context(), x.id, night); !errors.Is(err, ErrNoConnection) || x.row(keyRules) != "" {
		t.Errorf("rules for nothing: %v", err)
	}
}

func (x *test) row(key string) (row string) {
	x.Helper()
	if err := x.db.QueryRow("SELECT coalesce((SELECT value FROM state WHERE key = ?), '')", key+x.id).Scan(&row); err != nil {
		x.Fatal(err)
	}
	return row
}

func TestRulesThatAreRefused(t *testing.T) {
	x := setUp(t)
	quiet := func(from, to, zone string) Rules { return Rules{Quiet: QuietHours{from, to}, Zone: zone} }
	in := func(names ...string) Rules { return Rules{Environments: names} }
	for _, test := range []struct {
		rules Rules
		want  string
	}{
		{Rules{News: "some"}, "choose which"},
		{quiet("22:00", "", "UTC"), "need both"},
		{quiet("", "08:00", "UTC"), "need both"},
		{quiet("24:00", "08:00", "UTC"), "00:00 to 23:59"},
		{quiet("22:00", "8", "UTC"), "00:00 to 23:59"},
		{quiet("08:00", "8:00", "UTC"), "the same time"},
		{quiet("22:00", "08:00", ""), "choose the time zone"},
		{quiet("22:00", "08:00", "Local"), "not known"},
		{quiet("22:00", "08:00", "../UTC"), "not known"},
		{Rules{Summary: "9", Zone: "UTC"}, "daily summary must be"},
		{Rules{Summary: "09:00"}, "choose the time zone"},
		{in("a\u202eb"), "cannot be shown"},
		{in(strings.Repeat("é", 51)), "too long"},
		{in("https://chat.example"), "not an address"},
		{in("my secret of one"), "text of a secret"},
		{in(strings.Split("a b c d e f g h i j k l m n o p q r s t u", " ")...), "more than 20"},
	} {
		err := x.SetRules(t.Context(), x.id, test.rules)
		if _, ok := errors.AsType[*WrongError](err); !ok || !strings.Contains(err.Error(), test.want) || strings.Contains(err.Error(), "secret of") {
			t.Errorf("%+v: got %v", test.rules, err)
		}
	}
	if row := x.row(keyRules); row != "" {
		t.Errorf("stored %s", row)
	}
}

func TestTheSentence(t *testing.T) {
	x := setUp(t)
	for _, test := range []struct {
		rules Rules
		want  string
	}{
		{Rules{}, "It hears of new issues and of those that came back, at any time."},
		{Rules{News: NewOnly, Environments: []string{" production ", "", "Production", "qa"}},
			"It hears of new issues only, in the environment production or qa or an unknown one, at any time."},
		{Rules{News: BackOnly, Quiet: QuietHours{"9:00", "17:30"}, Zone: "Africa/Cairo"},
			"It hears of issues that came back only, but not from 09:00 to 17:30 (Africa/Cairo): what happens then comes as one message afterwards."},
		{Rules{News: NewOnly, Summary: "9:00", Zone: "UTC"}, "It hears of new issues only, at any time. A summary comes each day at 09:00 (UTC)."},
		{Rules{Quiet: QuietHours{"22:00", "8:00"}, Summary: "7:30", Zone: "UTC"}, "It hears of new issues and of those that came back, but not from 22:00 to 08:00 (UTC): " +
			"what happens then comes as one message afterwards. A summary comes each day at 08:00, when the quiet hours end."},
		{Rules{Quiet: QuietHours{"22:00", "8:00"}, Summary: "8:00", Zone: "UTC"}, "It hears of new issues and of those that came back, but not from 22:00 to 08:00 (UTC): " +
			"what happens then comes as one message afterwards. A summary comes each day at 08:00 (UTC)."},
		{Rules{Environments: []string{" "}, Zone: "UTC"}, "It hears of new issues and of those that came back, at any time."},
	} {
		x.rule(test.rules)
		if got := x.connections()[0].Hears(); got != test.want {
			t.Errorf("got  %s\nwant %s", got, test.want)
		}
	}
}

// CI runs this also where the system has no time zones.
func TestEveryZoneIsKnown(t *testing.T) {
	for _, name := range Zones() {
		if (Rules{Quiet: night.Quiet, Zone: name}).quietTime().zone == nil {
			t.Errorf("%s is not known", name)
		}
	}
	if n := len(Zones()); n < 400 {
		t.Errorf("only %d zones", n)
	}
}

func TestATestComesInQuietHours(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		x := setUp(t)
		x.rule(Rules{News: BackOnly, Environments: []string{"qa"}, Quiet: night.Quiet, Zone: night.Zone})
		for _, test := range []struct{ clock, want string }{{"12:00", "nothing is wrong"}, {"23:00", "nothing is wrong. Quiet hours are on until 08:00, and only a test comes now"}} {
			x.service.got = nil
			x.at("2027-01-04", test.clock)
			if err := x.Try(t.Context(), x.id); err != nil || len(x.service.got) != 1 || !strings.HasSuffix(x.service.got[0].Issues[0].Message, test.want) {
				t.Errorf("%s: got %v %+v", test.clock, err, x.service.got)
			}
		}
	})
}

// Some got it, so it is not sent again. The others are named, in the log too.
func TestANoticeThatNotEverybodyGot(t *testing.T) {
	x := setUp(t)
	missed := strings.Repeat("someone@example.com (550), ", 50)
	x.service.answer = func(Notice) error { return &PartlyError{errors.New("not taken for " + missed)} }
	x.note(1, 2)
	x.after(0)
	x.after(time.Hour)
	x.sent("1 2+0")
	x.counts(0, 2, 0)
	if c := x.connections()[0]; !c.Failed.IsZero() || c.Worked.IsZero() || c.Missed != "not taken for "+missed {
		t.Errorf("got %+v", c)
	}
	if !strings.Contains(x.logged.String(), "not taken for "+missed) {
		t.Errorf("logged %s", x.logged)
	}
	x.service.answer = nil
	if err := x.Try(t.Context(), x.id); err != nil || x.connections()[0].Missed != "" {
		t.Errorf("when all get it again: %v %+v", err, x.connections()[0])
	}
	x.service.answer = func(Notice) error { return &PartlyError{errors.New("not taken")} }
	if err := x.Try(t.Context(), x.id); err == nil || x.connections()[0].Missed != "not taken" {
		t.Errorf("a test: %v %+v", err, x.connections()[0])
	}
}

func TestTheRulesComeWithTheConnections(t *testing.T) {
	x := setUp(t)
	if plan, err := db.QueryPlan(t.Context(), x.db, selectConnections+inConnections); err != nil || strings.Contains(plan, "SCAN") {
		t.Errorf("%s %v", plan, err)
	}
}
