package alert

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"strings"
	"sync"
	"testing"
	"testing/synctest"
	"time"
)

// board is a service for tasks that answers what the test says. There is one: it is found by nothing.
type board struct {
	mutex  sync.Mutex
	made   []Task
	looked []string // for these marks
	answer func(t Task) (string, error)
	find   func(mark string) (string, bool, error)
}

func (b *board) Check(context.Context) error { return errors.New("no such list") }

func (b *board) Make(_ context.Context, t Task) (string, error) {
	b.mutex.Lock()
	b.made = append(b.made, t)
	n := len(b.made)
	b.mutex.Unlock()
	if b.answer == nil {
		return fmt.Sprint("https://board.test/", n), nil
	}
	return b.answer(t)
}

func (b *board) Find(_ context.Context, mark string, _ time.Time) (string, bool, error) {
	b.looked = append(b.looked, mark)
	if b.find == nil {
		return "", false, nil
	}
	return b.find(mark)
}

// withBoard adds a connection named "tasks" to the one that the test has.
func withBoard(t *testing.T) (x *test, b *board, id string) {
	t.Helper()
	x, b = setUp(t), &board{}
	x.settings.Kinds = append(x.settings.Kinds, Kind{Name: "board", Title: "Board", Place: "the list",
		Fields: []Field{{Name: "token", Secret: true}},
		Check:  func(map[string]string) error { return nil },
		Tasks:  func(map[string]string, bool) Tasks { return b },
	})
	id, err := x.Add(t.Context(), "board", "tasks", map[string]string{"token": "secret of the board"})
	if err != nil {
		t.Fatal(err)
	}
	return x, b, id
}

func (x *test) makeTask(id string, again bool) {
	x.Helper()
	t := Task{Issue: Issue{ID: 7, Class: "Broken", Message: strings.Repeat("x", 2*maxMessage), Count: 3}}
	if err := x.MakeTask(x.Context(), id, t, again); err != nil {
		x.Fatal(err)
	}
}

// task checks the state of the only one.
func (x *test) task(state TaskState, reason string) IssueTask {
	x.Helper()
	all, err := x.Tasks(x.Context(), 7)
	if err != nil || len(all) != 1 || all[0].State != state || !strings.Contains(all[0].Reason, reason) || (reason == "") != (all[0].Reason == "") {
		x.Fatalf("got %+v %v, want %q because of %q", all, err, state, reason)
	}
	return all[0]
}

func TestATaskIsMadeOnce(t *testing.T) {
	x, b, id := withBoard(t)
	if task := x.task(TaskNone, ""); task.Name != "tasks" || task.Service != "Board" || task.Connection != id {
		t.Errorf("got %+v", task)
	}
	for range 3 {
		x.makeTask(id, false)
		x.makeTask(id, true)
	}
	if len(b.made) != 1 {
		t.Fatalf("made %d", len(b.made))
	}
	got := b.made[0]
	if got.Issue.Link != "https://lens.test/?view=issues&issue=7" || len(got.Issue.Message) > maxMessage+3 || len(got.Mark) != 20 {
		t.Errorf("got %+v", got)
	}
	if task := x.task(TaskMade, ""); task.Link != "https://board.test/1" || task.Mark != got.Mark {
		t.Errorf("got %+v", task)
	}
	if other, err := x.Tasks(t.Context(), 70); err != nil || len(other) != 1 || other[0].State != TaskNone {
		t.Errorf("another issue has %+v %v", other, err)
	}
}

// The second one presses while the service still works on the first. Storing goes on meanwhile.
func TestTwoPressTheButtonAtOnce(t *testing.T) {
	x, b, id := withBoard(t)
	began, end := make(chan struct{}), make(chan struct{})
	b.answer = func(Task) (string, error) { close(began); <-end; return "https://board.test/1", nil }
	first := make(chan error)
	go func() { first <- x.MakeTask(t.Context(), id, Task{Issue: Issue{ID: 7}}, false) }()
	<-began
	x.makeTask(id, false)
	x.makeTask(id, true)
	x.task(TaskMaking, "")
	x.note(1, 1)
	close(end)
	if err := <-first; err != nil || len(b.made) != 1 {
		t.Errorf("made %d, %v", len(b.made), err)
	}
	x.task(TaskMade, "")
}

