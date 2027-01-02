package backup

import (
	"bytes"
	"context"
	"database/sql"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"sync/atomic"
	"syscall"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/s3"
	"lensd/internal/s3/s3test"
	"lensd/internal/secret"
)

func placeOf(server *s3test.Server) s3.Place {
	return s3.Place{Address: server.URL, Region: s3test.Region, Bucket: s3test.Bucket, KeyID: s3test.KeyID, Secret: s3test.Secret}
}

// quickly is a storage that does not wait long before it tries again.
func quickly(place s3.Place) (*s3.Storage, error) {
	s, err := s3.New(place)
	if err == nil {
		s.Pauses = []time.Duration{time.Millisecond, time.Millisecond}
	}
	return s, err
}

type test struct {
	*testing.T
	*Backups
	store  *sql.DB
	server *s3test.Server
	moment atomic.Pointer[time.Time] // what the clock says; nil is the real time. A test sets it while Run reads it
}

// setUp makes a database with rows in each table, some of them only in its -wal file. megabytes is how much more there
// is that hardly gets smaller.
func setUp(t *testing.T, megabytes int) *test {
	t.Helper()
	x := setUpEmpty(t)
	x.exec(`WITH RECURSIVE n (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM n WHERE n < 300)
		INSERT INTO issues (fingerprint, spot, class, message, place, count, first_seen, last_seen)
		SELECT hex(randomblob(16)), 's', 'Class' || n, 'não ' || n, 'a.php:1', n, n, n FROM n`)
	x.exec(`INSERT INTO metrics (kind, hour, key, count, failed, total_ms, max_ms, extra, times) SELECT 'request', id, 'GET /' || id, id, 1, id * 1.1, 2.5, id, x'2803' FROM issues`)
	x.exec(`INSERT INTO events (kind, message_id, trace, issue_id, time, data)
		SELECT 'request', id, CASE id % 2 WHEN 0 THEN 't' END, id, id, hex(randomblob(4096)) FROM issues`)
	x.exec(`DELETE FROM events WHERE id % 50 = 0`) // free pages
	for n := range megabytes {
		x.exec("INSERT INTO events (kind, message_id, time, data) VALUES ('load', ?, 0, ?)", n, fmt.Sprintf("%x", random(512<<10)))
	}
	x.exec(`INSERT INTO state VALUES ('count.a', 7), ('b', '{"c":1}')`)
	return x
}

// setUpEmpty is for tests that make many copies and do not look into them.
func setUpEmpty(t *testing.T) *test {
	t.Helper()
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	store, err := db.Open(path)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { store.Close() })
	x := &test{T: t, Backups: New(store, path, 0), store: store, server: s3test.Start(t)}
	x.Backups.storage = quickly
	x.clock = func() time.Time {
		if at := x.moment.Load(); at != nil {
			return *at
		}
		return time.Now()
	}
	return x
}

func (x *test) exec(statement string, values ...any) {
	x.Helper()
	if _, err := x.store.Exec(statement, values...); err != nil {
		x.Fatal(err)
	}
}

// set returns the recovery key.
func (x *test) set() string {
	x.Helper()
	done, err := x.Set(x.Context(), placeOf(x.server))
	if err != nil || done.Left != nil {
		x.Fatal(err, done.Left)
	}
	return done.Recovery
}

func (x *test) now() Made {
	x.Helper()
	made, err := x.Now(x.Context())
	if err != nil || made.Left != nil {
		x.Fatal(err, made.Left)
	}
	return made
}

func asItIs(context.Context, string) error { return nil }

// restore makes the database in a new folder.
func (x *test) restore(recovery, name string) (database string, err error) {
	x.Helper()
	database = filepath.Join(x.TempDir(), "new.sqlite")
	return database, x.restoreTo(recovery, name, database)
}

func (x *test) restoreTo(recovery, name, database string) error {
	x.Helper()
	source, err := From(placeOf(x.server), recovery)
	if err != nil {
		x.Fatal(err)
	}
	source.storage = source.storage.Once()
	return source.Restore(x.Context(), name, database, 0, asItIs)
}

