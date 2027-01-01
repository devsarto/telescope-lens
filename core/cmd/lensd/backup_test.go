package main

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"math/rand/v2"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/s3"
	"lensd/internal/s3/s3test"
)

// storageLines is what a person types to set up a storage.
func storageLines(server *s3test.Server) string {
	return strings.Join([]string{server.URL, s3test.Region, s3test.Bucket, "shop", s3test.KeyID, s3test.Secret}, "\n") + "\n"
}

// command prepares a command of lensd with a text on its input.
func command(input string, words ...string) (*exec.Cmd, *output) {
	cmd, out := exec.Command(os.Args[0], words...), &output{}
	cmd.Env = append(os.Environ(), actAsLensd+"=1")
	cmd.Stdin, cmd.Stdout, cmd.Stderr = strings.NewReader(input), out, out
	return cmd, out
}

func runCommand(t *testing.T, input string, words ...string) string {
	t.Helper()
	cmd, out := command(input, words...)
	if err := cmd.Run(); err != nil {
		t.Fatalf("%v: %v\n%s", words, err, out)
	}
	if strings.Contains(out.String(), s3test.Secret) {
		t.Errorf("%v shows the secret:\n%s", words, out)
	}
	return out.String()
}

func refused(t *testing.T, want, input string, words ...string) {
	t.Helper()
	cmd, out := command(input, words...)
	if err := cmd.Run(); err == nil || !strings.Contains(out.String(), want) || strings.Contains(out.String(), s3test.Secret) {
		t.Errorf("%v: %v, and not %q:\n%s", words, err, want, out)
	}
}

var (
	recoveryKey = regexp.MustCompile(`\b(?:[A-Z2-7]{4}-){7}[A-Z2-7]{4}\b`)
	copyName    = regexp.MustCompile(`lensd-\d{8}T\d{6}Z-[a-z2-7]{8}\.backup`)
)

// setBackup returns the recovery key. Copies are only made when a test asks for one.
func (p place) setBackup(t *testing.T, server *s3test.Server) string {
	t.Helper()
	out := runCommand(t, storageLines(server), "backup", "set", "-db", p.database)
	key := recoveryKey.FindString(out)
	if key == "" {
		t.Fatalf("no recovery key:\n%s", out)
	}
	p.change(t, `UPDATE state SET value = '{"keep":1000,"since":1}' WHERE key = 'backup.plan'`)
	return key
}

// addLoad makes a copy too large for one request. Hardly anything of it gets smaller.
func (p place) addLoad(t *testing.T) {
	t.Helper()
	p.change(t, `WITH RECURSIVE n (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM n WHERE n < 1100)
		INSERT INTO events (kind, message_id, time, data) SELECT 'load', n, unixepoch() * 1000, hex(randomblob(8192)) FROM n`)
}

