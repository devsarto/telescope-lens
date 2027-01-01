package main

import (
	"errors"
	"fmt"
	"io/fs"
	"math/rand/v2"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"lensd/internal/db"
)

const (
	smallest   = "64" // MB, the smallest limit
	smallestMB = 64
)

func (p place) size(t *testing.T) int64 {
	t.Helper()
	return sizeOf(t, p.database) + sizeOf(t, p.database+"-wal") + sizeOf(t, p.database+"-shm")
}

func sizeOf(t *testing.T, path string) int64 {
	t.Helper()
	info, err := os.Stat(path)
	if errors.Is(err, fs.ErrNotExist) {
		return 0
	}
	if err != nil {
		t.Fatal(err)
	}
	return info.Size()
}

// waitWithinLimit waits until everything is stored, and looks all the time at how large the database gets.
func (l *lensd) waitWithinLimit(t *testing.T, p place, stored int64) {
	t.Helper()
	var got status
	l.eventually(t, func() bool {
		if size := p.size(t); size > smallestMB<<20 {
			t.Fatalf("it takes %d bytes", size)
		}
		got, _ = l.status()
		if got.Unreachable {
			t.Fatal("the limit is said to be unreachable, and there is more to delete")
		}
		return got == status{Stored: stored}
	}, func() string { return fmt.Sprintf("status %+v, want %d stored", got, stored) })
}

// ordinary is a request without an error, of about 14 KB.
func ordinary(n int, time int64) string {
	before, rest, _ := strings.Cut(message(newID(0, n)), `"errors":[`)
	_, after, _ := strings.Cut(rest, `]}],`)
	before = strings.Replace(before, `"outcome":"failed","status":500`, `"outcome":"ok","status":200`, 1)
	before = strings.Replace(before, `"filter":`, `"text":"`+strings.Repeat("x", 10_000)+`","filter":`, 1)
	head, tail, _ := strings.Cut(before, `"time":`)
	_, tail, _ = strings.Cut(tail, ",")
	return fmt.Sprintf(`%s"time":%d,%s%s`, head, time, tail, after)
}

// More than fits. The oldest go, everything is counted, and the disk, which has little more room than the
// limit, is never the reason to wait.
func TestSizeLimitWithRequestsOnly(t *testing.T) {
	onSmallDisk(t, "84m", func(t *testing.T, disk string) {
		const count = 6000
		p := newPlace(t)
		p.database = filepath.Join(disk, "lens.sqlite")
		began := time.Now().Add(-time.Hour).UnixMilli()
		var all strings.Builder
		for n := range count {
			all.WriteString("\n" + ordinary(n, began+int64(n)) + "\n")
		}
		if err := p.put(inboxFile, all.String()); err != nil {
			t.Fatal(err)
		}
		l := start(t, p, "-reserve-mb", "16", "-max-db-mb", smallest)
		l.waitWithinLimit(t, p, count)
		if strings.Contains(l.log.String(), "disk is almost full") {
			t.Errorf("the disk was full before the limit was reached:\n%s", l.log)
		}
		l.stop(t)

		left := p.read(t, "SELECT count(*) FROM events")
		if left < count/10 || left > count*9/10 {
			t.Errorf("%d of %d are left", left, count)
		}
		if first := p.read(t, "SELECT min(time) FROM events"); first != began+count-left {
			t.Errorf("the oldest left is number %d, and %d are left: not the oldest were deleted", first-began, left)
		}
		if n := p.read(t, "SELECT sum(count) FROM metrics WHERE kind = 'request'"); n != count {
			t.Errorf("%d are counted, want %d", n, count)
		}
	})
}

func TestSizeLimitWithErrorsOnly(t *testing.T) {
	t.Parallel()
	const issues, times = 100, 35 // 70 MB, and fewer than the number that is kept of each issue
	p := newPlace(t)
	began := time.Now().Add(-time.Hour).UnixMilli()
	frames := strings.Repeat(`{"file":"src/`+strings.Repeat("x", 170)+`"},`, 99) + `{"file":"src/main.x"}`
	var all strings.Builder
	for n := range issues * times {
		// One after the other, so that the first issues have nothing but old ones.
		fmt.Fprintf(&all, `{"v":1,"id":"%s","kind":"error","time":%d,"app":{"sdk":{"name":"lens-test","version":"1"}},"errors":[{"class":"Failure%d","frames":[%s]}]}`+"\n",
			newID(0, n), began+int64(n), n/times, frames)
	}
	if err := p.put(inboxFile, all.String()); err != nil {
		t.Fatal(err)
	}
	l := start(t, p, "-max-db-mb", smallest)
	l.waitWithinLimit(t, p, issues*times)
	l.stop(t)
	if n := p.read(t, "SELECT count(*) FROM issues WHERE count = ?", times); n != issues {
		t.Errorf("%d issues have the right count, want %d", n, issues)
	}
	checkNewestIsThere(t, p)
	if left := p.read(t, "SELECT count(*) FROM events"); left < issues || left > issues*times*9/10 {
		t.Errorf("%d are left", left)
	}
}