// rows is every row of every table, as text.
func rows(t *testing.T, store *sql.DB, where string) string {
	t.Helper()
	var all strings.Builder
	for _, table := range []string{"issues", "metrics", "events", "state"} {
		if table == "state" {
			table += where
		}
		found, err := store.Query("SELECT * FROM " + table + " ORDER BY 1, 2")
		if err != nil {
			t.Fatal(err)
		}
		names, _ := found.Columns()
		values, into := make([]any, len(names)), make([]any, len(names))
		for i := range values {
			into[i] = &values[i]
		}
		for found.Next() {
			if err := found.Scan(into...); err != nil {
				t.Fatal(err)
			}
			fmt.Fprintf(&all, "%s %#v\n", table, values)
		}
		if err := errors.Join(found.Err(), found.Close()); err != nil {
			t.Fatal(err)
		}
	}
	return all.String()
}

func names(t *testing.T, folder string) (names []string) {
	t.Helper()
	entries, err := os.ReadDir(folder)
	if err != nil {
		t.Fatal(err)
	}
	for _, entry := range entries {
		names = append(names, entry.Name())
	}
	return names
}

func TestEveryRowComesBack(t *testing.T) {
	t.Parallel()
	x := setUp(t, 16) // so that it is sent in parts
	recovery := x.set()
	made := x.now()
	if made.Size <= 8<<20 || int64(len(x.server.File("lens/"+made.Name))) != made.Size || x.server.Unfinished() != 0 {
		t.Errorf("made %+v, and there are %d unfinished", made, x.server.Unfinished())
	}
	if got := names(t, filepath.Dir(x.database)); fmt.Sprint(got) != "[lens.sqlite lens.sqlite-shm lens.sqlite-wal lens.sqlite.key]" {
		t.Errorf("left %v", got)
	}
	const before = " WHERE key <> 'backup.history'" // how this copy went is not in it
	want := rows(t, x.store, before)
	x.exec("DELETE FROM events") // the copy is from before this

	path, err := x.restore(recovery, made.Name)
	if err != nil {
		t.Fatal(err)
	}
	if got := names(t, filepath.Dir(path)); fmt.Sprint(got) != "[new.sqlite new.sqlite.key]" {
		t.Errorf("left %v", got)
	}
	for _, file := range []string{path, path + ".key"} {
		if info, err := os.Stat(file); err != nil || info.Mode() != 0o600 {
			t.Errorf("%s: %v %v", file, info.Mode(), err)
		}
	}
	store, err := db.Open(path)
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	if got := rows(t, store, before); got != want {
		t.Errorf("%d bytes of rows, want %d", len(got), len(want))
	}

	// The new server goes on with the same storage and key.
	again := New(store, path, 0)
	if made, err := again.Now(t.Context()); err != nil {
		t.Error(err)
	} else if _, err := x.restore(recovery, made.Name); err != nil {
		t.Error(err)
	}
	if copies, err := again.List(t.Context()); err != nil || len(copies) != 2 || copies[0].Name > copies[1].Name || copies[0].Time.Location() != time.UTC || time.Since(copies[0].Time) > time.Hour {
		t.Errorf("listed %v %v", copies, err)
	}
}

func TestNoSecretCanBeRead(t *testing.T) {
	t.Parallel()
	x := setUp(t, 0)
	recovery := x.set()
	made := x.now()
	everything := rows(t, x.store, "") + fmt.Sprintf("%+v", made)
	for _, end := range []string{"", "-wal"} {
		data, err := os.ReadFile(x.database + end)
		if err != nil {
			t.Fatal(err)
		}
		everything += string(data)
	}
	key, err := readRecovery(recovery)
	if err != nil {
		t.Fatal(err)
	}
	sent := string(x.server.File("lens/" + made.Name))
	file, err := os.ReadFile(x.key.Path)
	if err != nil {
		t.Fatal(err)
	}
	for name, hidden := range map[string]string{"secret": s3test.Secret, "recovery key": recovery, "its bytes": string(key), "key file": string(file), "table": "CREATE TABLE"} {
		if name != "table" && strings.Contains(everything, hidden) {
			t.Errorf("the %s can be read here", name)
		}
		if strings.Contains(sent, hidden) {
			t.Errorf("the %s can be read in the storage", name)
		}
	}
}