// A lost server comes back with one command, and its alerts are sent again at once.
func TestALostServer(t *testing.T) {
	t.Parallel()
	p, h, server := newPlace(t), &hook{}, s3test.Start(t)
	l := startWithWebhook(t, p, h.serve(t))
	p.putError(t, newID(0, 0), "First")
	h.waitForNotices(t, l, 1)
	refused(t, "no storage is set up", "", "backup", "now", "-db", p.database)
	recovery := p.setBackup(t, server)
	p.change(t, `INSERT INTO state VALUES ('user.me@example.com', '{}'), ('session.1', '{"email":"me@example.com","ends":9e15}')`)
	first := copyName.FindString(runCommand(t, "", "backup", "now", "-db", p.database))
	p.putError(t, newID(0, 1), "Second")
	h.waitForNotices(t, l, 2)
	l.waitFor(t, status{Stored: 2})
	second := copyName.FindString(runCommand(t, "", "backup", "now", "-db", p.database))
	if out := runCommand(t, "", "backup", "list", "-db", p.database); !strings.Contains(out, first) || strings.Index(out, second) > strings.Index(out, first) {
		t.Errorf("listed\n%s", out)
	}
	l.stop(t)
	if text := l.log.String(); strings.Contains(text, s3test.Secret) || strings.Contains(text, recovery) {
		t.Errorf("a secret is in the log:\n%s", text)
	}

	input := storageLines(server) + recovery + "\n"
	for name, want := range map[string]int64{first: 1, second: 2} {
		lost := newPlace(t)
		out := runCommand(t, input, "restore", "-db", lost.database, name)
		if !strings.Contains(out, "Restored and checked") || strings.Contains(out, recovery) {
			t.Errorf("it said\n%s", out)
		}
		if n := lost.read(t, "SELECT count(*) FROM issues"); n != want {
			t.Errorf("%s has %d issues, want %d", name, n, want)
		}
		if n := lost.read(t, "SELECT count(*) FROM state WHERE key LIKE 'session.%'"); n != 0 || !strings.Contains(out, "log in again") {
			t.Errorf("%d sessions are there again, and it said\n%s", n, out)
		}
		if n := lost.read(t, "SELECT count(*) FROM state WHERE key LIKE 'user.%'"); n != 1 {
			t.Errorf("%d users are there, want 1", n)
		}
	}

	lost := newPlace(t)
	lost.database = filepath.Join(filepath.Dir(lost.database), "new folder", "lens.sqlite")
	runCommand(t, input, "restore", "-db", lost.database)
	refused(t, "is there already", input, "restore", "-db", lost.database)
	l = start(t, lost)
	l.waitFor(t, status{Stored: lost.read(t, "SELECT value FROM state WHERE key = 'count.stored'")})
	lost.putError(t, newID(0, 2), "Third")
	if got := h.waitForNotices(t, l, 3)[2]; got.Issues[0].Class != "Third" {
		t.Errorf("got %+v", got)
	}
	// Its settings came back too, and the old server can still be there.
	files := len(server.Files())
	refused(t, "was restored from a copy", "", "backup", "now", "-db", lost.database)
	if len(server.Files()) != files {
		t.Errorf("there is %v", server.Files())
	}
	if out := runCommand(t, storageLines(server), "backup", "set", "-db", lost.database); recoveryKey.MatchString(out) {
		t.Errorf("the key is another one now:\n%s", out)
	}
	runCommand(t, "", "backup", "now", "-db", lost.database)
}

func TestRestoreRefuses(t *testing.T) {
	t.Parallel()
	p, server := newPlace(t), s3test.Start(t)
	l := start(t, p)
	l.waitForLog(t, "lensd started")
	refused(t, "another lensd is using", "", "restore", "-db", p.database)
	recovery := p.setBackup(t, server)

	free := newPlace(t)
	refused(t, "there is no copy", storageLines(server)+recovery+"\n", "restore", "-db", free.database)
	runCommand(t, "", "backup", "now", "-db", p.database)
	refused(t, "no copy with this name", storageLines(server)+recovery+"\n", "restore", "-db", free.database, "wrong")
	refused(t, "the recovery key is not the one", storageLines(server)+strings.Repeat("ABCD", 8)+"\n", "restore", "-db", free.database)
	refused(t, "not a recovery key", storageLines(server)+"ABCD\n", "restore", "-db", free.database)
	refused(t, "read standard input", storageLines(server), "restore", "-db", free.database)
	if out := runCommand(t, storageLines(server)+recovery+"\n", "restore", "-db", free.database, "-list"); len(copyName.FindAllString(out, -1)) != 1 {
		t.Errorf("listed\n%s", out)
	}
	if _, err := os.Stat(free.database); err == nil {
		t.Error("there is a database now")
	}
	refused(t, "say what to do", "", "backup")
	refused(t, "takes no words", "", "backup", "set", "-db", p.database, "word")
	runCommand(t, "", "backup", "remove", "-db", p.database)
	refused(t, "no storage is set up", "", "backup", "list", "-db", p.database)
}

// Root must not give away another file that somebody has given this name.
func TestALockWithASecondName(t *testing.T) {
	t.Parallel()
	for name, link := range map[string]func(from, to string) error{"a second name": os.Link, "": os.Symlink} {
		p := newPlace(t)
		other := filepath.Join(filepath.Dir(p.database), "other")
		if err := errors.Join(os.WriteFile(other, []byte("precious"), 0o600), link(other, p.database+".lock")); err != nil {
			t.Fatal(err)
		}
		refused(t, name, "", "restore", "-db", p.database)
	}
}

// CI runs this as root.
func TestRootMakesNoFolderThatIsClosedToLensd(t *testing.T) {
	if os.Getuid() != 0 {
		t.Skip("only for root")
	}
	folder := filepath.Join(t.TempDir(), "new")
	refused(t, "make it for the user that lensd runs as", "", "restore", "-db", filepath.Join(folder, "lens.sqlite"))
	if _, err := os.Stat(folder); err == nil {
		t.Error("the folder was made")
	}
}

