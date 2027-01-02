package backup

import (
	"context"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"slices"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"lensd/internal/s3/s3test"
)

func moment(t *testing.T, text string) time.Time {
	t.Helper()
	at, err := time.Parse("2006-01-02 15:04", text)
	if err != nil {
		t.Fatal(err)
	}
	return at
}

// nightly is a Backups whose clock the test sets, with a storage and a plan.
func nightly(t *testing.T, plan Plan) *test {
	t.Helper()
	x := setUpEmpty(t)
	x.at("2027-01-04 12:00")
	x.set()
	x.plan(plan)
	return x
}

func (x *test) at(text string) {
	x.Helper()
	at := moment(x.T, text)
	x.moment.Store(&at)
}

func (x *test) plan(plan Plan) {
	x.Helper()
	if err := x.SetPlan(x.Context(), plan); err != nil {
		x.Fatal(err)
	}
}

// night lets lensd look at this time, and returns how many copies that made.
func (x *test) night(text string) int {
	x.Helper()
	x.at(text)
	before := x.server.Files()
	if err := x.step(x.Context()); err != nil {
		x.Fatal(err)
	}
	made := 0
	for _, name := range x.server.Files() {
		if !slices.Contains(before, name) {
			made++
		}
	}
	return made
}

func (x *test) state() State {
	x.Helper()
	s, err := x.Look(x.Context(), x.store, x.clock())
	if err != nil {
		x.Fatal(err)
	}
	return s
}

func (x *test) refuse(status int, code string, which func(r *http.Request) bool) {
	x.server.SetBefore(func(w http.ResponseWriter, r *http.Request) bool {
		if !which(r) {
			return false
		}
		_, _ = io.Copy(io.Discard, r.Body)
		s3test.Refuse(w, status, code)
		return true
	})
}

var at4 = Plan{At: "04:00", Zone: "UTC", Keep: 3}

func TestACopyEachNight(t *testing.T) {
	t.Parallel()
	x := nightly(t, at4)
	for _, step := range []struct {
		at   string
		made int
	}{
		{"2027-01-04 12:01", 0}, // the hour of today was before the plan
		{"2027-01-05 03:59", 0}, {"2027-01-05 04:00", 1}, {"2027-01-05 04:01", 0}, {"2027-01-06 03:59", 0},
		{"2027-01-06 09:30", 1}, {"2027-01-06 09:31", 0}, // lensd was off at 4
		{"2027-01-12 08:00", 1}, {"2027-01-12 08:01", 0}, {"2027-01-13 03:59", 0}, {"2027-01-13 04:00", 1}, // for days
	} {
		if got := x.night(step.at); got != step.made {
			t.Errorf("%s: %d were made, want %d", step.at, got, step.made)
		}
	}
	if n := len(x.server.Files()); n != 3 {
		t.Errorf("%d copies are there, want 3: %v", n, x.server.Files())
	}
	if s := x.state(); s.Good.Time.UTC() != moment(t, "2027-01-13 04:00") || s.Deleted != 1 || s.Next.UTC() != moment(t, "2027-01-14 04:00") || len(s.Copies) != 3 || s.Good.Size == 0 {
		t.Errorf("the page has %+v", s)
	}

	// One that somebody made after the hour is the one of that night, and one from before is not.
	x.at("2027-01-14 03:58")
	x.now()
	if n := x.night("2027-01-14 04:02"); n != 1 {
		t.Errorf("%d were made after one from before the hour", n)
	}
	x.at("2027-01-15 04:00")
	x.now()
	if n := x.night("2027-01-15 04:02"); n != 0 {
		t.Errorf("%d were made after that of a person", n)
	}
	// Another hour: the night that has none yet does not lose its copy, and one that has gets no second one.
	x.at("2027-01-16 01:00")
	x.plan(Plan{At: "00:30", Zone: "UTC", Keep: 3})
	if x.night("2027-01-16 01:01") != 1 || x.night("2027-01-16 04:30") != 0 || x.night("2027-01-17 00:30") != 1 {
		t.Error("with an earlier hour it is not one each night")
	}
	x.at("2027-01-17 12:00")
	x.plan(Plan{At: "11:00", Zone: "UTC", Keep: 3})
	if x.night("2027-01-17 12:01") != 0 || x.night("2027-01-18 11:00") != 1 {
		t.Error("the new hour does not count from its next time on")
	}
	x.plan(Plan{Keep: 3})
	if n := x.night("2027-01-19 12:00"); n != 0 || !x.state().Next.IsZero() {
		t.Errorf("%d were made without an hour", n)
	}
	x.Ask()
	if n := x.night("2027-01-19 12:01"); n != 1 {
		t.Errorf("%d were made when somebody asked", n)
	}
}