func TestSettings(t *testing.T) {
	x := setUp(t, 0)
	for _, try := range []func() error{
		func() error { _, err := x.Now(t.Context()); return err },
		func() error { _, err := x.List(t.Context()); return err },
		func() error { _, err := x.Remove(t.Context()); return err },
	} {
		if err := try(); !errors.Is(err, ErrNotSet) {
			t.Errorf("got %v", err)
		}
	}
	bad := placeOf(x.server)
	bad.Secret = "wrong"
	if _, err := x.Set(t.Context(), bad); err == nil {
		t.Error("settings that do not work were taken")
	}
	if _, err := x.Now(t.Context()); !errors.Is(err, ErrNotSet) {
		t.Errorf("they were stored: %v", err)
	}

	recovery := x.set()
	first := x.now()
	if again := x.set(); again != "" {
		t.Error("there is another recovery key")
	}
	x.now()
	if files := x.server.Files(); len(files) != 2 {
		t.Errorf("there is %v", files)
	}

	// Another lensd in the same folder would take the newest copy of this one for its own.
	other := setUp(t, 0)
	other.server = x.server
	if _, err := other.Set(t.Context(), placeOf(x.server)); err == nil || !strings.Contains(err.Error(), "another folder") {
		t.Errorf("got %v", err)
	}
	place := placeOf(x.server)
	place.Folder = "other"
	if _, err := other.Set(t.Context(), place); err != nil {
		t.Error(err)
	}

	if left, err := x.Remove(t.Context()); err != nil || left != nil {
		t.Error(left, err)
	}
	if text := rows(t, x.store, ""); strings.Contains(text, "backup.") {
		t.Error("something of the settings is left")
	}
	if _, err := x.restore(recovery, first.Name); err != nil {
		t.Errorf("a copy from before does not open: %v", err)
	}
}

// Somebody who can write in the storage, but has no key, makes an old copy the newest.
func TestARenamedCopy(t *testing.T) {
	t.Parallel()
	x := setUp(t, 0)
	recovery := x.set()
	made := x.now()
	renamed := newName(made.Time.Add(time.Hour))
	x.server.SetFile("lens/"+renamed, x.server.File("lens/"+made.Name))
	path, err := x.restore(recovery, renamed)
	if !errors.Is(err, errRenamed) || !strings.Contains(err.Error(), made.Time.Format("2006-01-02 at 15:04 UTC")) {
		t.Errorf("got %v", err)
	}
	if got := names(t, filepath.Dir(path)); len(got) != 0 {
		t.Errorf("left %v", got)
	}
}

// What is changed before the database gets its name is in it, and when that fails there is no database.
func TestPrepare(t *testing.T) {
	t.Parallel()
	x := setUp(t, 0)
	recovery := x.set()
	made := x.now()
	source, err := From(placeOf(x.server), recovery)
	if err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(t.TempDir(), "new.sqlite")
	change := func(result error) func(context.Context, string) error {
		return func(_ context.Context, ready string) error {
			if _, err := os.Stat(path); err == nil {
				t.Error("the database is in place already")
			}
			if _, err := os.Stat(ready + "-wal"); err == nil {
				t.Error("an old -wal file is beside the new database")
			}
			store, err := db.Open(ready)
			if err != nil {
				return err
			}
			_, err = store.Exec("DELETE FROM issues")
			return errors.Join(err, store.Close(), result)
		}
	}
	// What a killed one left. SQLite would take this -wal file for one of the new database.
	if err := errors.Join(os.WriteFile(path+restoring+"-wal", []byte("old"), 0o600), os.WriteFile(path+restoring+"-shm", []byte("old"), 0o600)); err != nil {
		t.Fatal(err)
	}
	failed := errors.New("failed")
	if err := source.Restore(t.Context(), made.Name, path, 0, change(failed)); !errors.Is(err, failed) {
		t.Errorf("got %v", err)
	}
	if got := names(t, filepath.Dir(path)); len(got) != 0 {
		t.Errorf("left %v", got)
	}
	if err := source.Restore(t.Context(), made.Name, path, 0, change(nil)); err != nil {
		t.Fatal(err)
	}
	if got := names(t, filepath.Dir(path)); len(got) != 2 {
		t.Errorf("left %v", got)
	}
	store, err := db.Open(path)
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	if text := rows(t, store, ""); strings.Contains(text, "issues") || !strings.Contains(text, "metrics") {
		t.Error("the change is not in the database")
	}
}