func TestManyPressTheButtonAtOnce(t *testing.T) {
	x, b, id := withBoard(t)
	var all sync.WaitGroup
	for range 20 {
		all.Go(func() {
			if err := x.MakeTask(t.Context(), id, Task{Issue: Issue{ID: 7}}, true); err != nil {
				t.Error(err)
			}
		})
	}
	all.Wait()
	if len(b.made) != 1 {
		t.Errorf("made %d", len(b.made))
	}
}

func TestALostAnswer(t *testing.T) {
	x, b, id := withBoard(t)
	b.answer = func(Task) (string, error) { return "", errors.New("no answer in time") }
	x.makeTask(id, false)
	x.task(TaskUnsure, "no answer in time")
	x.makeTask(id, false) // somebody whose page is from before that
	if len(b.made) != 1 || len(b.looked) != 0 {
		t.Fatalf("made %d, looked %d times", len(b.made), len(b.looked))
	}
	b.find = func(string) (string, bool, error) { return "", false, errors.New("closed") }
	x.makeTask(id, true)
	x.task(TaskUnsure, "could not be looked for, so none was created now: closed")

	b.find = func(mark string) (string, bool, error) {
		return "https://board.test/found", mark == b.made[0].Mark, nil
	}
	x.makeTask(id, true)
	if task := x.task(TaskMade, ""); len(b.made) != 1 || task.Link != "https://board.test/found" {
		t.Errorf("made %d, got %+v", len(b.made), task)
	}
}

// After a lost answer, one that is refused says nothing about the first. The mark stays, so that either is found.
func TestALostAnswerAndNothingFound(t *testing.T) {
	x, b, id := withBoard(t)
	b.answer = func(Task) (string, error) { return "", errors.New("lost") }
	x.makeTask(id, false)
	b.answer = func(Task) (string, error) { return "", &NotDoneError{errors.New("asked too much")} }
	x.makeTask(id, true)
	x.task(TaskUnsure, "asked too much")
	b.answer = nil
	x.makeTask(id, true)
	x.task(TaskMade, "")
	if len(b.made) != 3 || len(b.looked) != 2 || b.made[0].Mark != b.made[2].Mark || b.looked[1] != b.made[0].Mark {
		t.Errorf("made %+v, looked for %v", b.made, b.looked)
	}
}

func TestARefusedTaskCanBeTriedAgain(t *testing.T) {
	x, b, id := withBoard(t)
	b.answer = func(Task) (string, error) { return "", &NotDoneError{errors.New("Team is required")} }
	x.makeTask(id, false)
	x.task(TaskNone, "Team is required")
	b.answer = nil
	x.makeTask(id, false)
	x.task(TaskMade, "")
	if len(b.looked) != 0 {
		t.Errorf("it looked for a task that was surely not made")
	}
}

// The clock is a made-up one, so this takes no time.
func TestLensdStoppedWhileATaskWasMade(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		x, b, id := withBoard(t)
		_, _, _, err := x.beginTask(t.Context(), stored{ID: id, Name: "tasks"}, Kind{Title: "Board"}, 7, false)
		if err != nil {
			t.Fatal(err)
		}
		time.Sleep(tryEnds - time.Second)
		x.task(TaskMaking, "")
		time.Sleep(time.Second)
		x.task(TaskUnsure, "")
		x.makeTask(id, false)
		if len(b.made) != 0 {
			t.Error("a second one was made without a word")
		}
		x.makeTask(id, true)
		if x.task(TaskMade, ""); len(b.looked) != 1 || len(b.made) != 1 {
			t.Errorf("looked %d times, made %d", len(b.looked), len(b.made))
		}
	})
	if taskTimeout+5*time.Second >= tryEnds {
		t.Error("a try can go on while it counts as over")
	}
}

func TestOnlyALinkWithHTTPSIsKept(t *testing.T) {
	for address, want := range map[string]string{"https://board.test/1": "https://board.test/1", "http://board.test/1": "", "javascript:alert(1)": "", "//board.test": "", "https:board": "", "": ""} {
		x, b, id := withBoard(t)
		b.answer = func(Task) (string, error) { return address, nil }
		x.makeTask(id, false)
		if got := x.task(TaskMade, "").Link; got != want {
			t.Errorf("%q: got %q", address, got)
		}
	}
}