func TestWarnOfWay(t *testing.T) {
	for address, want := range map[string]bool{"http://storage.test": true, "https://storage.test": false} {
		var out bytes.Buffer
		warnOfWay(&out, s3.Place{Address: address, Bucket: "copies"})
		if got := strings.HasPrefix(out.String(), "Warning"); got != want {
			t.Errorf("%s: it said %q", address, &out)
		}
	}
}

// The storage needs long for each part. Messages are stored all the time, and the copy is from one moment.
func TestStoringGoesOnDuringABackup(t *testing.T) {
	t.Parallel()
	p, server := newPlace(t), s3test.Start(t)
	p.addLoad(t)
	l := start(t, p)
	recovery := p.setBackup(t, server)
	part, goOn := make(chan bool), make(chan bool)
	server.SetBefore(func(w http.ResponseWriter, r *http.Request) bool {
		if r.URL.Query().Get("partNumber") == "1" {
			part <- true
			<-goOn
		}
		return false
	})
	stored := 0
	store := func(count int) {
		for range count {
			p.putMessage(t, newID(0, stored))
			stored++
		}
		l.waitFor(t, status{Stored: int64(stored)})
	}
	store(50)
	now, out := command("", "backup", "now", "-db", p.database)
	if err := now.Start(); err != nil {
		t.Fatal(err)
	}
	ended := make(chan error, 1)
	go func() { ended <- now.Wait() }()
	before := 0
	for sending := false; !sending; { // while it reads the database
		store(1)
		select {
		case <-part:
			sending = true
			before = stored
		case err := <-ended:
			t.Fatalf("%v\n%s", err, out)
		default:
		}
	}
	store(50) // while it sends, and these are not in the copy
	if long, _ := os.Stat(p.database + "-wal"); long != nil && long.Size() > 8<<20 {
		t.Errorf("the -wal file has %d bytes while the copy is only sent", long.Size())
	}
	goOn <- true
	if err := <-ended; err != nil {
		t.Fatalf("%v\n%s", err, out)
	}
	store(1)
	l.stop(t)

	lost := newPlace(t)
	runCommand(t, storageLines(server)+recovery+"\n", "restore", "-db", lost.database)
	n := lost.checkOneMoment(t)
	if n < 50 || n > int64(before) {
		t.Errorf("%d messages are in the copy, and it was begun after 50 and read before %d", n, before)
	}
}

// checkOneMoment compares what is written in one transaction, and returns how many messages there are.
func (p place) checkOneMoment(t *testing.T) int64 {
	t.Helper()
	times := storedTimes(t, p) // it checks the file too
	n := p.read(t, "SELECT count(*) FROM events WHERE kind = 'request'")
	for what, query := range map[string]string{
		"stored":  "SELECT coalesce((SELECT value FROM state WHERE key = 'count.stored'), 0)",
		"counted": "SELECT coalesce(sum(count), 0) FROM metrics WHERE kind = 'request'",
		"errors":  "SELECT coalesce(sum(count), 0) FROM issues",
	} {
		if got := p.read(t, query); got != n {
			t.Errorf("%d messages are there, and %d %s", n, got, what)
		}
	}
	for id, times := range times {
		if times != 1 {
			t.Errorf("%s is there %d times", id, times)
		}
	}
	return n
}

// killed runs a command and kills it: when asked, or after a time.
func killed(t *testing.T, kill <-chan bool, after time.Duration, input string, words ...string) {
	t.Helper()
	cmd, _ := command(input, words...)
	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}
	ended := make(chan bool)
	go func() { _ = cmd.Wait(); close(ended) }()
	select {
	case <-kill:
	case <-time.After(after):
	case <-ended: // it was faster
	}
	_ = cmd.Process.Kill()
	<-ended
}

const never = time.Hour