// The second one comes while the first is being set up, and there was no key file before. Only one key may be shown.
func TestTwoFirstSettings(t *testing.T) {
	t.Parallel()
	x := setUp(t, 0)
	reached, goOn := make(chan bool), make(chan bool)
	var lists atomic.Int64
	x.server.SetBefore(func(_ http.ResponseWriter, r *http.Request) bool {
		if r.URL.Query().Get("prefix") == "lens/"+nameBegin && lists.Add(1) == 1 { // it looks which copies there are
			reached <- true
			<-goOn
		}
		return false
	})
	first := make(chan WasSet, 1)
	go func() {
		done, err := x.Set(t.Context(), placeOf(x.server))
		if err != nil {
			t.Error(err)
		}
		first <- done
	}()
	<-reached
	store, err := db.Open(x.database)
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	second, err := New(store, x.database, 0).Set(t.Context(), placeOf(x.server))
	if err == nil || !strings.Contains(err.Error(), "being set up") || second.Recovery != "" {
		t.Errorf("the second has the key %q, and %v", second.Recovery, err)
	}
	goOn <- true
	recovery := (<-first).Recovery
	if _, err := x.restore(recovery, x.now().Name); err != nil {
		t.Errorf("the key that was shown does not open a copy: %v", err)
	}
}

// The storage has another file than the one it got, of the same size.
func TestACopyThatArrivedWrong(t *testing.T) {
	t.Parallel()
	x := setUp(t, 16)
	recovery := x.set()
	good := x.now()
	for name, etag := range map[string]string{"an ETag of its own": `"abc"`, "the ETag of what it has": `"d41d8cd98f00b204e9800998ecf8427e-2"`} {
		x.server.SetKeep(func(data []byte, _ string) ([]byte, string) {
			data = bytes.Clone(data)
			data[len(data)/2] ^= 1
			return data, etag
		})
		if made, err := x.Now(t.Context()); err == nil || !strings.Contains(err.Error(), "was deleted") || made.Left != nil {
			t.Errorf("%s: got %v %v", name, err, made.Left)
		}
	}
	// And when it cannot be deleted either, its name is said.
	x.server.SetBefore(func(w http.ResponseWriter, r *http.Request) bool {
		if r.Method == "DELETE" {
			s3test.Refuse(w, 403, "AccessDenied")
			return true
		}
		return false
	})
	wrong, err := x.Now(t.Context())
	if err == nil || !strings.Contains(err.Error(), "Delete "+wrong.Name) {
		t.Errorf("got %v", err)
	}
	x.server.SetBefore(nil)
	x.server.SetKeep(nil)
	if copies, err := x.List(t.Context()); err != nil || len(copies) != 2 || copies[0].Name != good.Name && copies[1].Name != good.Name {
		t.Errorf("there is %v %v", copies, err)
	}
	if _, err := x.restore(recovery, good.Name); err != nil {
		t.Error(err)
	}
}

func TestWithoutTheKeyFile(t *testing.T) {
	t.Parallel()
	x := setUp(t, 0)
	old := x.set()
	if err := os.Remove(x.key.Path); err != nil {
		t.Fatal(err)
	}
	if _, err := x.Now(t.Context()); err == nil || !strings.Contains(err.Error(), "entered again") {
		t.Errorf("got %v", err)
	}
	if recovery := x.set(); recovery == "" || recovery == old {
		t.Error("the new recovery key is not shown")
	}
	x.now()
}

