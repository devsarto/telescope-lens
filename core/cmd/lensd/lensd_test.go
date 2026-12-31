package main

import (
	"bytes"
	"encoding/json/v2"
	"errors"
	"fmt"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
	"syscall"
	"testing"
	"time"

	"lensd/internal/db"
)

// The tests run the real program: this test binary acts as lensd when the variable is set.
const actAsLensd = "LENS_TEST_ACT_AS_LENSD"

func TestMain(m *testing.M) {
	if os.Getenv(actAsLensd) != "" {
		main()
		return
	}
	os.Exit(m.Run())
}

// place is where one lensd works.
type place struct{ inbox, database string }

func newPlace(t *testing.T) place {
	t.Helper()
	folder := t.TempDir()
	p := place{filepath.Join(folder, "inbox"), filepath.Join(folder, "lens.sqlite")}
	if err := os.Mkdir(p.inbox, 0o700); err != nil {
		t.Fatal(err)
	}
	return p
}

// output is what the program logs. It is read while the program still writes.
type output struct {
	mutex sync.Mutex
	text  bytes.Buffer
}

func (o *output) Write(p []byte) (int, error) {
	o.mutex.Lock()
	defer o.mutex.Unlock()
	return o.text.Write(p)
}

func (o *output) String() string {
	o.mutex.Lock()
	defer o.mutex.Unlock()
	return o.text.String()
}

type lensd struct {
	*exec.Cmd
	log *output
}

func start(t *testing.T, p place, more ...string) *lensd {
	t.Helper()
	l := prepare(p, more...)
	l.begin(t)
	return l
}

func prepare(p place, more ...string) *lensd {
	args := append([]string{"-inbox", p.inbox, "-db", p.database, "-port", "0"}, more...)
	l := &lensd{exec.Command(os.Args[0], args...), &output{}}
	l.Env = append(os.Environ(), actAsLensd+"=1")
	l.Stdout, l.Stderr = l.log, l.log
	return l
}

func (l *lensd) begin(t *testing.T) {
	t.Helper()
	if err := l.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		if l.ProcessState == nil {
			l.kill(t)
		}
	})
}

// waitForEnd is for a program that should stop by itself.
func (l *lensd) waitForEnd(t *testing.T) error {
	t.Helper()
	late := time.AfterFunc(30*time.Second, func() { _ = l.Process.Kill() })
	err := l.Wait()
	if !late.Stop() {
		t.Fatalf("it did not stop by itself\n%s", l.log)
	}
	return err
}

func (l *lensd) stop(t *testing.T) {
	t.Helper()
	if err := l.Process.Signal(syscall.SIGTERM); err != nil {
		t.Fatal(err)
	}
	if err := l.Wait(); err != nil {
		t.Fatalf("stopped with %v\n%s", err, l.log)
	}
}

func (l *lensd) kill(t *testing.T) {
	t.Helper()
	if err := l.Process.Kill(); err != nil {
		t.Fatalf("it stopped by itself: %v\n%s", err, l.log)
	}
	_ = l.Wait() // says that it was killed
}

var statusURL = regexp.MustCompile(`http://127\.0\.0\.1:\d+/status`)

type status struct {
	Stored        int64 `json:"stored"`
	Failed        int64 `json:"failed"`
	Refused       int64 `json:"refused"`
	Dropped       int64 `json:"dropped"`
	DroppedErrors int64 `json:"dropped_errors"`
}

func (l *lensd) status() (status, error) {
	url := statusURL.FindString(l.log.String())
	if url == "" {
		return status{}, errors.New("no status page yet")
	}
	answer, err := http.Get(url)
	if err != nil {
		return status{}, err
	}
	defer answer.Body.Close()
	var s status
	err = json.UnmarshalRead(answer.Body, &s)
	return s, err
}

// page is everything the status page says.
func (l *lensd) page(t *testing.T) map[string]any {
	t.Helper()
	l.waitForLog(t, "/status")
	answer, err := http.Get(statusURL.FindString(l.log.String()))
	if err != nil {
		t.Fatal(err)
	}
	defer answer.Body.Close()
	var page map[string]any
	if err := json.UnmarshalRead(answer.Body, &page); err != nil {
		t.Fatal(err)
	}
	return page
}

func (l *lensd) waitForPage(t *testing.T, name string, want any) {
	t.Helper()
	var page map[string]any
	eventually(t, func() bool { page = l.page(t); return page[name] == want },
		func() string { return fmt.Sprintf("status %v, want %s to be %v\n%s", page, name, want, l.log) })
}

// waitFor asks until the status is what it should be.
func (l *lensd) waitFor(t *testing.T, want status) {
	t.Helper()
	var got status
	var err error
	eventually(t, func() bool {
		got, err = l.status()
		return err == nil && got == want
	}, func() string { return fmt.Sprintf("status %+v %v, want %+v\n%s", got, err, want, l.log) })
}

func (l *lensd) waitForLog(t *testing.T, text string) {
	t.Helper()
	eventually(t, func() bool { return strings.Contains(l.log.String(), text) },
		func() string { return fmt.Sprintf("%q is not in the log:\n%s", text, l.log) })
}

