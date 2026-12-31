package main

import (
	"math/rand/v2"
	"os"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"
)

// Several writers never stop writing while lensd is killed at random moments and started again.
func TestKilledAtAnyMoment(t *testing.T) {
	t.Parallel()
	const rounds, writers = 60, 4
	p := newPlace(t)
	var end atomic.Bool
	var writing sync.WaitGroup
	var written [writers]written
	for w := range writers {
		writing.Go(func() { written[w] = p.keepWriting(t, w, &end) })
	}

	halfWay := 0 // kills that left a file which was taken away and not finished
	for round := range rounds {
		l := start(t, p)
		// Every second kill comes just after a file was taken away, when most can go wrong. The others
		// come at any time, also when there is nothing to do.
		wait := rand.IntN(150_000)
		if round%2 == 0 {
			for end := time.Now().Add(time.Second); !p.hasTakenFile(t) && time.Now().Before(end); {
			}
			wait = rand.IntN(3_000)
		} else {
			l.waitForLog(t, "lensd started")
		}
		time.Sleep(time.Duration(wait) * time.Microsecond)
		l.kill(t)
		if p.hasTakenFile(t) {
			halfWay++
		}
	}
	end.Store(true)
	writing.Wait()

	var ids []string
	var want status
	for _, w := range written {
		ids = append(ids, w.ids...)
		want.Refused += w.cutOff
		want.Dropped += w.dropped
		want.DroppedErrors += w.dropped
	}
	want.Stored = int64(len(ids))
	l := start(t, p)
	l.waitFor(t, want)
	l.stop(t)
	checkEachOnce(t, p, ids)
	t.Logf("%d kills, %d of them half-way through a file; %+v", rounds, halfWay, want)
	if halfWay == 0 {
		t.Error("no kill came while a file was being read, so this proves nothing")
	}
}

type written struct {
	ids             []string
	cutOff, dropped int64
}

func (p place) keepWriting(t *testing.T, writer int, end *atomic.Bool) (w written) {
	for n := 0; !end.Load(); n++ {
		id := newID(writer, n)
		text := "\n" + message(id) + "\n"
		if n%50 == 7 {
			text += "\n" + message(id)[:100]
			w.cutOff++
		}
		if err := p.put(inboxFile, text); err != nil {
			t.Error(err)
			return w
		}
		w.ids = append(w.ids, id)
		if n%20 == 3 {
			if err := p.put(droppedFile, "me"); err != nil {
				t.Error(err)
				return w
			}
			w.dropped++
		}
		time.Sleep(time.Duration(rand.IntN(20)) * time.Millisecond)
	}
	return w
}

func (p place) hasTakenFile(t *testing.T) bool {
	t.Helper()
	entries, err := os.ReadDir(p.inbox)
	if err != nil {
		t.Fatal(err)
	}
	for _, entry := range entries {
		if strings.Contains(entry.Name(), ".taken-") {
			return true
		}
	}
	return false
}