// What arrived is neither a copy nor something that costs money for ever.
func TestAnUploadThatIsCut(t *testing.T) {
	t.Parallel()
	x := setUp(t, 16)
	recovery := x.set()
	good := x.now()
	isPart := func(r *http.Request, number string) bool { return r.URL.Query().Get("partNumber") == number }
	for name, test := range map[string]struct {
		before func(w http.ResponseWriter, r *http.Request) bool
		left   bool
	}{
		"a part is refused": {before: func(w http.ResponseWriter, r *http.Request) bool {
			if isPart(r, "2") {
				s3test.Refuse(w, 507, "XMinioStorageFull")
				return true
			}
			return false
		}},
		"500 each time": {before: func(w http.ResponseWriter, r *http.Request) bool {
			if isPart(r, "2") {
				s3test.Refuse(w, 500, "InternalError")
				return true
			}
			return false
		}},
		"the line is dead from then on": {left: true, before: func() func(w http.ResponseWriter, r *http.Request) bool {
			dead := false
			return func(w http.ResponseWriter, r *http.Request) bool {
				if dead = dead || isPart(r, "2"); dead {
					s3test.Cut()
				}
				return false
			}
		}()},
	} {
		x.server.SetBefore(test.before)
		made, err := x.Now(t.Context())
		if err == nil {
			t.Errorf("%s: no error", name)
		}
		if (made.Left != nil) != test.left || (x.server.Unfinished() != 0) != test.left {
			t.Errorf("%s: %d are unfinished, and it said %v", name, x.server.Unfinished(), made.Left)
		}
		x.server.SetBefore(nil)
		if copies, err := x.List(t.Context()); err != nil || len(copies) != 1 || copies[0].Name != good.Name {
			t.Errorf("%s: listed %v %v", name, copies, err)
		}
		if got := names(t, filepath.Dir(x.database)); len(got) != 4 {
			t.Errorf("%s: left %v", name, got)
		}
	}

	// The next one cleans up, here after one whose line was dead.
	x.server.SetBefore(nil)
	x.now()
	if n := x.server.Unfinished(); n != 0 {
		t.Errorf("%d are unfinished", n)
	}
	if _, err := x.restore(recovery, good.Name); err != nil {
		t.Error(err)
	}
}

// The signal to stop comes while it is sent.
func TestStoppedWhileItIsSent(t *testing.T) {
	t.Parallel()
	x := setUp(t, 16)
	x.set()
	ctx, stop := context.WithCancel(t.Context())
	defer stop()
	x.server.SetBefore(func(w http.ResponseWriter, r *http.Request) bool {
		if r.URL.Query().Get("partNumber") == "2" {
			stop()
			_, _ = io.Copy(io.Discard, r.Body)
			s3test.Cut()
		}
		return false
	})
	if made, err := x.Now(ctx); err == nil || made.Left != nil || x.server.Unfinished() != 0 {
		t.Errorf("%d are unfinished, %v %v", x.server.Unfinished(), made.Left, err)
	}
}

func TestTwoBackupsAtOnce(t *testing.T) {
	x := setUp(t, 0)
	x.set()
	unlock, err := x.lock()
	if err != nil {
		t.Fatal(err)
	}
	_, now := x.Now(t.Context())
	_, set := x.Set(t.Context(), placeOf(x.server))
	_, remove := x.Remove(t.Context())
	for _, err := range []error{now, set, remove} {
		if err == nil || !strings.Contains(err.Error(), "another backup") {
			t.Errorf("got %v", err)
		}
	}
	unlock()
	x.now()
}

func TestNoRoom(t *testing.T) {
	t.Parallel()
	x := setUp(t, 4)
	recovery := x.set()
	made := x.now()
	x.reserve = 1 << 60
	if _, err := x.Now(t.Context()); err == nil || !strings.Contains(err.Error(), "not enough room") {
		t.Errorf("got %v", err)
	}
	// And when the room goes away while it is written.
	room := &roomWriter{to: &bytes.Buffer{}, folder: t.TempDir(), reserve: 1 << 60}
	var err error
	written := 0
	for ; err == nil && written < 4*lookEvery; written += pieceSize {
		_, err = room.Write(make([]byte, pieceSize))
	}
	if err == nil || written > 2*lookEvery {
		t.Errorf("got %v after %d bytes", err, written)
	}

	source, err := From(placeOf(x.server), recovery)
	if err != nil {
		t.Fatal(err)
	}
	folder := t.TempDir()
	if err := source.Restore(t.Context(), made.Name, filepath.Join(folder, "new.sqlite"), 1<<60, asItIs); err == nil || !strings.Contains(err.Error(), "not enough room") {
		t.Errorf("got %v", err)
	}
	if got := names(t, folder); len(got) != 0 {
		t.Errorf("left %v", got)
	}
}