func TestAServiceForTasksHearsNoAlerts(t *testing.T) {
	x, b, id := withBoard(t)
	x.note(1, 2)
	x.after(time.Second)
	x.sent("1 2+0")
	x.remove(x.id)
	x.note(3, 3)
	x.after(time.Minute)
	x.counts(0, 2, 0)
	if len(b.made) != 0 || strings.Contains(x.logged.String(), "gets no alerts") {
		t.Errorf("made %d\n%s", len(b.made), x.logged)
	}
	if err := x.Try(t.Context(), id); err == nil || err.Error() != "no such list" || len(b.made) != 0 {
		t.Errorf("got %v, made %d", err, len(b.made))
	}
	if c, err := x.Connection(t.Context(), id); err != nil || c.Reason != "no such list" || c.Problem != "" {
		t.Errorf("got %+v %v", c, err)
	}
}

func TestAServiceForTasksHasNoRules(t *testing.T) {
	x, _, id := withBoard(t)
	if err := x.SetRules(t.Context(), id, Rules{News: NewOnly}); !errors.Is(err, ErrNoConnection) {
		t.Errorf("got %v", err)
	}
	if c, err := x.Connection(t.Context(), id); err != nil || c.Rules.News != AllNews {
		t.Errorf("got %+v %v", c.Rules, err)
	}
}

// Also not when its rules ask for one, which only a row from elsewhere can.
func TestAServiceForTasksGetsNoSummary(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		x, b, id := withBoard(t)
		x.withNumbers()
		x.at("2027-01-04", "12:00")
		if err := x.SetRules(t.Context(), id, daily); !errors.Is(err, ErrNoConnection) {
			t.Errorf("got %v", err)
		}
		x.rule(daily)
		x.inTransaction(func(tx *sql.Tx) error { return storeRules(t.Context(), tx, id, storedRules{Rules: daily}) })
		x.cameBack(1)
		x.at("2027-01-05", "08:59")
		x.service.got = nil
		for _, clock := range []string{"09:00", "09:01"} {
			x.at("2027-01-05", clock)
		}
		x.summaries("4 Jan 12:00: 1 1 12") // the other connection
		x.id = id
		if rows := x.row(keySummary) + x.row(keyCounts) + x.row(keyResult); rows != "" || len(b.made) != 0 || strings.Contains(x.logged.String(), "damaged") {
			t.Errorf("made %d, stored %s\n%s", len(b.made), rows, x.logged)
		}
	})
}

func TestTheTaskOfARemovedConnectionStays(t *testing.T) {
	x, _, id := withBoard(t)
	x.makeTask(id, false)
	x.remove(id)
	if task := x.task(TaskMade, ""); task.Link != "https://board.test/1" || task.Name != "tasks" || task.Service != "Board" {
		t.Errorf("got %+v", task)
	}
	for _, other := range []string{id, x.id, "none"} {
		if err := x.MakeTask(t.Context(), other, Task{}, false); !errors.Is(err, ErrNoConnection) {
			t.Errorf("%s: got %v", other, err)
		}
	}
}

// Nobody knows whether there is a task, and that stays so without the connection.
func TestTheConnectionOfALostAnswerIsRemoved(t *testing.T) {
	x, b, id := withBoard(t)
	b.answer = func(Task) (string, error) { return "", errors.New("no answer") }
	x.makeTask(id, false)
	if x.task(TaskUnsure, "no answer").Gone {
		t.Error("it is not removed yet")
	}
	x.remove(id)
	if task := x.task(TaskUnsure, "no answer"); !task.Gone || task.Mark != b.made[0].Mark || task.Service != "Board" {
		t.Errorf("got %+v", task)
	}

	x, b, id = withBoard(t)
	b.answer = func(Task) (string, error) { return "", &NotDoneError{errors.New("no")} }
	x.makeTask(id, false)
	x.remove(id)
	if all, err := x.Tasks(t.Context(), 7); err != nil || len(all) != 0 {
		t.Errorf("there is surely no task, got %+v %v", all, err)
	}
}

// A damaged row must not stop the page of an issue, and not lead to a second task without a word.
func TestTasksThatCannotBeRead(t *testing.T) {
	x, b, id := withBoard(t)
	if _, err := x.db.Exec("INSERT INTO state VALUES (?, '{')", "alert.task.7."+id); err != nil {
		t.Fatal(err)
	}
	x.task(TaskUnsure, "")
	x.makeTask(id, false)
	x.makeTask(id, true)
	if x.task(TaskMade, ""); len(b.made) != 1 || b.made[0].Mark == "" {
		t.Errorf("made %+v", b.made)
	}

	x, b, id = withBoard(t)
	x.key.Path += ".lost"
	x.makeTask(id, false)
	if x.task(TaskNone, "have to be entered again"); len(b.made) != 0 {
		t.Error("made without the secrets")
	}
}