// lensd starts at many minutes around the hour and looks each minute, in nights that have the hour twice or not at all.
func TestOneCopyForEachHour(t *testing.T) {
	for _, test := range []struct{ from, at string }{
		{"2027-01-05 02:30", "04:00"}, {"2027-03-28 00:30", "02:30"}, {"2027-10-31 00:00", "02:30"}, {"2027-10-31 00:00", "03:00"},
	} {
		plan := Plan{At: test.at, Zone: "Europe/Berlin", Keep: 3, Since: 1}
		for late := 0; late < 200; late += 7 {
			now := moment(t, test.from).Add(time.Duration(late) * time.Minute)
			h := history{Good: moment(t, test.from).Add(-20 * time.Hour).UnixMilli()} // it was made the night before
			made := 0
			for end := moment(t, test.from).Add(6 * time.Hour); now.Before(end); now = now.Add(time.Minute) {
				at, _, err := plan.due(h, now)
				if err != nil {
					t.Fatal(err)
				}
				if !at.After(now) {
					made++
					h = history{Good: now.UnixMilli()}
				}
			}
			if made != 1 {
				t.Errorf("%s, started %d minutes later: %d copies", test.from, late, made)
			}
		}
	}
}

// A storage that is dead all night and the next day.
func TestTriesInOneNight(t *testing.T) {
	t.Parallel()
	x := nightly(t, at4)
	log := &strings.Builder{}
	x.Log = slog.New(slog.NewTextHandler(log, nil))
	var tries atomic.Int64
	x.refuse(503, "SlowDown", func(r *http.Request) bool {
		if r.URL.Query().Get("list-type") == "2" && len(r.URL.Query().Get("prefix")) == len("lens/"+nameBegin) {
			tries.Add(1)
		}
		return true
	})
	var times []string
	for now := moment(t, "2027-01-05 03:30"); now.Before(moment(t, "2027-01-06 03:30")); now = now.Add(10 * time.Minute) {
		before := tries.Load()
		x.night(now.Format("2006-01-02 15:04"))
		if tries.Load() != before {
			times = append(times, now.Format("15:04"))
		}
	}
	if fmt.Sprint(times) != "[04:00 04:10 04:40 05:40 07:40]" {
		t.Errorf("it was tried at %v", times)
	}
	if n := strings.Count(log.String(), "trying again"); n != 4 || strings.Count(log.String(), "level=ERROR") != 1 || strings.Contains(log.String(), s3test.Secret) {
		t.Errorf("the log has\n%s", log)
	}
	s := x.state()
	if s.Good.Name != "" || !strings.Contains(s.Reason, "503") || s.Failed.UTC() != moment(t, "2027-01-05 07:40") || s.Next.UTC() != moment(t, "2027-01-06 04:00") {
		t.Errorf("the page has %+v", s)
	}
	x.server.SetBefore(nil)
	if n := x.night("2027-01-06 04:00"); n != 1 {
		t.Errorf("%d were made in the next night", n)
	}
	if s := x.state(); !s.Failed.IsZero() || s.Reason != "" || s.Good.Name == "" {
		t.Errorf("afterwards the page has %+v", s)
	}
}

// It is tried again after a restart too, and not at once: the copy can be why lensd was killed.
func TestATryThatKilledLensd(t *testing.T) {
	t.Parallel()
	x := nightly(t, at4)
	x.at("2027-01-05 04:00")
	if err := x.noteTry(t.Context(), moment(t, "2027-01-05 04:00"), 1, x.clock()); err != nil { // as step does before it begins
		t.Fatal(err)
	}
	if s := x.state(); s.Cut.UTC() != moment(t, "2027-01-05 04:00") || s.Next.UTC() != moment(t, "2027-01-05 04:10") {
		t.Errorf("the page has %+v", s)
	}
	if x.night("2027-01-05 04:01") != 0 || x.night("2027-01-05 04:10") != 1 {
		t.Error("it is not tried again after 10 minutes")
	}
}