func TestBackupKilledAtAnyMoment(t *testing.T) {
	t.Parallel()
	p, server := newPlace(t), s3test.Start(t)
	p.addLoad(t)
	l := start(t, p)
	recovery := p.setBackup(t, server)
	began := time.Now()
	runCommand(t, "", "backup", "now", "-db", p.database)
	usual := time.Since(began)

	stored := 0
	check := func(when string) {
		t.Helper()
		p.putMessage(t, newID(0, stored))
		stored++
		l.waitFor(t, status{Stored: int64(stored)})
		if left, _ := filepath.Glob(filepath.Join(filepath.Dir(p.database), ".lensd-backup-*")); len(left) > 0 {
			t.Errorf("%s: left %v", when, left)
		}
	}
	// At each step of an upload, before the storage has done it or after.
	is := func(r *http.Request, method, value string) bool {
		return r.Method == method && r.URL.Query().Has(value)
	}
	for when, match := range map[string]func(r *http.Request) bool{
		"begin":    func(r *http.Request) bool { return is(r, "POST", "uploads") },
		"2nd part": func(r *http.Request) bool { return r.URL.Query().Get("partNumber") == "2" },
		"end":      func(r *http.Request) bool { return is(r, "POST", "uploadId") },
	} {
		for _, done := range []bool{false, true} {
			reached := make(chan bool, 10)
			hang := func(r *http.Request) bool {
				if !match(r) {
					return false
				}
				reached <- true
				return true
			}
			if done { // the answer does not arrive
				server.SetLost(hang)
			} else {
				server.SetBefore(func(w http.ResponseWriter, r *http.Request) bool {
					if hang(r) {
						_, _ = io.Copy(io.Discard, r.Body)
						<-r.Context().Done()
						return true
					}
					return false
				})
			}
			killed(t, reached, never, "", "backup", "now", "-db", p.database)
			server.SetLost(nil)
			server.SetBefore(nil)
			check(fmt.Sprint(when, done))
		}
	}
	if server.Unfinished() == 0 {
		t.Error("no upload was cut, so this proves nothing")
	}
	for range 10 {
		killed(t, nil, rand.N(usual+1), "", "backup", "now", "-db", p.database)
		check("any time")
	}

	runCommand(t, "", "backup", "now", "-db", p.database)
	if n := server.Unfinished(); n != 0 {
		t.Errorf("%d uploads are left", n)
	}
	l.stop(t)
	for _, name := range copyName.FindAllString(runCommand(t, "", "backup", "list", "-db", p.database), -1) { // also those whose end came just before the kill
		lost := newPlace(t)
		runCommand(t, storageLines(server)+recovery+"\n", "restore", "-db", lost.database, name)
		lost.checkOneMoment(t)
	}
}

func TestRestoreKilledAtAnyMoment(t *testing.T) {
	t.Parallel()
	p, server := newPlace(t), s3test.Start(t)
	p.addLoad(t)
	recovery := p.setBackup(t, server)
	runCommand(t, "", "backup", "now", "-db", p.database)
	input := storageLines(server) + recovery + "\n"
	const rows = 1100
	began := time.Now()
	runCommand(t, input, "restore", "-db", newPlace(t).database)
	usual := time.Since(began)

	lost := newPlace(t)
	// Half of the copy arrives.
	reached := make(chan bool, 10)
	server.SetBefore(func(w http.ResponseWriter, r *http.Request) bool {
		if r.Method != "GET" || !strings.HasSuffix(r.URL.Path, ".backup") {
			return false
		}
		data := server.File(strings.TrimPrefix(r.URL.Path, "/"+s3test.Bucket+"/"))
		w.Header().Set("Content-Length", fmt.Sprint(len(data)))
		_, _ = w.Write(data[:len(data)/2])
		w.(http.Flusher).Flush()
		for end := time.Now().Add(10 * time.Second); time.Now().Before(end); time.Sleep(time.Millisecond) {
			if info, err := os.Stat(lost.database + ".restoring"); err == nil && info.Size() > 1<<20 {
				break
			}
		}
		reached <- true
		<-r.Context().Done()
		return true
	})
	killed(t, reached, never, input, "restore", "-db", lost.database)
	server.SetBefore(nil)
	if info, err := os.Stat(lost.database + ".restoring"); err != nil || info.Size() == 0 {
		t.Errorf("it was not killed half-way: %v", err)
	}
	if _, err := os.Stat(lost.database); err == nil {
		t.Fatal("half a database is in place")
	}

	whole := 0
	for range 15 {
		killed(t, nil, rand.N(usual*5/4), input, "restore", "-db", lost.database)
		if _, err := os.Stat(lost.database); err != nil {
			continue
		}
		whole++
		lost.checkRestored(t, p, rows)
		lost = newPlace(t)
	}
	t.Logf("%d of 15 were done before they were killed", whole)
	runCommand(t, input, "restore", "-db", lost.database)
	lost.checkRestored(t, p, rows)
	if left, _ := filepath.Glob(lost.database + "*.restoring"); len(left) > 0 {
		t.Errorf("left %v", left)
	}
}

