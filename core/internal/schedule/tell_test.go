package schedule

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"log/slog"
	"strings"
	"sync"
	"testing"
	"testing/synctest"
	"time"

	"lensd/internal/event"
)

// heard keeps what is told.
type heard struct {
	mu   sync.Mutex
	news []News
	err  error
}

func (h *heard) tell(_ context.Context, _ *sql.Tx, n News) error {
	h.mu.Lock()
	defer h.mu.Unlock()
	if h.err == nil {
		h.news = append(h.news, n)
	}
	return h.err
}

func (h *heard) times() int {
	h.mu.Lock()
	defer h.mu.Unlock()
	return len(h.news)
}

// check returns what is told at a time after noon.
func (h *heard) check(t *testing.T, s *Schedule, after time.Duration) string {
	t.Helper()
	h.news = nil
	if err := s.check(t.Context(), noon.Add(after), h.tell); !errors.Is(err, h.err) {
		t.Fatal(err)
	}
	var all []string
	for _, n := range h.news {
		all = append(all, fmt.Sprintf("%s (good %v, again %v) %s", n.Title, n.Good, n.Again, n.Reason))
	}
	return strings.Join(all, " | ")
}

func TestATaskThatFailsIsToldOnce(t *testing.T) {
	s, process := setUp(t)
	h := &heard{}
	process(run("backup", 0, event.OK), run("report", 0, event.OK))
	if got := h.check(t, s, time.Minute); got != "" {
		t.Errorf("all is well, and it says %s", got)
	}
	process(run("backup", time.Hour, event.Failed))
	if got := h.check(t, s, time.Hour); got != "A scheduled task failed (good false, again false) backup failed: E: broke after 1h0m0s." {
		t.Error(got)
	}
	if len(h.news) != 1 || !strings.Contains(h.news[0].Text, "once") || strings.Contains(h.news[0].Text, "scheduler") {
		t.Errorf("it says %+v", h.news)
	}
	process(run("backup", 2*time.Hour, event.Failed))
	if got := h.check(t, s, 2*time.Hour); got != "" {
		t.Errorf("told again: %s", got)
	}
	process(run("report", 3*time.Hour, event.Failed))
	if got := h.check(t, s, 3*time.Hour); got != "A scheduled task failed (good false, again true) backup failed 2 times in a row: E: broke after 2h0m0s. report failed: E: broke after 3h0m0s." {
		t.Error(got)
	}
	process(run("backup", 4*time.Hour, event.OK))
	if got := h.check(t, s, 4*time.Hour); got != "" {
		t.Errorf("one still fails, and it says %s", got)
	}
	process(run("report", 5*time.Hour, event.OK))
	if got := h.check(t, s, 5*time.Hour); got != "The scheduled tasks run again (good true, again false) " {
		t.Error(got)
	}
	if got := h.check(t, s, 6*time.Hour); got != "" {
		t.Errorf("told again: %s", got)
	}
}

func TestATaskThatDidNotStart(t *testing.T) {
	s, process := setUp(t)
	h := &heard{}
	process(run("backup", 0, event.Failed)) // each day at 3:00
	h.check(t, s, time.Minute)
	if got := h.check(t, s, 15*time.Hour+4*time.Minute); got != "" {
		t.Errorf("it may start that late, and it says %s", got)
	}
	if got := h.check(t, s, 15*time.Hour+6*time.Minute); got != "A scheduled task did not start (good false, again true) backup did not start at 03:00 UTC on 1 January." {
		t.Error(got)
	}
	if got := h.check(t, s, 39*time.Hour+6*time.Minute); got != "" {
		t.Errorf("told each day: %s", got)
	}
}

// It was taken out of the schedule: nothing works again.
func TestATaskThatIsGone(t *testing.T) {
	s, process := setUp(t)
	h := &heard{}
	process(run("old", 0, event.OK), run("new", 0, event.OK))
	process(run("new", 15*time.Hour, event.OK))
	if got := h.check(t, s, 16*time.Hour); !strings.Contains(got, "old did not start") {
		t.Error(got)
	}
	for day := range 5 {
		process(run("new", time.Duration(39+24*day)*time.Hour, event.OK))
		if got := h.check(t, s, time.Duration(40+24*day)*time.Hour); got != "" {
			t.Errorf("day %d: %s", day, got)
		}
	}
	if told, err := s.told(t.Context()); err != nil || len(told) != 0 {
		t.Errorf("%v %v", told, err)
	}
}

func TestWhatCouldNotBeToldIsToldLater(t *testing.T) {
	s, process := setUp(t)
	h := &heard{err: errors.New("the disk is full")}
	process(run("backup", 0, event.Failed))
	h.check(t, s, 0)
	h.err = nil
	if got := h.check(t, s, 0); !strings.Contains(got, "backup failed") {
		t.Errorf("got %q", got)
	}
}

func TestManyTasks(t *testing.T) {
	s, process := setUp(t)
	for n := range 8 {
		process(run(fmt.Sprint("task", n), 0, event.OK))
	}
	h := &heard{}
	got := h.check(t, s, 16*time.Hour)
	if len(h.news) != 1 || strings.Count(got, "did not start at") != 5 || !strings.Contains(got, "And 3 more.") {
		t.Error(got)
	}
}

// After a start the messages of the meantime are read first.
func TestWatchWaitsFirst(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		s, process := setUp(t)
		e := run("backup", 0, event.Failed)
		e.Time = time.Now().UnixMilli()
		process(e)
		h := &heard{}
		ctx, stop := context.WithCancel(t.Context())
		done := make(chan struct{})
		go func() { s.Watch(ctx, h.tell, slog.New(slog.DiscardHandler)); close(done) }()
		time.Sleep(settle - time.Second)
		synctest.Wait()
		if n := h.times(); n != 0 {
			t.Errorf("told %d times", n)
		}
		time.Sleep(10 * time.Minute)
		synctest.Wait()
		if n := h.times(); n != 1 {
			t.Errorf("told %d times", n)
		}
		stop()
		<-done
	})
}
