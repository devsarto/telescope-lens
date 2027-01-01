package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/pipeline"
)

func TestVersion(t *testing.T) {
	t.Parallel()
	l := start(t, newPlace(t), "-version")
	if err := l.waitForEnd(t); err != nil || l.log.String() != "lensd dev\n" {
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
		if err := second.waitForEnd(t); err == nil || !strings.Contains(second.log.String(), "another lensd is using") {
			t.Errorf("%s: got %v\n%s", name, err, second.log)
		}
	}
	l.stop(t)
	l = start(t, first)
	l.waitForLog(t, "lensd started")
}

// Whoever reads the output of what started lensd waits until nobody has it open any more. There are more than nine
// files, because a shell may not be able to close those.
func TestKeepsNothingOfWhatStartedIt(t *testing.T) {
	t.Parallel()
	read, write, err := os.Pipe()
	if err != nil {
		t.Fatal(err)
	}
	defer read.Close()
	l := prepare(newPlace(t))
	for range 12 {
		l.ExtraFiles = append(l.ExtraFiles, write)
	}
	l.begin(t)
	write.Close()
	if err := read.SetReadDeadline(time.Now().Add(10 * time.Second)); err != nil {
		t.Fatal(err)
	}
	if _, err := read.Read(make([]byte, 1)); err != io.EOF {
		t.Errorf("the pipe is still open: %v", err)
	}
	l.waitFor(t, status{})
	l.stop(t)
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

func TestStatusIsReadToTheEndForAClientThatLeft(t *testing.T) {
	p := newPlace(t)
	store, err := db.Open(p.database)
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	file, err := db.Watch(p.database, 0, 1<<30)
	if err != nil {
		t.Fatal(err)
	}
	pipe := pipeline.New(store, file, slog.New(slog.DiscardHandler))
	left, leave := context.WithCancel(t.Context())
	leave()
	answer := httptest.NewRecorder()
	statusPage{file: file, pipe: pipe, parts: []counts{pipe.Counts}}.write(answer, httptest.NewRequestWithContext(left, "GET", "/status", nil))
	if answer.Code != 200 {
		t.Errorf("got %d %s", answer.Code, answer.Body)
	}
}

// A query that is stopped half-way makes the driver close the connection, and with it goes the -wal file.
func TestClientsThatLeaveTheStatusPage(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	l := start(t, p)
	l.waitFor(t, status{})
	before, err := os.Stat(p.database + "-wal")
	if err != nil {
		t.Fatal(err)
	}
	address := strings.TrimSuffix(strings.TrimPrefix(statusURL.FindString(l.log.String()), "http://"), "/status")
	var clients sync.WaitGroup
	for client := range 8 {
		clients.Go(func() {
			for n := range 100 {
				conn, err := net.Dial("tcp", address)
				if err != nil {
					t.Error(err)
					return
				}
				fmt.Fprint(conn, "GET /status HTTP/1.1\r\nHost: localhost\r\n\r\n")
				time.Sleep(time.Duration((n*8+client)%500) * time.Microsecond) // any moment of the answer
				conn.Close()
				// Wait for one answer. With hundreds in the queue the time limit of the page would stop a query, which closes the
				// connection too, and is not what this is about.
				if _, err := l.status(); err != nil {
					t.Error(err)
					return
				}
			}
		})
	}
	clients.Wait()
	p.putMessage(t, newID(0, 0))
	l.waitFor(t, status{Stored: 1})
	if after, err := os.Stat(p.database + "-wal"); err != nil || !os.SameFile(before, after) {
		t.Errorf("the connection was closed: the -wal file is another one %v", err)
	}
	l.stop(t)
}

func TestStatusPageRefusesOtherNames(t *testing.T) {
	t.Parallel()
	l := start(t, newPlace(t))
	l.waitFor(t, status{})
	for host, want := range map[string]int{
		"127.0.0.1": 200, "localhost": 200, "localhost:4870": 200, "lens.example.com": 403, "127.0.0.1.example.com:4870": 403,
	} {
		request, err := http.NewRequest("GET", statusURL.FindString(l.log.String()), nil)
		if err != nil {
			t.Fatal(err)
		}
		request.Host = host
		answer, err := http.DefaultClient.Do(request)
		if err != nil {
			t.Fatal(err)
		}
		answer.Body.Close()
		if answer.StatusCode != want {
			t.Errorf("%s: got %d, want %d", host, answer.StatusCode, want)
		}
	}
}

// The files are taken from under the running program. It has to stop, and what is written from then on
// has to be in the new database.
func TestFilesDeletedWhileRunning(t *testing.T) {
	t.Parallel()
	for name, remove := range map[string]func(p place) error{
		"database": func(p place) error {
			return errors.Join(os.Remove(p.database), os.Remove(p.database+"-wal"), os.Remove(p.database+"-shm"))
		},
		"lock":         func(p place) error { return os.Remove(p.database + ".lock") },
		"inbox folder": func(p place) error { return os.RemoveAll(p.inbox) },
		"everything":   func(p place) error { return os.RemoveAll(filepath.Dir(p.inbox)) },
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			p := newPlace(t)
			l := start(t, p)
			p.putMessage(t, newID(0, 0))
			l.waitFor(t, status{Stored: 1})
			if err := remove(p); err != nil {
				t.Fatal(err)
			}
			if err := os.MkdirAll(p.inbox, 0o700); err != nil {
				t.Fatal(err)
			}
			var ids []string
			for n := range 20 {
				ids = append(ids, newID(1, n))
				p.putMessage(t, ids[n])
				time.Sleep(50 * time.Millisecond)
			}
			if err := l.waitForEnd(t); err == nil || !strings.Contains(l.log.String(), "deleted or replaced") {
				t.Errorf("got %v\n%s", err, l.log)
			}

			l = start(t, p)
			l.waitForLog(t, "lensd started") // the inbox can be empty already, and a stop before this kills it
			l.eventually(t, func() bool {
				entries, err := os.ReadDir(p.inbox)
				return err == nil && len(entries) == 0
			}, func() string { return "messages are still in the inbox" })
			l.stop(t)
			times := storedTimes(t, p)
			for _, id := range ids {
				if times[id] != 1 {
					t.Errorf("message %s is stored %d times", id, times[id])
				}
			}
		})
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
	l.eventually(t, func() bool {
		entries, err := os.ReadDir(p.inbox)
		return err == nil && len(entries) == 0
	}, func() string { return "messages are still in the inbox" })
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
	l.waitForPage(t, "waiting", "no permission for the inbox")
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
	l.eventually(t, func() bool { return p.read(t, "SELECT count(*) FROM events WHERE kind <> 'occurrence'") == 0 }, func() string { return "it is still there" })
	l.stop(t)
}
