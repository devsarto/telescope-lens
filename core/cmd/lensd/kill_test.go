package main

import (
	"fmt"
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
	checkNumbers(t, p, written[:], 0)
	checkOccurrences(t, p)
	t.Logf("%d kills, %d of them half-way through a file; %+v", rounds, halfWay, want)
	if halfWay == 0 {
		t.Error("no kill came while a file was being read, so this proves nothing")
	}
}

type written struct {
	ids             []string
	cutOff, dropped int64
	ofCause         [causes]int64
}

func (p place) keepWriting(t *testing.T, writer int, end *atomic.Bool) (w written) {
	for n := 0; !end.Load() || n < causes*texts; n++ { // checkNumbers wants each text once
		id := newID(writer, n)
		text := "\n" + messageOfCause(id, n%causes, n/causes%texts) + "\n"
		if n%50 == 7 {
			text += "\n" + message(id)[:100]
			w.cutOff++
		}
		if err := p.put(inboxFile, text); err != nil {
			t.Error(err)
			return w
		}
		w.ids = append(w.ids, id)
		w.ofCause[n%causes]++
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

// causes is how many different routes and errors the messages have.
const causes = 5

// texts is how many different messages the first cause has, all from one function: more than get an issue of
// their own.
const texts = 25

func messageOfCause(id string, cause, text int) string {
	slug := ""
	if cause == 0 {
		slug = ": page " + string(rune('a'+text))
	}
	return strings.NewReplacer(
		"could not be loaded", "could not be loaded"+slug,
		"GET /orders/{id}", fmt.Sprintf("GET /orders/%d/{id}", cause),
		"RuntimeException", fmt.Sprintf("RuntimeException%d", cause),
	).Replace(message(id))
}

// checkNumbers compares what issue and metric counted with what was written. The durations in a message
// are 41.7 for the request, and 1.25 for each of its 15 statements, of which the n-th ran n times.
func checkNumbers(t *testing.T, p place, all []written, otherIssues int64) {
	t.Helper()
	check := func(what string, want int64, query string, values ...any) {
		t.Helper()
		if got := p.read(t, query, values...); got != want {
			t.Errorf("%s: got %d, want %d", what, got, want)
		}
	}
	var total int64
	for cause := range causes {
		var want int64
		for _, w := range all {
			want += w.ofCause[cause]
		}
		total += want
		class, name := fmt.Sprintf("RuntimeException%d", cause), fmt.Sprintf("GET /orders/%d/{id}", cause)
		check(class, want, "SELECT sum(count) FROM issues WHERE class = ?", class)
		check(name, want, "SELECT sum(count) FROM metrics WHERE kind = 'request' AND key = ?", name)
		check(name+", failed", want, "SELECT sum(failed) FROM metrics WHERE kind = 'request' AND key = ?", name)
		check(name+", total of 0.1 ms", 417*want, "SELECT CAST(round(sum(total_ms) * 10) AS INTEGER) FROM metrics WHERE kind = 'request' AND key = ?", name)
	}
	check("issues", causes-1+21+otherIssues, "SELECT count(*) FROM issues")
	check("mixed issues", 1, "SELECT count(*) FROM issues WHERE mixed")
	check("routes", causes, "SELECT count(DISTINCT key) FROM metrics WHERE kind = 'request'")
	for i := range 15 {
		check(fmt.Sprintf("statement %d", i), int64(i+1)*total, "SELECT sum(count) FROM metrics WHERE kind = 'query' AND instr(key, ?) > 0", fmt.Sprintf("orders_%d where", i))
	}
}

// checkOccurrences is for a database from which none were deleted because of their age or its size.
func checkOccurrences(t *testing.T, p place) {
	t.Helper()
	if n := p.read(t, "SELECT count(*) FROM issues WHERE min(count, 50) <> (SELECT count(*) FROM events WHERE issue_id = issues.id)"); n != 0 {
		t.Errorf("%d issues have not the occurrences they should have", n)
	}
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
