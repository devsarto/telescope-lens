package main

import (
	"fmt"
	"io"
	"net/http"
	"path/filepath"
	"slices"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"lensd/internal/s3/s3test"
)

// missNight sets an hour that is half a day away, and was missed half a day ago: one copy is due at the next start.
func (p place) missNight(t *testing.T, keep int) {
	t.Helper()
	p.change(t, "DELETE FROM state WHERE key = 'backup.history'", fmt.Sprintf(`UPDATE state SET value = '{"at":"%s","zone":"UTC","keep":%d,"since":1}' WHERE key = 'backup.plan'`,
		time.Now().UTC().Add(12*time.Hour).Format("15:04"), keep))
}

func (p place) history(t *testing.T, name string) int64 {
	t.Helper()
	return p.read(t, "SELECT coalesce((SELECT value ->> ? FROM state WHERE key = 'backup.history'), 0)", "$."+name)
}

// fillFolder puts copies of other days and files of others in the storage.
func fillFolder(server *s3test.Server, copies int) (ours, others []string) {
	for n := range copies {
		name := "lensd-" + time.Now().UTC().AddDate(0, 0, n-copies).Format("20060102T150405Z") + "-abcdefgh.backup"
		ours, others = append(ours, "shop/"+name), append(others, "shop/"+name+".txt", "other/"+name)
	}
	for _, name := range slices.Concat(ours, others) {
		server.SetFile(name, []byte("x"))
	}
	return ours, others
}

func missing(server *s3test.Server, files []string) (gone int) {
	there := server.Files()
	for _, name := range files {
		if !slices.Contains(there, name) {
			gone++
		}
	}
	return gone
}

func (p place) noFilesLeft(t *testing.T) {
	t.Helper()
	if left, _ := filepath.Glob(filepath.Join(filepath.Dir(p.database), ".lensd-backup-*")); len(left) > 0 {
		t.Errorf("left %v", left)
	}
}

// The hour passed while lensd was off: one copy is made after the start, and none after the next one. It can be restored.
func TestAMissedNight(t *testing.T) {
	t.Parallel()
	p, server := newPlace(t), s3test.Start(t)
	p.change(t) // there is a database now
	recovery := p.setBackup(t, server)
	p.missNight(t, 3)
	for n := range 3 {
		l := start(t, p)
		p.putMessage(t, newID(0, n))
		l.waitFor(t, status{Stored: int64(n + 1)})
		l.eventually(t, func() bool { return p.history(t, "good") > 0 }, func() string { return l.log.String() })
		l.stop(t)
		if files := server.Files(); len(files) != 1 {
			t.Fatalf("there is %v", files)
		}
	}
	lost := newPlace(t)
	runCommand(t, storageLines(server)+recovery+"\n", "restore", "-db", lost.database)
	lost.checkOneMoment(t)

	// The restored server has the same plan, and stays away from the folder.
	lost.change(t, "UPDATE state SET value = json_set(value, '$.since', 1) WHERE key = 'backup.plan'")
	server.SetBefore(func(_ http.ResponseWriter, r *http.Request) bool {
		if r.Method != "GET" && r.Method != "HEAD" {
			t.Errorf("the restored server sent %s %s", r.Method, r.URL)
		}
		return false
	})
	l := start(t, lost)
	lost.putMessage(t, newID(1, 0))
	l.waitFor(t, status{Stored: lost.read(t, "SELECT coalesce((SELECT value FROM state WHERE key = 'count.stored'), 0)") + 1})
	if log := l.log.String(); !strings.Contains(log, "restored from a copy") {
		t.Errorf("the log does not say why no copy is made:\n%s", log)
	}
	l.stop(t)
}