func TestStoppingIsNoFailure(t *testing.T) {
	t.Parallel()
	x := nightly(t, at4)
	ctx, stop := context.WithCancel(t.Context())
	defer stop()
	x.server.SetBefore(func(_ http.ResponseWriter, r *http.Request) bool {
		if r.Method == "PUT" {
			stop()
			_, _ = io.Copy(io.Discard, r.Body)
			s3test.Cut()
		}
		return false
	})
	x.at("2027-01-05 04:00")
	if err := x.step(ctx); err != nil {
		t.Fatal(err)
	}
	x.server.SetBefore(nil)
	if s := x.state(); !s.Failed.IsZero() || s.Tries != 0 || !s.Cut.IsZero() {
		t.Errorf("the page has %+v", s)
	}
	if n := x.night("2027-01-05 04:01"); n != 1 || len(x.server.Files()) != 1 || x.server.Unfinished() != 0 {
		t.Errorf("%d were made after the start, and there is %v", n, x.server.Files())
	}
}

// A command makes one at the same time: that is no failure, and the night waits for it.
func TestTheNightWaitsForACommand(t *testing.T) {
	t.Parallel()
	x := nightly(t, at4)
	unlock, err := x.lock()
	if err != nil {
		t.Fatal(err)
	}
	x.Ask()
	if n := x.night("2027-01-05 04:00"); n != 0 {
		t.Errorf("%d were made", n)
	}
	if s := x.state(); s.Busy.IsZero() || !s.Failed.IsZero() || s.Tries != 0 || !s.Making.IsZero() {
		t.Errorf("the page has %+v", s)
	}
	unlock()
	if n := x.night("2027-01-05 04:01"); n != 1 || !x.state().Busy.IsZero() {
		t.Errorf("%d were made afterwards", n)
	}
}

// Whatever the clock says for some nights, a right one makes a copy each night again, and some good ones always stay.
func TestWrongClocks(t *testing.T) {
	t.Parallel()
	for name, wrong := range map[string]string{"years ahead": "2040-06-01", "years back": "2001-06-01", "a day ahead": "2027-01-09", "a day back": "2027-01-07"} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			x := nightly(t, at4)
			for day := 5; day <= 8; day++ {
				x.night(fmt.Sprintf("2027-01-%02d 04:00", day))
			}
			right := x.server.Files()
			if len(right) != 3 {
				t.Fatalf("there is %v", right)
			}
			if n := x.night(wrong + " 05:00"); n != 1 && name != "a day back" {
				t.Errorf("%d were made with the wrong clock", n)
			}
			stay := 0
			for _, file := range x.server.Files() {
				if slices.Contains(right, file) {
					stay++
				}
			}
			if stay < 2 {
				t.Errorf("only %d of the copies from before are left", stay)
			}
			if x.night(wrong+" 05:01") != 0 {
				t.Error("it goes on making copies with the wrong clock")
			}
			made := 0
			for day := 9; day <= 14; day++ {
				made += x.night(fmt.Sprintf("2027-01-%02d 04:00", day))
				made += x.night(fmt.Sprintf("2027-01-%02d 04:01", day))
				if x.state().Good.Name != "" && x.server.File("lens/"+x.state().Good.Name) == nil {
					t.Fatalf("on day %d the last good copy is gone", day)
				}
			}
			if made < 5 || made > 6 {
				t.Errorf("%d copies were made in the 6 nights after that", made)
			}
			newest := fmt.Sprintf("lensd-202701%02d", 14)
			if !slices.ContainsFunc(x.server.Files(), func(f string) bool { return strings.Contains(f, newest) }) {
				t.Errorf("that of the last night is not there: %v", x.server.Files())
			}
			ahead := slices.ContainsFunc(x.server.Files(), func(f string) bool { return strings.Contains(f, "lensd-2040") })
			if ahead != (name == "years ahead") {
				t.Errorf("one from the future is there: %v", ahead)
			}
			if got := len(x.server.Files()); got > 4 {
				t.Errorf("there are %d: %v", got, x.server.Files())
			}
		})
	}
	// The plan itself was made with a wrong clock.
	x := nightly(t, at4)
	x.at("2040-01-01 12:00")
	x.plan(at4)
	if x.night("2027-01-05 05:00") != 1 || x.night("2027-01-05 05:01") != 0 || x.night("2027-01-06 04:00") != 1 {
		t.Error("with a plan from the future it is not one each night")
	}
}

