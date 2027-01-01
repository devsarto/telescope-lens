package alert

import (
	"bytes"
	"context"
	"database/sql"
	"errors"
	"fmt"
	"log/slog"
	"maps"
	"path/filepath"
	"strings"
	"testing"
	"testing/synctest"
	"time"
	"unicode/utf8"

	"lensd/internal/db"
)

// service is a Channel that answers what the test says.
type service struct {
	answer func(n Notice) error
	got    []Notice
}

func (s *service) Send(_ context.Context, n Notice) error {
	s.got = append(s.got, n)
	if s.answer == nil {
		return nil
	}
	return s.answer(n)
}

type test struct {
	*testing.T
	*Alerts
	service *service
	address string // that the last notice went to
	logged  *bytes.Buffer
	now     time.Time
}

func setUp(t *testing.T) *test {
	t.Helper()
	store, err := db.Open(filepath.Join(t.TempDir(), "lens.sqlite"))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { store.Close() })
	x := &test{T: t, service: &service{}, logged: &bytes.Buffer{}, now: time.Now()}
	x.Alerts = New(store, slog.New(slog.NewTextHandler(x.logged, nil)), func(address string) Channel {
		x.address = address
		return x.service
	})
	x.set("one")
	return x
}

func (x *test) set(address string) {
	x.Helper()
	if err := SetAddress(x.Context(), x.db, address); err != nil {
		x.Fatal(err)
	}
}

func (x *test) inTransaction(do func(tx *sql.Tx) error) {
	x.Helper()
	tx, err := x.db.Begin()
	if err != nil {
		x.Fatal(err)
	}
	defer tx.Rollback()
	if err := errors.Join(do(tx), tx.Commit()); err != nil {
		x.Fatal(err)
	}
}

// note notes issues with the ids from first to last.
func (x *test) note(first, last int64) {
	x.Helper()
	var issues []Issue
	for id := first; id <= last; id++ {
		issues = append(issues, Issue{ID: id, Class: fmt.Sprint("Class", id), Count: 1})
	}
	x.inTransaction(func(tx *sql.Tx) error { return x.Note(x.Context(), tx, issues) })
}

func (x *test) after(pause time.Duration) {
	x.Helper()
	x.now = x.now.Add(pause)
	if err := x.step(x.Context(), x.now); err != nil {
		x.Fatal(err)
	}
}

// sent checks the notices since the last call, each as its first id, its number of issues and how many more.
func (x *test) sent(want ...string) {
	x.Helper()
	var got []string
	for _, n := range x.service.got {
		got = append(got, fmt.Sprintf("%d %d+%d", n.Issues[0].ID, len(n.Issues), n.More))
	}
	if fmt.Sprint(got) != fmt.Sprint(want) {
		x.Errorf("sent %q, want %q", got, want)
	}
	x.service.got = nil
}

func (x *test) counts(waiting, sent, givenUp int64) {
	x.Helper()
	got, err := x.Counts(x.Context())
	want := map[string]int64{"alerts_waiting": waiting, "alerts_sent": sent, "alerts_given_up": givenUp}
	if err != nil || !maps.Equal(got, want) {
		x.Errorf("counts %v %v, want %v", got, err, want)
	}
}

func TestNothingIsWrittenWithoutAnAddress(t *testing.T) {
	x := setUp(t)
	x.set("")
	x.note(1, 3)
	x.counts(0, 0, 0)
	x.after(0)
	x.sent()
}

func TestManyAtOnce(t *testing.T) {
	x := setUp(t)
	x.note(1, 1)
	x.after(0)
	x.sent("1 1+0")
	x.note(2, 58)
	x.after(9 * time.Second)
	x.sent()
	x.counts(57, 1, 0)
	x.after(time.Second)
	x.sent("2 20+37")
	x.counts(0, 58, 0)
	x.after(time.Hour)
	x.sent()
}

func TestTheOutboxHasALimit(t *testing.T) {
	x := setUp(t)
	x.note(1, 990)
	x.note(991, 1005)
	x.note(1006, 1007)
	x.counts(1000, 0, 7)
	x.after(0)
	x.sent("1 20+980")
	x.counts(0, 1000, 7)
}

func TestAFailingService(t *testing.T) {
	x := setUp(t)
	x.service.answer = func(Notice) error { return errors.New("down") }
	x.note(1, 1)
	x.after(0)
	x.sent("1 1+0")
	for _, pause := range []time.Duration{10, 20, 40, 80, 160, 320, 640, 1280, 2560, 3600, 3600} {
		x.after(pause*time.Second - time.Millisecond)
		x.sent()
		x.after(time.Millisecond)
		x.sent("1 1+0")
	}
	x.counts(1, 0, 0)
	x.service.answer = nil
	x.note(2, 2)
	x.after(time.Hour)
	x.sent("1 2+0")
	x.counts(0, 2, 0)
}

func TestGivesUpAfterADay(t *testing.T) {
	x := setUp(t)
	x.service.answer = func(Notice) error { return errors.New("down") }
	x.note(1, 2)
	x.after(23 * time.Hour)
	x.counts(2, 0, 0)
	// A day may pass while lensd does not run: it is tried once more all the same.
	x.sending = sending{}
	x.after(2 * time.Hour)
	x.sent("1 2+0", "1 2+0")
	x.counts(0, 0, 2)
	if !strings.Contains(x.logged.String(), "given up") {
		t.Errorf("the log does not say so: %s", x.logged)
	}
}