// lensd is killed while the night sends its copy, and each time begins again only after the pause.
func TestKilledInTheNight(t *testing.T) {
	t.Parallel()
	p, server := newPlace(t), s3test.Start(t)
	p.addLoad(t)
	p.setBackup(t, server)
	p.missNight(t, 3)
	for _, part := range []string{"1", "2"} {
		reached := make(chan bool, 10)
		server.SetBefore(func(_ http.ResponseWriter, r *http.Request) bool {
			if r.URL.Query().Get("partNumber") != part {
				return false
			}
			_, _ = io.Copy(io.Discard, r.Body)
			reached <- true
			<-r.Context().Done()
			return true
		})
		l := start(t, p)
		<-reached
		l.kill(t)
		server.SetBefore(nil)
		if len(server.Files()) != 0 || p.history(t, "good") != 0 || p.history(t, "tries") == 0 {
			t.Errorf("there is %v, and %d tries are noted", server.Files(), p.history(t, "tries"))
		}
		l = start(t, p)
		p.putMessage(t, newID(0, int(part[0]-'1')))
		l.waitFor(t, status{Stored: int64(part[0] - '0')})
		l.stop(t)
		if len(server.Files()) != 0 {
			t.Error("it was tried again at once")
		}
		p.change(t, "UPDATE state SET value = json_set(value, '$.tried', 1) WHERE key = 'backup.history'") // the pause is over
	}
	if server.Unfinished() == 0 {
		t.Error("no upload was cut, so this proves nothing")
	}
	l := start(t, p)
	l.eventually(t, func() bool { return p.history(t, "good") > 0 }, func() string { return l.log.String() })
	l.stop(t)
	if len(server.Files()) != 1 || server.Unfinished() != 0 {
		t.Errorf("there is %v, and %d uploads are left", server.Files(), server.Unfinished())
	}
	p.noFilesLeft(t)
}

// Killed between two files that go: the good copies stay, what went is noted, and the next night does the rest.
func TestKilledWhileOldCopiesGo(t *testing.T) {
	t.Parallel()
	p, server := newPlace(t), s3test.Start(t)
	p.change(t) // there is a database now
	p.setBackup(t, server)
	ours, others := fillFolder(server, 40)
	p.missNight(t, 5)
	gone := 0
	for _, lost := range []bool{false, true, false} {
		reached := make(chan bool, 100)
		var deleted atomic.Int64
		hang := func(r *http.Request) bool {
			if r.Method == "DELETE" && strings.Contains(r.URL.Path, "/lensd-20") {
				deleted.Add(1)
			}
			if deleted.Load() < 6 {
				return false
			}
			select {
			case reached <- true:
			default:
			}
			return true
		}
		if lost { // it was done, and the answer does not arrive
			server.SetLost(hang)
		} else {
			server.SetBefore(func(_ http.ResponseWriter, r *http.Request) bool {
				if hang(r) {
					<-r.Context().Done()
					return true
				}
				return false
			})
		}
		l := start(t, p)
		<-reached
		l.kill(t)
		server.SetLost(nil)
		server.SetBefore(nil)
		now := missing(server, ours)
		if now < gone+5 || now > gone+6 || missing(server, ours[len(ours)-4:]) != 0 || missing(server, others) != 0 {
			t.Errorf("%d copies are gone after %d before, and there is %v", now, gone, server.Files())
		}
		gone = now
		if good := p.history(t, "good"); good == 0 || p.history(t, "deleted") < 5 {
			t.Errorf("the last good copy is of %d, and %d are noted as deleted", good, p.history(t, "deleted"))
		}
		p.missNight(t, 5)
	}
	l := start(t, p)
	l.eventually(t, func() bool { return len(server.Files()) == len(others)+5 }, func() string { return fmt.Sprint(server.Files(), l.log.String()) })
	l.stop(t)
	if missing(server, others) != 0 {
		t.Error("files of others are gone")
	}
}

// Who stops lensd does not wait for the storage, and nothing is left.
func TestStoppedInTheNight(t *testing.T) {
	t.Parallel()
	p, server := newPlace(t), s3test.Start(t)
	p.addLoad(t)
	p.setBackup(t, server)
	p.missNight(t, 3)
	reached := make(chan bool, 10)
	server.SetBefore(func(_ http.ResponseWriter, r *http.Request) bool {
		if r.URL.Query().Get("partNumber") != "2" {
			return false
		}
		_, _ = io.Copy(io.Discard, r.Body)
		reached <- true
		<-r.Context().Done()
		return true
	})
	l := start(t, p)
	<-reached
	l.stop(t) // it fails when that takes long
	if len(server.Files()) != 0 || server.Unfinished() != 0 || p.history(t, "failed") != 0 || p.history(t, "tries") != 0 {
		t.Errorf("there is %v, %d uploads are left, and %d tries are noted", server.Files(), server.Unfinished(), p.history(t, "tries"))
	}
	p.noFilesLeft(t)
}
