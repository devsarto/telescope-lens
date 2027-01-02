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
	"sync"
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
	token  string // it was last reached with
	near   bool
}

func (s *service) Send(_ context.Context, n Notice) error {
	s.got = append(s.got, n)
	if s.answer == nil {
		return nil
	}
	return s.answer(n)
}

// test has one connection, named "one". The names are also the secrets, and the services are found by them.
type test struct {
	*testing.T
	*Alerts
	id       string
	service  *service
	services map[string]*service
	logged   *bytes.Buffer
	now      time.Time
	happened map[int64]int64 // how often each issue was noted
}

func setUp(t *testing.T) *test {
	t.Helper()
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	store, err := db.Open(path)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { store.Close() })
	x := &test{T: t, services: map[string]*service{}, logged: &bytes.Buffer{}, now: time.Now(), happened: map[int64]int64{}}
	x.Alerts = New(store, slog.New(slog.NewTextHandler(x.logged, nil)), Settings{Database: path, WebURL: "https://lens.test", Kinds: []Kind{{
		Name:   "test",
		Fields: []Field{{Name: "place"}, {Name: "token", Secret: true}},
		Check: func(settings map[string]string) error {
			if settings["token"] == "" {
				return errors.New("no token")
			}
			return nil
		},
		Connect: func(settings map[string]string, near bool) Channel {
			s := x.services[settings["place"]]
			s.token, s.near = settings["token"], near
			return s
		},
	}}})
	x.id = x.add("one")
	x.service = x.services["one"]
	return x
}

func (x *test) add(name string) (id string) {
	x.Helper()
	x.services[name] = &service{}
	id, err := x.Add(x.Context(), "test", name, map[string]string{"place": name, "token": "secret of " + name})
	if err != nil {
		x.Fatal(err)
	}
	return id
}

