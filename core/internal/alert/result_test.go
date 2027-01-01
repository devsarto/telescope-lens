package alert

import (
	"context"
	"errors"
	"fmt"
	"strings"
	"testing"
	"time"
)

// result is the row of a connection, or nothing.
func (x *test) result(id string) (row string) {
	x.Helper()
	if err := x.db.QueryRow("SELECT coalesce((SELECT value FROM state WHERE key = ?), '')", keyResult+id).Scan(&row); err != nil {
		x.Fatal(err)
	}
	return row
}

func (x *test) writes() (n int64) {
	x.Helper()
	if err := x.db.QueryRow("SELECT total_changes()").Scan(&n); err != nil {
		x.Fatal(err)
	}
	return n
}

func TestHowSendingWentIsKept(t *testing.T) {
	x := setUp(t)
	if c := x.connections()[0]; !c.Worked.IsZero() || !c.Failed.IsZero() || c.Waiting != 0 {
		t.Errorf("before anything was sent: %+v", c)
	}
	x.note(1, 1)
	x.after(0)
	worked := x.connections()[0]
	if time.Since(worked.Worked) > time.Minute || !worked.Failed.IsZero() {
		t.Errorf("after a success: %+v", worked)
	}

	x.service.answer = func(Notice) error { return fmt.Errorf("%w: the channel is gone", ErrRefused) }
	x.note(2, 3)
	x.after(time.Minute)
	failed := x.connections()[0]
	if time.Since(failed.Failed) > time.Minute || failed.Reason != "the channel is gone" || failed.Worked != worked.Worked || failed.Waiting != 2 {
		t.Errorf("after a failure: %+v", failed)
	}

	before, row := x.writes(), x.result(x.id)
	for range 3 {
		x.after(time.Hour)
	}
	if len(x.service.got) != 5 || x.writes() != before || x.result(x.id) != row {
		t.Errorf("%d tries, %d writes for the same failure", len(x.service.got), x.writes()-before)
	}

	x.service.answer = func(Notice) error { return errors.New("closed") }
	x.after(time.Hour)
	if c := x.connections()[0]; c.Reason != "closed" || c.Failed != failed.Failed {
		t.Errorf("after another failure: %+v", c)
	}
	x.service.answer = nil
	x.after(time.Hour)
	if c := x.connections()[0]; !c.Failed.IsZero() || c.Reason != "" || c.Worked.Before(worked.Worked) {
		t.Errorf("when it works again: %+v", c)
	}
}

func TestTheResultIsGoneWithTheConnection(t *testing.T) {
	x := setUp(t)
	if err := x.Try(t.Context(), x.id); err != nil || x.result(x.id) == "" {
		t.Fatalf("a test is not kept: %v", err)
	}
	if err := x.Change(t.Context(), x.id, "new", map[string]string{"place": "one"}); err != nil || x.result(x.id) != "" {
		t.Errorf("the old result stays after a change: %v %s", err, x.result(x.id))
	}
	// One that is changed or removed while it sends must not get, or leave, a result of before.
	for _, end := range []func() error{
		func() error { return x.Change(t.Context(), x.id, "newer", map[string]string{"place": "one"}) },
		func() error { return x.Remove(t.Context(), x.id) },
	} {
		x.service.answer = func(Notice) error { return errors.Join(end(), errors.New("closed")) }
		if err := x.Try(t.Context(), x.id); err == nil || err.Error() != "closed" || x.result(x.id) != "" {
			t.Errorf("got %v %s", err, x.result(x.id))
		}
	}
	two := x.add("two")
	if err := errors.Join(x.Try(t.Context(), two), x.Remove(t.Context(), two)); err != nil || x.result(two) != "" {
		t.Errorf("it stays after removing: %v %s", err, x.result(two))
	}
	if _, err := x.Connection(t.Context(), x.id); !errors.Is(err, ErrNoConnection) {
		t.Errorf("got %v", err)
	}
}

// A test has less time than a notice, so that its time is over is no failure of the service.
func TestATestThatHadNoTimeIsNotKept(t *testing.T) {
	x := setUp(t)
	ctx, cancel := context.WithCancel(t.Context())
	x.service.answer = func(Notice) error { cancel(); return errors.New("too late") }
	if err := x.Try(ctx, x.id); err == nil || x.result(x.id) != "" {
		t.Errorf("got %v %s", err, x.result(x.id))
	}
}

// mailLike sends its secret to what its first field says.
func mailLike(x *test) (id string) {
	x.settings.Kinds[0].Fields = []Field{{Name: "place", Label: "Server", Target: true}, {Name: "to"}, {Name: "token", Label: "Password", Secret: true}}
	x.services["elsewhere"] = &service{}
	return x.id
}

func TestASecretDoesNotGoToAnotherPlace(t *testing.T) {
	x := setUp(t)
	id := mailLike(x)
	change := func(settings map[string]string) error { return x.Change(t.Context(), id, "one", settings) }

	err := change(map[string]string{"place": "elsewhere"})
	if _, ok := errors.AsType[*WrongError](err); !ok || !strings.Contains(err.Error(), "entered again: Password") || strings.Contains(err.Error(), "secret of") {
		t.Errorf("the secret was kept for another place: %v", err)
	}
	if err := change(map[string]string{"place": "one", "to": "others"}); err != nil {
		t.Errorf("another receiver: %v", err)
	}
	if err := errors.Join(x.Try(t.Context(), id)); err != nil || x.service.token != "secret of one" {
		t.Errorf("the secret is gone: %v %q", err, x.service.token)
	}
	if err := errors.Join(change(map[string]string{"place": "elsewhere", "token": "new"}), x.Try(t.Context(), id)); err != nil || x.services["elsewhere"].token != "new" {
		t.Errorf("with a new secret: %v %+v", err, x.services["elsewhere"])
	}
}