func TestARefusingServiceIsTriedAFewTimes(t *testing.T) {
	x := setUp(t)
	x.service.answer = func(Notice) error { return fmt.Errorf("404: %w", ErrRefused) }
	x.note(1, 2)
	for range 4 {
		x.after(time.Hour)
	}
	x.counts(2, 0, 0)
	x.note(3, 3)
	x.after(time.Hour)
	x.sent("1 2+0", "1 2+0", "1 2+0", "1 2+0", "1 3+0")
	x.counts(1, 0, 2) // the third has not had its tries yet
	for range 5 {
		x.after(time.Hour)
	}
	x.counts(0, 0, 3)
	x.sent("3 1+0", "3 1+0", "3 1+0", "3 1+0", "3 1+0")
}

func TestANewAddressIsTriedAtOnce(t *testing.T) {
	x := setUp(t)
	x.service.answer = func(Notice) error { return errors.New("down") }
	x.note(1, 1)
	for range 10 {
		x.after(time.Hour)
	}
	x.service.got, x.service.answer = nil, nil
	x.after(time.Second)
	x.sent()
	x.set("two")
	x.after(time.Second)
	x.sent("1 1+0")
	if x.address != "two" {
		t.Errorf("sent to %q", x.address)
	}
}

func TestTurningOffForgetsWhatWaits(t *testing.T) {
	x := setUp(t)
	x.note(1, 3)
	x.set("")
	x.counts(0, 0, 0)
	x.set("one")
	x.after(0)
	x.sent()
}

// An issue comes back while its own notice is on the way.
func TestNewsDuringSendingIsNotLost(t *testing.T) {
	x := setUp(t)
	x.note(7, 8)
	x.service.answer = func(Notice) error {
		x.inTransaction(func(tx *sql.Tx) error {
			return x.Note(x.Context(), tx, []Issue{{ID: 7, CameBack: true, Count: 9}})
		})
		return nil
	}
	x.after(0)
	x.counts(1, 2, 0)
	x.sent("7 2+0")
	x.service.answer = nil
	x.after(10 * time.Second)
	if len(x.service.got) != 1 || !x.service.got[0].Issues[0].CameBack {
		t.Errorf("got %+v", x.service.got)
	}
}

func TestIsNotSentAgainWhenItCannotBeRemoved(t *testing.T) {
	x := setUp(t)
	x.note(1, 1)
	change := func(statement string) {
		t.Helper()
		if _, err := x.db.Exec(statement); err != nil {
			t.Fatal(err)
		}
	}
	change("CREATE TRIGGER stuck BEFORE DELETE ON state BEGIN SELECT raise(ABORT, 'stuck'); END")
	for range 3 {
		x.now = x.now.Add(time.Hour)
		if err := x.step(t.Context(), x.now); err == nil {
			t.Error("no error")
		}
	}
	x.sent("1 1+0")
	x.counts(1, 0, 0)
	change("DROP TRIGGER stuck")
	x.after(time.Hour)
	x.sent()
	x.counts(0, 1, 0)
}

func TestStoppingIsNoFailure(t *testing.T) {
	x := setUp(t)
	x.note(1, 1)
	ctx, stop := context.WithCancel(t.Context())
	x.service.answer = func(Notice) error { stop(); return ctx.Err() }
	if err := x.step(ctx, x.now); err != nil {
		t.Error(err)
	}
	x.counts(1, 0, 0)
	// This time the answer is there before it stops.
	ctx, stop = context.WithCancel(t.Context())
	x.service.answer = func(Notice) error { stop(); return nil }
	if err := x.step(ctx, x.now.Add(time.Hour)); err != nil {
		t.Error(err)
	}
	x.counts(0, 1, 0)
}

func TestLongTextsAreCut(t *testing.T) {
	x := setUp(t)
	long := "a" + strings.Repeat("é", 1000)
	x.inTransaction(func(tx *sql.Tx) error {
		return x.Note(t.Context(), tx, []Issue{{ID: 1, Class: long, Message: long, Place: long, Environment: long, Release: long}})
	})
	x.after(0)
	got := x.service.got[0].Issues[0]
	for text, limit := range map[*string]int{&got.Class: maxText, &got.Message: maxMessage, &got.Place: maxText, &got.Environment: maxText, &got.Release: maxText} {
		if len(*text) > limit+len("…") || !utf8.ValidString(*text) || !strings.HasSuffix(*text, "é…") {
			t.Errorf("got %d bytes, want %d: %q", len(*text), limit, *text)
		}
	}
}

func TestRunUntilStopped(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		x := setUp(t)
		ctx, stop := context.WithCancel(t.Context())
		ended := make(chan struct{})
		go func() { x.Alerts.Run(ctx); close(ended) }()
		time.Sleep(1500 * time.Millisecond)
		x.note(1, 1)
		time.Sleep(time.Second)
		stop()
		<-ended
		x.sent("1 1+0")
	})
}

func TestQueriesDoNotReadAllOfState(t *testing.T) {
	x := setUp(t)
	for _, query := range []string{"SELECT count(*) FROM state WHERE " + inOutbox, "DELETE FROM state WHERE key = ? OR " + inOutbox} {
		if plan, err := db.QueryPlan(t.Context(), x.db, query); err != nil || strings.Contains(plan, "SCAN state") {
			t.Errorf("%s: %s %v", query, plan, err)
		}
	}
}