func (x *test) remove(id string) {
	x.Helper()
	if err := x.Remove(x.Context(), id); err != nil {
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
	x.noteAll(issues)
}

func (x *test) noteAll(issues []Issue) {
	x.Helper()
	x.inTransaction(func(tx *sql.Tx) error { return x.Note(x.Context(), tx, issues) })
	for _, i := range issues {
		x.happened[i.ID]++
	}
}

func (x *test) after(pause time.Duration) {
	x.Helper()
	x.now = x.now.Add(pause)
	x.step(x.Context(), x.now)
	x.running.Wait()
}

// sent checks the notices since the last call, each as its first id, its number of issues and how many more.
func (x *test) sent(want ...string) {
	x.Helper()
	x.sentTo(x.service, want...)
}

func (x *test) sentTo(s *service, want ...string) {
	x.Helper()
	var got []string
	for _, n := range s.got {
		got = append(got, fmt.Sprintf("%d %d+%d", n.Issues[0].ID, len(n.Issues), n.More))
	}
	if fmt.Sprint(got) != fmt.Sprint(want) {
		x.Errorf("sent %q, want %q", got, want)
	}
	s.got = nil
}

func (x *test) counts(waiting, sent, givenUp int64) {
	x.Helper()
	got, err := x.Counts(x.Context())
	want := map[string]int64{"alerts_waiting": waiting, "alerts_sent": sent, "alerts_given_up": givenUp}
	if err != nil || !maps.Equal(got, want) {
		x.Errorf("counts %v %v, want %v", got, err, want)
	}
	var rows int64
	if err := x.db.QueryRow("SELECT count(*) FROM state WHERE key LIKE 'alert.outbox.%'").Scan(&rows); err != nil || rows != waiting {
		x.Errorf("%d rows wait, want %d %v", rows, waiting, err)
	}
}

func TestNothingIsWrittenWithoutAConnection(t *testing.T) {
	x := setUp(t)
	x.remove(x.id)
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

// A dead connection must not use up the room of the others.
func TestTheLimitIsForEachConnection(t *testing.T) {
	x := setUp(t)
	x.add("dead")
	x.services["dead"].answer = func(Notice) error { return errors.New("down") }
	x.note(1, 999)
	x.after(0)
	x.sent("1 20+979")
	x.counts(999, 999, 0)
	x.note(1000, 1500)
	x.counts(1501, 999, 500)
	x.after(10 * time.Second)
	x.sent("1000 20+481")
	// What waits already is written again, and takes no room.
	x.note(1, 1)
	x.counts(1000+1, 1500, 500)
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
	x.workers = map[string]*worker{}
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

func TestAChangedConnectionIsTriedAtOnce(t *testing.T) {
	x := setUp(t)
	x.service.answer = func(Notice) error { return errors.New("down") }
	x.note(1, 1)
	for range 10 {
		x.after(time.Hour)
	}
	x.service.got, x.service.answer = nil, nil
	x.after(time.Second)
	x.sent()
	if err := x.Change(t.Context(), x.id, "one", map[string]string{"place": "one", "token": "new"}); err != nil {
		t.Fatal(err)
	}
	x.after(time.Second)
	x.sent("1 1+0")
	if x.service.token != "new" {
		t.Errorf("sent with %q", x.service.token)
	}
}

func TestAServiceSaysHowLongToWait(t *testing.T) {
	x := setUp(t)
	x.service.answer = func(Notice) error {
		return fmt.Errorf("busy: %w", &BusyError{Err: errors.New("429"), Pause: 5 * time.Minute})
	}
	x.note(1, 1)
	x.after(0)
	x.after(5*time.Minute - time.Second)
	x.sent("1 1+0")
	x.service.answer = func(Notice) error { return &BusyError{Err: errors.New("429"), Pause: 48 * time.Hour} }
	x.after(time.Second)
	x.after(time.Hour) // never longer than this
	x.sent("1 1+0", "1 1+0")
}

func TestRemovingForgetsWhatWaits(t *testing.T) {
	x := setUp(t)
	two := x.add("two")
	x.note(1, 3)
	x.remove(x.id)
	x.counts(3, 0, 0)
	x.after(0)
	x.sent()
	x.sentTo(x.services["two"], "1 3+0")
	if len(x.workers) != 1 || x.workers[two] == nil {
		t.Errorf("it still remembers %v", x.workers)
	}
}

// Each connection has its own tries, pauses and end.
func TestOneConnectionDoesNotHoldUpTheOthers(t *testing.T) {
	x := setUp(t)
	x.add("dead")
	x.add("refusing")
	x.services["dead"].answer = func(Notice) error { return errors.New("down") }
	x.services["refusing"].answer = func(Notice) error { return ErrRefused }
	x.note(1, 2)
	x.counts(6, 0, 0)
	for range 5 {
		x.after(time.Hour)
	}
	x.counts(2, 2, 2)
	x.sent("1 2+0")
	x.note(3, 3)
	x.after(time.Minute)
	x.sent("3 1+0")
	x.services["dead"].answer, x.services["dead"].got = nil, nil
	x.after(time.Hour)
	x.sentTo(x.services["dead"], "1 3+0")
}

func TestASlowConnectionDoesNotHoldUpTheOthers(t *testing.T) {
	x := setUp(t)
	x.add("slow")
	begun, end := make(chan struct{}), make(chan struct{})
	x.services["slow"].answer = func(Notice) error { begun <- struct{}{}; <-end; return nil }
	arrived := make(chan struct{})
	x.service.answer = func(Notice) error { arrived <- struct{}{}; return nil }
	for n := range int64(3) {
		x.note(n+1, n+1)
		x.step(t.Context(), x.now.Add(time.Duration(n)*time.Minute))
		if n == 0 {
			<-begun // and only once: it is not asked again while it is busy
		}
		<-arrived
		x.eventuallyIdle(x.id)
	}
	close(end)
	x.running.Wait()
	x.sent("1 1+0", "2 1+0", "3 1+0")
	x.sentTo(x.services["slow"], "1 1+0")
	x.counts(2, 4, 0)
}

// eventuallyIdle waits until a connection has done all that follows an answer.
func (x *test) eventuallyIdle(id string) {
	for x.workers[id].busy.Load() {
		time.Sleep(time.Millisecond)
	}
}

// Storing waits for the database behind one worker at most, not behind all.
func TestWorkersTakeTurnsAtTheDatabase(t *testing.T) {
	x := setUp(t)
	before := x.db.Stats().WaitCount
	var waiting sync.WaitGroup
	x.inTransaction(func(*sql.Tx) error {
		for n := range 20 {
			waiting.Go(func() {
				var err error
				if n%2 == 0 {
					_, err = x.waiting(t.Context(), stored{ID: x.id})
				} else {
					err = x.Alerts.remove(t.Context(), stored{ID: x.id}, nil, sentCount)
				}
				if err != nil {
					t.Error(err)
				}
			})
		}
		time.Sleep(200 * time.Millisecond) // on a slow machine this may see too few, never too many
		if n := x.db.Stats().WaitCount - before; n > 1 {
			t.Errorf("%d wait for the database at once", n)
		}
		return nil
	})
	waiting.Wait()
}

func TestLinksToTheDashboard(t *testing.T) {
	x := setUp(t)
	x.note(7, 7)
	x.after(0)
	if got := x.service.got[0]; got.Link != "https://lens.test/?view=issues" || got.Issues[0].Link != "https://lens.test/?view=issues&issue=7" {
		t.Errorf("got %+v", got)
	}
	x.settings.WebURL = ""
	x.note(8, 8)
	x.after(time.Minute)
	if got := x.service.got[1]; got.Link != "" || got.Issues[0].Link != "" {
		t.Errorf("got %+v", got)
	}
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
		x.after(time.Hour)
	}
	if n := strings.Count(x.logged.String(), "stuck"); n != 3 {
		t.Errorf("logged %d times:\n%s", n, x.logged)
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
	x.step(ctx, x.now)
	x.running.Wait()
	x.counts(1, 0, 0)
	// This time the answer is there before it stops.
	ctx, stop = context.WithCancel(t.Context())
	x.service.answer = func(Notice) error { stop(); return nil }
	x.step(ctx, x.now.Add(time.Hour))
	x.running.Wait()
	x.counts(0, 1, 0)
	if x.logged.Len() > 0 {
		t.Errorf("logged %s", x.logged)
	}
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
	for _, query := range []string{
		"SELECT value FROM state WHERE " + inConnections, "SELECT sum(value) FROM state WHERE " + inWaiting,
		"SELECT value FROM state WHERE " + strings.ReplaceAll(inOutbox, "?1", "'id'"),
	} {
		if plan, err := db.QueryPlan(t.Context(), x.db, query); err != nil || strings.Contains(plan, "SCAN state") {
			t.Errorf("%s: %s %v", query, plan, err)
		}
	}
}