func checkNewestIsThere(t *testing.T, p place) {
	t.Helper()
	if n := p.read(t, "SELECT count(*) FROM issues WHERE last_seen IS NOT (SELECT max(time) FROM events WHERE issue_id = issues.id)"); n != 0 {
		t.Errorf("%d issues have lost their newest error", n)
	}
}

// numbersOf makes hours of numbers for a kind, ending at a time, each with names whose key is 800 bytes: with 1,000, SQLite takes 4 KB more for each.
func numbersOf(kind string, hours, names int, end time.Time) string {
	last := end.UnixMilli() / 3_600_000 * 3_600_000
	return fmt.Sprintf(`WITH RECURSIVE h (h) AS (SELECT 0 UNION ALL SELECT h + 1 FROM h WHERE h < %d), n (n) AS (SELECT 0 UNION ALL SELECT n + 1 FROM n WHERE n < %d)
		INSERT INTO metrics (kind, hour, key, count, failed, total_ms, max_ms) SELECT '%s', %d - h * 3600000, printf('%%d %%.800c', n, 'x'), h + n, h, h * 2, h FROM h, n`,
		hours-1, names-1, kind, last)
}

// The numbers always stay, so there is nothing to delete, and storing must go on all the same.
func TestSizeLimitWithNumbersOnly(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	p.change(t, numbersOf("query", 500, 130, time.Now().Add(-time.Hour)))
	before := p.read(t, "SELECT sum(count) FROM metrics")
	l := start(t, p, "-max-db-mb", smallest)
	l.waitForLog(t, "-max-db-mb")
	l.waitForPage(t, "db_limit_unreachable", true)
	const count = 3000 // more than is let in before the next deleting
	var all strings.Builder
	for n := range count {
		all.WriteString(ordinary(n, time.Now().UnixMilli()) + "\n")
	}
	if err := p.put(inboxFile, all.String()); err != nil {
		t.Fatal(err)
	}
	l.waitFor(t, status{Stored: count, Unreachable: true})
	l.stop(t)
	if after := p.read(t, "SELECT sum(count) FROM metrics WHERE key LIKE '%xxxx'"); after != before {
		t.Errorf("counted %d before and %d after", before, after)
	}
}

// seedMessages makes requests of 9 KB, and seedErrors issues that all have the same number of errors.
func seedMessages(count int, begin time.Time) string {
	return fmt.Sprintf(`WITH RECURSIVE n (n) AS (SELECT 0 UNION ALL SELECT n + 1 FROM n WHERE n < %d)
		INSERT INTO events (kind, message_id, time, data) SELECT 'request', 'old' || n, %d + n, printf('%%.9000c', 'x') FROM n`, count-1, begin.UnixMilli())
}

func seedErrors(issues, times int, begin time.Time) string {
	return fmt.Sprintf(`WITH RECURSIVE n (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM n WHERE n < %d)
		INSERT INTO issues (id, fingerprint, spot, class, message, place, count, first_seen, last_seen)
			SELECT 1000000 + n, 'old' || n, 'old' || n, 'Old', '', '', %d, %d, %d + n FROM n;
		WITH RECURSIVE n (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM n WHERE n < %[1]d), i (i) AS (SELECT 0 UNION ALL SELECT i + 1 FROM i WHERE i < %[2]d - 1)
		INSERT INTO events (kind, message_id, issue_id, time, data) SELECT 'occurrence', 'old' || n, 1000000 + n, %[3]d + n - i, printf('%%.9000c', 'x') FROM n, i`,
		issues, times, begin.UnixMilli(), begin.UnixMilli())
}