func eventually(t *testing.T, ok func() bool, problem func() string) {
	t.Helper()
	// Long, because the race detector makes storing 20 times slower.
	for end := time.Now().Add(2 * time.Minute); !ok(); time.Sleep(10 * time.Millisecond) {
		if time.Now().After(end) {
			t.Fatal(problem())
		}
	}
}

// change runs statements on the database of a lensd that does not run.
func (p place) change(t *testing.T, statements ...string) {
	t.Helper()
	store, err := db.Open(p.database)
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	for _, statement := range statements {
		if _, err := store.Exec(statement); err != nil {
			t.Fatal(err)
		}
	}
}

// read returns one number from the database.
func (p place) read(t *testing.T, query string, values ...any) (n int64) {
	t.Helper()
	store, err := db.Open(p.database)
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	if err := store.QueryRow(query, values...).Scan(&n); err != nil {
		t.Fatalf("%s: %v", query, err)
	}
	return n
}

// storedTimes says how often each whole message is in the database.
func storedTimes(t *testing.T, p place) map[string]int {
	t.Helper()
	store, err := db.Open(p.database)
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	var check string
	if err := store.QueryRow("PRAGMA integrity_check").Scan(&check); err != nil || check != "ok" {
		t.Errorf("integrity: %s %v", check, err)
	}
	rows, err := store.Query("SELECT message_id, count(*) FROM events WHERE kind <> 'occurrence' GROUP BY message_id")
	if err != nil {
		t.Fatal(err)
	}
	defer rows.Close()
	times := map[string]int{}
	for rows.Next() {
		var id string
		var n int
		if err := rows.Scan(&id, &n); err != nil {
			t.Fatal(err)
		}
		times[id] = n
	}
	if err := rows.Err(); err != nil {
		t.Fatal(err)
	}
	return times
}

func checkEachOnce(t *testing.T, p place, ids []string) {
	t.Helper()
	times := storedTimes(t, p)
	if len(times) != len(ids) {
		t.Errorf("%d different messages stored, %d written", len(times), len(ids))
	}
	for _, id := range ids {
		if times[id] != 1 {
			t.Errorf("message %s is stored %d times", id, times[id])
		}
	}
}

const (
	inboxFile   = "inbox.ndjson"
	droppedFile = "dropped"
)

// put writes like an SDK does: see the text of the package inbox.
func (p place) put(name, text string) error {
	for {
		file, err := os.OpenFile(filepath.Join(p.inbox, name), os.O_APPEND|os.O_CREATE|os.O_WRONLY, 0o600)
		if err != nil {
			return err
		}
		done, err := putInto(file, text)
		file.Close()
		if done || err != nil {
			return err
		}
	}
}

func putInto(file *os.File, text string) (done bool, err error) {
	if syscall.Flock(int(file.Fd()), syscall.LOCK_SH|syscall.LOCK_NB) != nil {
		return false, nil
	}
	info, err := file.Stat()
	if err != nil || info.Sys().(*syscall.Stat_t).Nlink == 0 {
		return false, err
	}
	_, err = file.WriteString(text)
	return true, err
}

func (p place) putMessage(t *testing.T, id string) {
	t.Helper()
	if err := p.put(inboxFile, "\n"+message(id)+"\n"); err != nil {
		t.Fatal(err)
	}
}

// message is a failed request of about 9 KB: 15 queries, 30 steps, and an error with 30 frames.
func message(id string) string {
	var queries, steps, frames []string
	for i := range 15 {
		queries = append(queries, fmt.Sprintf(`{"sql":"select * from orders_%d where customer_id = ? and state in (?, ?, ?) order by created_at desc limit 50","n":%d,"ms":1.25}`, i, i+1))
	}
	for i := range 30 {
		steps = append(steps, fmt.Sprintf(`{"type":"query","at":%d.5,"ms":1.25,"ref":%d}`, i, i%15))
		frames = append(frames, fmt.Sprintf(`{"file":"app/Http/Controllers/Shop/OrderController%d.php","line":%d,"function":"App\\Http\\Controllers\\Shop\\OrderController::show","in_app":true}`, i, i+10))
	}
	return fmt.Sprintf(`{"v":1,"id":"%s","kind":"request","time":%d,"trace":"%s","app":{"release":"1.4.2","environment":"production","sdk":{"name":"lens-test","version":"1"}},`+
		`"name":"GET /orders/{id}","path":"/orders/7","outcome":"failed","status":500,"ms":41.7,"user":"12","input":{"page":2,"filter":{"state":"open"}},`+
		`"errors":[{"class":"RuntimeException","message":"The order could not be loaded","frames":[%s]}],"queries":[%s],"timeline":[%s]}`,
		id, time.Now().UnixMilli(), id, strings.Join(frames, ","), strings.Join(queries, ","), strings.Join(steps, ","))
}

func newID(writer, n int) string { return fmt.Sprintf("%016x%016x", writer+1, n) }
