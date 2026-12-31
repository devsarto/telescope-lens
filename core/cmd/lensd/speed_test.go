package main

import (
	"fmt"
	"os"
	"strings"
	"testing"
	"time"
)

// TestSpeed measures and does not judge. It wants a quiet machine:
//
//	LENS_TEST_SPEED=1 go test -count=1 -v -run TestSpeed ./cmd/lensd
//
// The files go in $TMPDIR: point that at a real disk when /tmp is in memory.
func TestSpeed(t *testing.T) {
	if os.Getenv("LENS_TEST_SPEED") == "" {
		t.Skip("only when LENS_TEST_SPEED is set")
	}
	idle := start(t, newPlace(t))
	time.Sleep(10 * time.Second)
	memory := peakMemory(t, idle)
	idle.stop(t)
	t.Logf("10 s without messages, starting included: %v user, %v system, %s at most",
		idle.ProcessState.UserTime(), idle.ProcessState.SystemTime(), memory)
	t.Logf("20,000 waiting in one file: %s", measure(t, 20_000, 0))
	t.Logf("3,000 written one by one:   %s", measure(t, 3_000, 5*time.Millisecond))
}

func measure(t *testing.T, count int, pause time.Duration) string {
	t.Helper()
	p := newPlace(t)
	var all strings.Builder
	for n := range count {
		all.WriteString("\n" + message(newID(0, n)) + "\n")
	}
	if pause == 0 {
		if err := p.put(inboxFile, all.String()); err != nil {
			t.Fatal(err)
		}
	}
	began := time.Now()
	l := start(t, p)
	if pause > 0 {
		for n := range count {
			p.putMessage(t, newID(0, n))
			time.Sleep(pause)
		}
	}
	l.waitFor(t, status{Stored: int64(count)})
	took := time.Since(began)
	memory := peakMemory(t, l)
	l.stop(t)

	info, err := os.Stat(p.database)
	if err != nil {
		t.Fatal(err)
	}
	thousands := time.Duration(count / 1000)
	return fmt.Sprintf("%.0f messages/s of %d bytes, %d bytes each in the database; CPU per 1,000: %v user, %v system; %s at most",
		float64(count)/took.Seconds(), all.Len()/count, info.Size()/int64(count),
		l.ProcessState.UserTime()/thousands, l.ProcessState.SystemTime()/thousands, memory)
}

// peakMemory asks the system while the program runs. What Wait returns includes this test's own peak.
func peakMemory(t *testing.T, l *lensd) string {
	t.Helper()
	data, err := os.ReadFile(fmt.Sprintf("/proc/%d/status", l.Process.Pid))
	if err != nil {
		t.Fatal(err)
	}
	_, rest, _ := strings.Cut(string(data), "VmHWM:")
	peak, _, _ := strings.Cut(rest, "\n")
	return strings.TrimSpace(peak)
}