// The limit is set, or made lower, when there is far more already. Requests go first: no error does here.
func TestLimitUnderWhatIsThere(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	const oldErrors = 10 * 20 // older than the requests
	p.change(t, seedMessages(16_000, time.Now().Add(-time.Hour)), seedErrors(10, 20, time.Now().Add(-2*time.Hour)))
	if size := p.size(t); size < 2*smallestMB<<20 {
		t.Fatalf("only %d bytes, so this proves nothing", size)
	}
	l := start(t, p, "-max-db-mb", smallest)
	var ids []string
	for n := range 200 {
		ids = append(ids, newID(0, n))
		p.putMessage(t, ids[n])
	}
	l.waitFor(t, status{Stored: int64(len(ids))})
	l.eventually(t, func() bool { return p.size(t) < smallestMB<<20*3/4 }, func() string { return "it is still too large" })
	l.waitForPage(t, "waiting", "")
	if l.page(t)["db_limit_unreachable"] != false {
		t.Error("there is more to delete")
	}
	l.stop(t)
	if n := p.read(t, "SELECT count(*) FROM events WHERE message_id LIKE 'old%' AND kind = 'occurrence'"); n != oldErrors {
		t.Errorf("%d old errors are left, want all %d: requests go first", n, oldErrors)
	}
	if n := p.read(t, "SELECT count(*) FROM events WHERE message_id LIKE 'old%' AND kind = 'request'"); n == 0 {
		t.Error("every old request was deleted, so this proves nothing")
	}
	for _, id := range ids {
		if n := p.read(t, "SELECT count(*) FROM events WHERE kind = 'request' AND message_id = ?", id); n != 1 {
			t.Errorf("message %s is there %d times", id, n)
		}
	}
}

// Killed again and again while hours are added to their days, and while too much is deleted. Nothing may be
// counted twice or get lost.
func TestKilledWhileMakingRoom(t *testing.T) {
	t.Parallel()
	const hours, names, issues, times = 24 * 40, 10, 60, 50
	p := newPlace(t)
	p.change(t,
		numbersOf("job", hours, names, time.Now()), // 8 MB, of which 9 or 10 days are old enough
		seedMessages(4000, time.Now().Add(-time.Hour)),
		seedErrors(issues, times, time.Now().Add(-time.Hour)))
	numbers := func() (all [3]int64) {
		for i, column := range []string{"count", "failed", "CAST(total_ms AS INTEGER)"} {
			all[i] = p.read(t, "SELECT sum("+column+") FROM metrics WHERE kind = 'job'")
		}
		return all
	}
	want := numbers()

	var end atomic.Bool
	var writing sync.WaitGroup
	var written [1]written
	writing.Go(func() { written[0] = p.keepWriting(t, 0, &end) })

	const daysUntil = "SELECT coalesce((SELECT value FROM state WHERE key = 'metric.days_until'), 0)"
	const old = "SELECT count(*) FROM events WHERE message_id > 'old' AND message_id < 'ole'"
	adding, deleting := 0, 0 // kills that came after some steps, and before the last
	until, left := p.read(t, daysUntil), p.read(t, old)
	allAdded := time.Now().UTC().Truncate(24*time.Hour).AddDate(0, 0, -30).UnixMilli()
	for round := 0; round < 200 && (until < allAdded || p.size(t) > 40<<20); round++ { // deleting begins over 40 MB
		l := start(t, p, "-max-db-mb", smallest)
		l.waitForLog(t, "lensd started")
		// Any moment. On a slow machine nothing is done so soon, so it gets longer each time: fast enough to come to the
		// deleting before the last round.
		time.Sleep(time.Duration(rand.IntN(20_000+10_000*round)) * time.Microsecond)
		l.kill(t)
		if n := p.read(t, daysUntil); n > until {
			until, adding = n, adding+1
		}
		if n := p.read(t, old); n < left {
			left, deleting = n, deleting+1
		}
	}
	end.Store(true)
	writing.Wait()
	if adding < 2 || deleting < 2 { // one of each can have come after the last step
		t.Errorf("%d kills while adding hours, %d while deleting: this proves nothing", adding, deleting)
	}

	l := start(t, p, "-max-db-mb", smallest)
	w := written[0]
	l.waitFor(t, status{Stored: int64(len(w.ids)), Refused: w.cutOff, Dropped: w.dropped, DroppedErrors: w.dropped})
	l.eventually(t, func() bool { return p.size(t) < smallestMB<<20*3/4 }, func() string { return "it is still too large" })
	l.stop(t)

	if got := numbers(); got != want {
		t.Errorf("the numbers were %v and are %v", want, got)
	}
	if n := p.read(t, "SELECT count(*) FROM metrics WHERE kind = 'job' AND max_ms <> (SELECT max(max_ms) FROM metrics AS m WHERE m.kind = 'job' AND m.hour = metrics.hour)"); n != 0 {
		t.Errorf("%d rows have a wrong longest run", n)
	}
	if n := p.read(t, "SELECT count(*) FROM issues WHERE class = 'Old' AND count = ?", times); n != issues {
		t.Errorf("%d old issues have the right count, want %d", n, issues)
	}
	checkNewestIsThere(t, p)
	checkNumbers(t, p, written[:], issues)
	storedTimes(t, p) // checks that the file is in order
	t.Logf("%d kills while adding hours, %d while deleting", adding, deleting)
}

