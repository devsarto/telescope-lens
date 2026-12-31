package main

import (
	"fmt"
	"net"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func TestVersion(t *testing.T) {
	t.Parallel()
	l := start(t, newPlace(t), "-version")
	if err := l.Wait(); err != nil || l.log.String() != "lensd dev\n" {
		t.Errorf("got %q %v", l.log, err)
	}
}

func TestSecondLensdRefusesToStart(t *testing.T) {
	t.Parallel()
	first, other := newPlace(t), newPlace(t)
	l := start(t, first)
	l.waitForLog(t, "lensd started")
	for name, p := range map[string]place{
		"same inbox":    {first.inbox, other.database},
		"same database": {other.inbox, first.database},
	} {
		second := start(t, p)
		if err := second.Wait(); err == nil || !strings.Contains(second.log.String(), "another lensd is using") {
			t.Errorf("%s: got %v\n%s", name, err, second.log)
		}
	}
	l.stop(t)
	l = start(t, first)
	l.waitForLog(t, "lensd started")
}

// Every thread is checked, because on Linux each has its own priority.
func TestRunsAtTheLowestPriority(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	l := start(t, p)
	p.putMessage(t, newID(0, 0))
	l.waitFor(t, status{Stored: 1})
	threads, err := filepath.Glob(fmt.Sprintf("/proc/%d/task/*/stat", l.Process.Pid))
	if err != nil || len(threads) == 0 {
		t.Fatalf("no threads: %v", err)
	}
	for _, thread := range threads {
		data, err := os.ReadFile(thread)
		if err != nil {
			continue // it has ended
		}
		// The 19th field. The second is a name in brackets that can hold spaces, so counting starts after it.
		_, rest, _ := strings.Cut(string(data), ") ")
		if got := strings.Fields(rest)[16]; got != "19" {
			t.Errorf("%s: priority %s", thread, got)
		}
	}
}

func TestStatusPageIsOnlyForThisServer(t *testing.T) {
	t.Parallel()
	l := start(t, newPlace(t))
	l.waitFor(t, status{})
	port := strings.TrimSuffix(strings.TrimPrefix(statusURL.FindString(l.log.String()), "http://127.0.0.1:"), "/status")
	// All of 127.0.0.0/8 is this machine, so another address there shows what it listens on.
	if conn, err := net.DialTimeout("tcp", "127.0.0.2:"+port, time.Second); err == nil {
		conn.Close()
		t.Error("it listens on more than 127.0.0.1")
	}
}

func TestStoresWithoutAStatusPage(t *testing.T) {
	t.Parallel()
	taken, err := net.Listen("tcp4", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer taken.Close()
	p := newPlace(t)
	l := start(t, p, "-port", fmt.Sprint(taken.Addr().(*net.TCPAddr).Port))
	l.waitForLog(t, "no status page")
	id := newID(0, 0)
	p.putMessage(t, id)
	eventually(t, func() bool {
		entries, err := os.ReadDir(p.inbox)
		return err == nil && len(entries) == 0
	}, l.log.String)
	l.stop(t)
	checkEachOnce(t, p, []string{id})
}

func TestUnwritableInbox(t *testing.T) {
	t.Parallel()
	if os.Getuid() == 0 {
		t.Skip("root can write to every folder")
	}
	p := newPlace(t)
	id := newID(0, 0)
	p.putMessage(t, id)
	if err := os.Chmod(p.inbox, 0o500); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { os.Chmod(p.inbox, 0o700) })

	l := start(t, p)
	l.waitForLog(t, "permission denied")
	l.waitFor(t, status{})
	if err := os.Chmod(p.inbox, 0o700); err != nil {
		t.Fatal(err)
	}
	l.waitFor(t, status{Stored: 1})
	l.stop(t)
	checkEachOnce(t, p, []string{id})
}

func TestOldMessagesAreDeleted(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	l := start(t, p)
	p.putMessage(t, newID(0, 0))
	l.waitFor(t, status{Stored: 1})
	l.stop(t)

	l = start(t, p, "-keep", "1ms")
	l.waitFor(t, status{Stored: 1}) // the count is of all time
	time.Sleep(200 * time.Millisecond)
	l.stop(t)
	if left := storedTimes(t, p); len(left) != 0 {
		t.Errorf("still there: %v", left)
	}
}