// The storage needs for ever, and everything about it is on the page at once.
func TestThePageDoesNotWait(t *testing.T) {
	t.Parallel()
	x := nightly(t, Plan{At: "04:00", Zone: "UTC", Keep: 3})
	began, goOn := make(chan bool, 10), make(chan bool)
	x.server.SetBefore(func(_ http.ResponseWriter, r *http.Request) bool {
		select {
		case <-goOn:
		case began <- true:
			<-goOn
		}
		return false
	})
	x.at("2027-01-05 03:00")
	ctx, stop := context.WithCancel(t.Context())
	ended := make(chan bool)
	go func() { x.Backups.Run(ctx); close(ended) }()
	<-began // it reads the list
	if s := x.state(); !s.Read.IsZero() || !s.Making.IsZero() {
		t.Errorf("the page has %+v", s)
	}
	x.Ask()
	<-began // and makes a copy
	if s := x.state(); s.Making.IsZero() {
		t.Error("the page does not say that one is being made")
	}
	x.Ask() // somebody is impatient
	close(goOn)
	for s := x.state(); s.Good.Name == "" || !s.Making.IsZero() || len(s.Copies) == 0; s = x.state() { // the list comes last
		time.Sleep(time.Millisecond)
	}
	x.at("2027-01-05 03:01")
	if n := x.night("2027-01-05 03:02"); n != 0 {
		t.Error("the second click made a second one")
	}
	if s := x.state(); len(s.Copies) != 1 || s.Copies[0].Name != s.Good.Name {
		t.Errorf("the page has %+v", s)
	}
	stop()
	<-ended
}

// What the page has at each request, also at those after a copy is ready, when old ones are deleted.
func TestACopyIsNotReadyAndStillBeingMade(t *testing.T) {
	t.Parallel()
	x := nightly(t, Plan{At: "04:00", Zone: "UTC", Keep: 1})
	before, requests := "", 0
	look := func() (s State) {
		if s = x.state(); !s.Making.IsZero() && (s.Good.Name != before || !s.Failed.IsZero()) || !s.Cut.IsZero() {
			t.Errorf("the page has %+v", s)
		}
		return s
	}
	x.server.SetBefore(func(http.ResponseWriter, *http.Request) bool {
		if look().Making.IsZero() {
			requests++ // they come one after the other
		}
		return false
	})
	for _, day := range []string{"05", "06", "07"} {
		x.at("2027-01-" + day + " 04:00")
		stop, ended := make(chan bool), make(chan bool)
		go func() { // and at all times between them
			defer close(ended)
			for {
				select {
				case <-stop:
					return
				default:
					look()
				}
			}
		}()
		err := x.step(t.Context())
		close(stop)
		<-ended
		if err != nil {
			t.Fatal(err)
		}
		before = look().Good.Name
	}
	if requests == 0 {
		t.Error("nothing was asked of the storage after a copy was ready")
	}
	x.refuse(503, "SlowDown", func(*http.Request) bool { look(); return true })
	x.night("2027-01-08 04:00")
	if s := look(); s.Failed.IsZero() {
		t.Errorf("the page has %+v", s)
	}
}

func TestPlansThatAreWrong(t *testing.T) {
	x := nightly(t, at4)
	for _, plan := range []Plan{{At: "04:00", Zone: "UTC"}, {At: "04:00", Zone: "UTC", Keep: -1}, {At: "04:00", Zone: "UTC", Keep: mostKeep + 1}, {At: "24:00", Zone: "UTC", Keep: 1},
		{At: "04:00", Keep: 1}, {At: "04:00", Zone: "Local", Keep: 1}, {At: "04:00", Zone: "../etc", Keep: 1}} {
		if err := x.SetPlan(t.Context(), plan); err == nil {
			t.Errorf("%+v was taken", plan)
		}
	}
	if got := x.state().Plan; got.At != "04:00" || got.Keep != 3 {
		t.Errorf("the plan is %+v", got)
	}
	if zone := zoneHere(); (Plan{At: defaultAt, Zone: zone, Keep: defaultKeep}).Check() != nil {
		t.Errorf("the plan at first has the zone %q", zone)
	}
}