// beginReading reads the database as a shell or a backup does, until the returned function is called.
func (p place) beginReading(t *testing.T) (end func()) {
	t.Helper()
	other, err := db.Open(p.database)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { other.Close() })
	rows, err := other.Query("SELECT id FROM events")
	if err != nil || !rows.Next() {
		t.Fatal(err)
	}
	return func() {
		if err := rows.Close(); err != nil {
			t.Fatal(err)
		}
	}
}

// A shell or a backup that reads the database keeps its files from getting smaller. The limit holds all the same,
// and what waits in the inbox is stored afterwards.
func TestAnotherProgramReads(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	p.change(t, seedMessages(2000, time.Now().Add(-time.Hour)))
	l := start(t, p, "-max-db-mb", smallest)
	l.waitFor(t, status{})
	endFirst := p.beginReading(t)

	const count = 6000
	var all strings.Builder
	for n := range count {
		all.WriteString(ordinary(n, time.Now().UnixMilli()) + "\n")
	}
	if err := p.put(inboxFile, all.String()); err != nil {
		t.Fatal(err)
	}
	l.waitForPage(t, "waiting", "size limit")
	l.waitForLog(t, "another program is reading")
	before := sizeOf(t, p.database)
	l.staysWithinLimit(t, p)

	// When the first ends, the -wal file is moved into the database. While a second reads it cannot get shorter after
	// that, so all of it is there twice, and for long enough to be seen.
	endSecond := p.beginReading(t)
	endFirst()
	l.staysWithinLimit(t, p)
	if after := sizeOf(t, p.database); after <= before {
		t.Errorf("the database had %d bytes and has %d: nothing was moved into it, so this proves nothing", before, after)
	}
	endSecond()
	l.waitWithinLimit(t, p, count)
	l.waitForPage(t, "waiting", "")
	l.stop(t)
}

// staysWithinLimit looks for some seconds while storing waits for another program.
func (l *lensd) staysWithinLimit(t *testing.T, p place) {
	t.Helper()
	for end := time.Now().Add(5 * time.Second); time.Now().Before(end); time.Sleep(10 * time.Millisecond) {
		page := l.page(t)
		if size := p.size(t); size > smallestMB<<20 || page["waiting"] != "size limit" || page["db_limit_unreachable"] != false {
			t.Fatalf("it takes %d bytes, status %v", size, page)
		}
	}
}

func TestStatusSaysWhyStoringWaits(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	l := start(t, p)
	l.waitFor(t, status{})
	page := l.page(t)
	if size, _ := page["db_bytes"].(float64); page["waiting"] != "" || page["waiting_since"] != nil || size <= 0 || page["db_max_bytes"] != float64(1<<30) || page["db_limit_unreachable"] != false {
		t.Errorf("status %v", page)
	}

	// Another program keeps the database to itself.
	other, err := db.Open(p.database)
	if err != nil {
		t.Fatal(err)
	}
	defer other.Close()
	tx, err := other.Begin()
	if err != nil {
		t.Fatal(err)
	}
	defer tx.Rollback()
	began := time.Now()
	p.putMessage(t, newID(0, 0))
	l.waitForPage(t, "waiting", "database not usable")
	text, _ := l.page(t)["waiting_since"].(string)
	if since, err := time.Parse(time.RFC3339, text); err != nil || since.Before(began.Add(-time.Second)) || since.After(time.Now()) {
		t.Errorf("since %q %v", text, err)
	}
	if err := tx.Rollback(); err != nil {
		t.Fatal(err)
	}
	l.waitFor(t, status{Stored: 1})
	l.waitForPage(t, "waiting", "")
}