func TestRestoreReplacesNothing(t *testing.T) {
	t.Parallel()
	x := setUp(t, 0)
	recovery := x.set()
	made := x.now()
	for _, end := range []string{"", "-wal", "-shm", "-journal", ".key"} {
		path := filepath.Join(t.TempDir(), "new.sqlite")
		if err := os.WriteFile(path+end, []byte("precious"), 0o600); err != nil {
			t.Fatal(err)
		}
		if err := x.restoreTo(recovery, made.Name, path); err == nil || !strings.Contains(err.Error(), "is there already") {
			t.Errorf("%q: got %v", end, err)
		}
		if data, err := os.ReadFile(path + end); err != nil || string(data) != "precious" {
			t.Errorf("%q has %q now, %v", end, data, err)
		}
		if got := names(t, filepath.Dir(path)); len(got) != 1 {
			t.Errorf("%q: left %v", end, got)
		}
	}

	// What a killed one leaves is no reason to refuse: the same key, and a half database.
	path := filepath.Join(t.TempDir(), "new.sqlite")
	key, err := os.ReadFile(x.key.Path)
	if err := errors.Join(err, os.WriteFile(secret.Beside(path).Path, key, 0o600), os.WriteFile(path+restoring, []byte("half"), 0o600)); err != nil {
		t.Fatal(err)
	}
	if err := x.restoreTo(recovery, made.Name, path); err != nil {
		t.Error(err)
	}
}

func TestWhatCannotBeRestored(t *testing.T) {
	t.Parallel()
	x := setUp(t, 4)
	recovery := x.set()
	made := x.now()
	good := x.server.File("lens/" + made.Name)
	// Its time has to stay, and the letters after it say which one is meant.
	named := func(letters string) string { return made.Name[:len("lensd-20270101T083000Z-")] + letters + ".backup" }
	x.server.SetFile("lens/"+named("cutaaaaa"), good[:len(good)/2])
	x.server.SetFile("lens/"+named("nearlyaa"), good[:len(good)-1])
	changed := bytes.Clone(good)
	changed[len(changed)/2] ^= 1
	x.server.SetFile("lens/"+named("changeda"), changed)
	x.server.SetFile("lens/"+named("strangea"), []byte(strings.Repeat("strange", 100)))
	// All of the database is there, and only the end is missing that says so.
	key, err := readRecovery(recovery)
	if err != nil {
		t.Fatal(err)
	}
	content, err := unseal(good, key)
	if err != nil {
		t.Fatal(err)
	}
	x.server.SetFile("lens/"+named("withoute"), sealed(t, key, content[:len(content)-8]))
	x.exec("PRAGMA user_version = 99")
	newer := x.now()

	for name, want := range map[string]error{named("cutaaaaa"): errDamaged, named("nearlyaa"): errDamaged, named("changeda"): errDamaged,
		named("strangea"): errNotOurs, newer.Name: db.ErrNewer, named("missinga"): s3.ErrNoFile, named("withoute"): io.ErrUnexpectedEOF, "other": errRenamed} {
		path, err := x.restore(recovery, name)
		if !errors.Is(err, want) {
			t.Errorf("%s: got %v, want %v", name, err, want)
		}
		if got := names(t, filepath.Dir(path)); len(got) != 0 {
			t.Errorf("%s: left %v", name, got)
		}
	}
	if _, err := x.restore(writeRecovery(random(recoverySize)), made.Name); !errors.Is(err, errOtherKey) {
		t.Errorf("another key: got %v", err)
	}
	if _, err := From(placeOf(x.server), "my key"); err == nil || strings.Contains(err.Error(), "my key") {
		t.Errorf("got %v", err)
	}
}

// Root restores, and lensd runs as the user to whom the folder belongs. CI runs this as root.
func TestWhatRootRestoresBelongsToLensd(t *testing.T) {
	t.Parallel()
	if os.Getuid() != 0 {
		t.Skip("only for root")
	}
	const user, group = 1234, 5678
	x := setUp(t, 0)
	recovery := x.set()
	made := x.now()
	path := filepath.Join(t.TempDir(), "new.sqlite")
	if err := os.Chown(filepath.Dir(path), user, group); err != nil {
		t.Fatal(err)
	}
	if err := x.restoreTo(recovery, made.Name, path); err != nil {
		t.Fatal(err)
	}
	for _, file := range []string{path, path + ".key"} {
		info, err := os.Stat(file)
		if err != nil {
			t.Fatal(err)
		}
		if owner := info.Sys().(*syscall.Stat_t); owner.Uid != user || owner.Gid != group || info.Mode() != 0o600 {
			t.Errorf("%s belongs to %d:%d, with %v", file, owner.Uid, owner.Gid, info.Mode())
		}
	}
}