func (p place) checkRestored(t *testing.T, from place, rows int64) {
	t.Helper()
	if n := p.read(t, "SELECT count(*) FROM events"); n != rows {
		t.Errorf("%d rows, want %d", n, rows)
	}
	key, err := os.ReadFile(p.database + ".key")
	want, _ := os.ReadFile(from.database + ".key")
	if err != nil || !bytes.Equal(key, want) {
		t.Errorf("not the right key: %v", err)
	}
}

// TestBackupSpeed measures and does not judge: see TestSpeed. It needs 2 GB in $TMPDIR.
func TestBackupSpeed(t *testing.T) {
	if os.Getenv("LENS_TEST_SPEED") == "" {
		t.Skip("only when LENS_TEST_SPEED is set")
	}
	p, server := newPlace(t), s3test.Start(t)
	store, err := db.Open(p.database)
	if err != nil {
		t.Fatal(err)
	}
	// Messages as the other tests have, each with 3 KB that cannot get smaller. Over 1 GB, where SQLite has a page of its own.
	_, err = store.Exec(`WITH RECURSIVE n (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM n WHERE n < 76000)
		INSERT INTO events (kind, message_id, time, data) SELECT 'request', hex(randomblob(16)), unixepoch() * 1000, json_insert(?, '$.more', hex(randomblob(3000))) FROM n`, message(newID(9, 9)))
	if err != nil {
		t.Fatal(err)
	}
	if err := store.Close(); err != nil {
		t.Fatal(err)
	}
	recovery := p.setBackup(t, server)
	l := start(t, p, "-max-db-mb", "4096")
	l.waitFor(t, status{})

	stored := 0
	longest := func(ctx context.Context) (longest, all time.Duration, count int) { // from writing 200 messages until they are stored
		for ; ctx.Err() == nil; count++ {
			began := time.Now()
			for range 200 {
				p.putMessage(t, newID(0, stored))
				stored++
			}
			for {
				if s, err := l.status(); err == nil && s.Stored == int64(stored) {
					break
				}
				time.Sleep(time.Millisecond)
			}
			took := time.Since(began)
			longest, all = max(longest, took), all+took
		}
		return longest, all, count
	}
	quiet, cancel := context.WithTimeout(t.Context(), 5*time.Second)
	defer cancel()
	most, all, count := longest(quiet)
	t.Logf("without a backup: 200 messages are stored after %v, %v at most", all/time.Duration(count), most)

	now, out := command("", "backup", "now", "-db", p.database)
	if err := now.Start(); err != nil {
		t.Fatal(err)
	}
	ctx, done := context.WithCancel(t.Context())
	peak := watchMemory(now)
	var wal atomic.Int64
	go func() {
		for ; ctx.Err() == nil; time.Sleep(20 * time.Millisecond) {
			wal.Store(max(wal.Load(), sizeOf(t, p.database+"-wal")))
		}
	}()
	go func() { _ = now.Wait(); done() }()
	most, all, count = longest(ctx)
	t.Logf("%s", out)
	t.Logf("meanwhile they are stored after %v, %v at most, %d times; the -wal file had %d MB at most", all/time.Duration(count), most, count, wal.Load()>>20)
	t.Logf("backup: %v user, %v system, %s at most", now.ProcessState.UserTime(), now.ProcessState.SystemTime(), peak())

	lost := newPlace(t)
	began := time.Now()
	restore, out := command(storageLines(server)+recovery+"\n", "restore", "-db", lost.database)
	if err := restore.Start(); err != nil {
		t.Fatal(err)
	}
	peak = watchMemory(restore)
	if err := restore.Wait(); err != nil {
		t.Errorf("%v\n%s", err, out)
	}
	t.Logf("restore: %v; %v user, %v system, %s at most", time.Since(began), restore.ProcessState.UserTime(), restore.ProcessState.SystemTime(), peak())
}

// watchMemory asks the system until the program has ended.
func watchMemory(cmd *exec.Cmd) (peak func() string) {
	last := make(chan string, 1)
	go func() {
		peak := ""
		for {
			data, err := os.ReadFile(fmt.Sprintf("/proc/%d/status", cmd.Process.Pid))
			_, rest, running := strings.Cut(string(data), "VmHWM:")
			if err != nil || !running {
				last <- peak
				return
			}
			line, _, _ := strings.Cut(rest, "\n")
			peak = strings.TrimSpace(line)
			time.Sleep(20 * time.Millisecond)
		}
	}()
	return func() string { return <-last }
}