// Only what the command chose may be near. The dashboard can change the rest of such a connection, and not where it goes.
func TestTheDashboardAllowsNothingNear(t *testing.T) {
	x := setUp(t)
	mailLike(x)
	near := func(id string) bool {
		t.Helper()
		if err := x.Try(t.Context(), id); err != nil {
			t.Fatal(err)
		}
		c, err := x.Connection(t.Context(), id)
		s := x.services[c.Settings["place"]]
		if err != nil || c.Near != s.near {
			t.Errorf("it says %v, and its channel got %v: %v", c.Near, s.near, err)
		}
		return s.near
	}
	if near(x.id) {
		t.Error("what the dashboard added may be near")
	}
	x.settings.OnServer = true
	id := x.add("two")
	x.settings.OnServer = false
	if !near(id) {
		t.Error("what the command added may not be near")
	}
	for _, step := range []struct {
		place string
		want  bool
	}{{"two", true}, {"elsewhere", false}, {"two", false}} {
		if err := x.Change(t.Context(), id, "other", map[string]string{"place": step.place, "to": "others", "token": "t"}); err != nil {
			t.Fatal(err)
		}
		if near(id) != step.want {
			t.Errorf("changed to %s: near is %v", step.place, !step.want)
		}
	}
}

// What is given up is counted for the connection, also what finds no room in its outbox.
func TestWhatIsGivenUpIsCounted(t *testing.T) {
	x := setUp(t)
	x.service.answer = func(Notice) error { return ErrRefused }
	x.note(1, 2)
	for range maxRefusals {
		x.after(time.Hour)
	}
	if c := x.connections()[0]; c.GivenUp != 2 || c.Waiting != 0 || c.Failed.IsZero() {
		t.Errorf("after it was refused: %+v", c)
	}
	x.note(3, maxWaiting+5)
	if c := x.connections()[0]; c.GivenUp != 2+3 || c.Waiting != maxWaiting {
		t.Errorf("after there was no room: %+v", c)
	}
	x.service.answer = nil
	x.after(time.Hour)
	if c := x.connections()[0]; c.GivenUp != 5 || c.Worked.IsZero() {
		t.Errorf("when it works again: %+v", c)
	}
	if err := x.Change(t.Context(), x.id, "one", map[string]string{"place": "one"}); err != nil || x.connections()[0].GivenUp != 0 {
		t.Errorf("after a change: %v %+v", err, x.connections()[0])
	}
}

// A service refuses, and while it does, some of what it refused gets too old.
func TestWhatIsGivenUpIsCountedOnce(t *testing.T) {
	x := setUp(t)
	x.service.answer = func(Notice) error { return errors.New("down") }
	old := x.now.Add(-giveUpAfter + 90*time.Minute).UnixMilli()
	x.note(1, 3)
	if _, err := x.db.Exec("UPDATE state SET value = json_set(value, '$.since', ?) WHERE key LIKE 'alert.outbox.%'", old); err != nil {
		t.Fatal(err)
	}
	x.note(4, 4)
	x.service.answer = func(Notice) error { return ErrRefused }
	x.after(0)
	x.after(time.Hour)
	x.counts(4, 0, 0)
	x.after(time.Hour) // the first three are a day old now
	x.counts(1, 0, 3)
	for range maxRefusals {
		x.after(time.Hour)
	}
	x.counts(0, 0, 4)
	if c := x.connections()[0]; c.GivenUp != 4 {
		t.Errorf("%d given up, want 4", c.GivenUp)
	}
}

func TestRepeats(t *testing.T) {
	for _, test := range []struct {
		text, secret string
		want         bool
	}{
		{"chat.example/T0/B0", "https://chat.example/T0/B0", true}, {" see CHAT.example/T0/B0 ", "https://chat.example/T0/B0/", true},
		{"https://chat.example/T0/B0", "https://chat.example/T0/B0", true}, {"chat.example", "https://chat.example/T0/B0", false},
		{"my longpassword", "longpassword", true}, {"Team", "longpassword", false}, {"", "", false}, {"Team", "", false}, {"", "x", false},
		{"lens", "lens", true}, {"lens@example.com", "lens", false}, // a short word is there by chance
	} {
		if got := Repeats(test.text, test.secret); got != test.want {
			t.Errorf("%q and %q: %v", test.text, test.secret, got)
		}
	}
}

func TestAStoredSecretCanBeForgotten(t *testing.T) {
	x := setUp(t)
	x.settings.Kinds[0].Check = func(map[string]string) error { return nil }
	if c := x.connections()[0]; fmt.Sprint(c.Stored) != "[token]" {
		t.Errorf("stored: %v", c.Stored)
	}
	err := x.Change(t.Context(), x.id, "one", map[string]string{"place": "one"}, "token")
	if c := x.connections()[0]; err != nil || len(c.Stored) != 0 || strings.Contains(x.result(x.id), "secret") {
		t.Errorf("still stored: %v %+v", err, c)
	}
	if c, err := readConnection(t.Context(), x.db, x.id); err != nil || c.Secrets != nil {
		t.Errorf("still in the row: %v", err)
	}
}

// The command takes a choice as somebody types it. It is the same place then, so the secret stays.
func TestAChoiceWithOtherCapitalsIsTheSame(t *testing.T) {
	x := setUp(t)
	x.settings.Kinds[0].Fields = []Field{{Name: "place", Target: true, Choices: []Choice{{Value: "one"}}}, {Name: "token", Secret: true}}
	if err := x.Change(t.Context(), x.id, "one", map[string]string{"place": "ONE"}); err != nil || x.connections()[0].Settings["place"] != "one" {
		t.Errorf("got %v %+v", err, x.connections()[0])
	}
}
