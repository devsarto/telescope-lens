package inbox

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"maps"
	"os"
	"path/filepath"
	"runtime"
	"slices"
	"strings"
	"syscall"
	"testing"

	"lensd/internal/db"
	"lensd/internal/event"
)

// sink stores what the inbox wants saved, like the pipeline, and remembers the names of the messages.
type sink struct {
	db     *sql.DB
	stored []string
	failAt int // the call that fails, the first is 1; 0: none
	dieAt  int // the call that saves everything and then fails, as if the program was killed there
	calls  int
	during func() // runs while the file is being read
}

var errSink = errors.New("the sink failed")

func (s *sink) Store(ctx context.Context, batch []event.Event, also func(tx *sql.Tx) error) error {
	s.calls++
	if s.during != nil {
		s.during()
	}
	tx, err := s.db.BeginTx(ctx, nil)
	if err != nil {
		return err
	}
	defer tx.Rollback()
	if err := also(tx); err != nil {
		return err
	}
	if s.calls == s.failAt {
		return errSink
	}
	for _, e := range batch {
		s.stored = append(s.stored, e.Name)
	}
	if err := tx.Commit(); err != nil {
		return err
	}
	if s.calls == s.dieAt {
		return errSink
	}
	return nil
}

func setUp(t *testing.T) (*Inbox, *sink) {
	t.Helper()
	store, err := db.Open(filepath.Join(t.TempDir(), "lens.sqlite"))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { store.Close() })
	return New(t.TempDir(), store, slog.New(slog.DiscardHandler)), &sink{db: store}
}

func message(name string) string {
	return fmt.Sprintf(`{"v":1,"id":"%032x","kind":"job","time":1767225600000,"app":{"sdk":{"name":"x","version":"1"}},"name":"%s","outcome":"ok","ms":1}`, 1, name)
}

func write(t *testing.T, i *Inbox, name, text string) {
	t.Helper()
	file, err := os.OpenFile(filepath.Join(i.folder, name), os.O_APPEND|os.O_CREATE|os.O_WRONLY, 0o600)
	if err != nil {
		t.Fatal(err)
	}
	defer file.Close()
	if _, err := file.WriteString(text); err != nil {
		t.Fatal(err)
	}
}

func mustPass(t *testing.T, i *Inbox, s *sink) {
	t.Helper()
	if err := i.pass(t.Context(), s); err != nil {
		t.Fatal(err)
	}
}

func check(t *testing.T, i *Inbox, s *sink, stored []string, refused, dropped, droppedErrors int64) {
	t.Helper()
	if !slices.Equal(s.stored, stored) {
		t.Errorf("stored %d: %.200q, want %d: %.200q", len(s.stored), s.stored, len(stored), stored)
	}
	got, err := i.Counts(t.Context())
	if want := map[string]int64{"refused": refused, "dropped": dropped, "dropped_errors": droppedErrors}; err != nil || !maps.Equal(got, want) {
		t.Errorf("counts %v %v, want %v", got, err, want)
	}
}

func files(t *testing.T, i *Inbox) []string {
	t.Helper()
	entries, err := os.ReadDir(i.folder)
	if err != nil {
		t.Fatal(err)
	}
	names := []string{}
	for _, entry := range entries {
		names = append(names, entry.Name())
	}
	return names
}

func TestReadsAndDeletes(t *testing.T) {
	i, s := setUp(t)
	mustPass(t, i, s) // nothing there yet

	write(t, i, messagesFile, "\n"+message("a")+"\n\n"+message("b")+"\nnot a message\n"+message("c")+"\n")
	mustPass(t, i, s)
	write(t, i, messagesFile, message("d")+"\n")
	mustPass(t, i, s)

	check(t, i, s, []string{"a", "b", "c", "d"}, 1, 0, 0)
	if left := files(t, i); len(left) != 0 {
		t.Errorf("left behind: %v", left)
	}
}

func TestMissingFolderIsNoFailure(t *testing.T) {
	i, s := setUp(t)
	if err := os.Remove(i.folder); err != nil {
		t.Fatal(err)
	}
	mustPass(t, i, s)
}

// Even a line that lacks only its newline is refused: the SDK has told that it was not kept.
func TestCutOffLineIsRefused(t *testing.T) {
	whole := message("b")
	for name, rest := range map[string]string{"half": whole[:len(whole)/2], "without newline": whole} {
		t.Run(name, func(t *testing.T) {
			i, s := setUp(t)
			write(t, i, messagesFile, message("a")+"\n"+rest)
			mustPass(t, i, s)
			write(t, i, messagesFile, "\n"+message("c")+"\n")
			mustPass(t, i, s)
			check(t, i, s, []string{"a", "c"}, 1, 0, 0)
		})
	}
}

func TestCountsWhatTheSDKDropped(t *testing.T) {
	i, s := setUp(t)
	write(t, i, droppedFile, "mmeme")
	mustPass(t, i, s)
	mustPass(t, i, s)
	write(t, i, droppedFile, "e")
	mustPass(t, i, s)
	check(t, i, s, nil, 0, 3, 3)
}

// A writer is half-way through a line when the file is taken away.
func TestWaitsForAWriter(t *testing.T) {
	i, s := setUp(t)
	writer, err := os.OpenFile(filepath.Join(i.folder, messagesFile), os.O_APPEND|os.O_CREATE|os.O_WRONLY, 0o600)
	if err != nil {
		t.Fatal(err)
	}
	defer writer.Close()
	if err := syscall.Flock(int(writer.Fd()), syscall.LOCK_SH); err != nil {
		t.Fatal(err)
	}
	line := message("slow")
	fmt.Fprint(writer, line[:20])

	if err := i.pass(t.Context(), s); !errors.Is(err, syscall.EWOULDBLOCK) {
		t.Errorf("got %v", err)
	}
	check(t, i, s, nil, 0, 0, 0)

	fmt.Fprint(writer, line[20:]+"\n")
	writer.Close()
	write(t, i, messagesFile, message("next")+"\n")
	mustPass(t, i, s)
	mustPass(t, i, s)
	check(t, i, s, []string{"slow", "next"}, 0, 0, 0)
}

// Storing fails in the second batch. What came before it is not read again, and the rest of that file
// comes before a newer one.
func TestGoesOnFromTheSavedPosition(t *testing.T) {
	i, s := setUp(t)
	var text strings.Builder
	var want []string
	for n := range 2*maxBatchMessages + 10 {
		want = append(want, fmt.Sprint(n))
		text.WriteString(message(want[n]) + "\n")
	}
	write(t, i, messagesFile, "bad\n"+text.String())
	s.failAt = 2
	if err := i.pass(t.Context(), s); !errors.Is(err, errSink) {
		t.Fatalf("got %v", err)
	}
	if len(s.stored) == 0 || len(s.stored) == len(want) {
		t.Fatalf("%d stored before the failure", len(s.stored))
	}

	write(t, i, messagesFile, message("new")+"\n")
	mustPass(t, i, s)
	mustPass(t, i, s)
	check(t, i, s, append(want, "new"), 1, 0, 0)
}

// The position must be saved with the messages, not after them.
func TestStoppedJustAfterSaving(t *testing.T) {
	i, s := setUp(t)
	write(t, i, messagesFile, message("a")+"\nbad\n")
	write(t, i, droppedFile, "me")
	s.dieAt = 1
	if err := i.pass(t.Context(), s); !errors.Is(err, errSink) {
		t.Fatalf("got %v", err)
	}
	s.dieAt = 3 // the first pass made two calls, one for each file
	write(t, i, droppedFile, "m")
	if err := i.pass(t.Context(), s); !errors.Is(err, errSink) {
		t.Fatalf("got %v", err)
	}
	mustPass(t, i, s)
	check(t, i, s, []string{"a"}, 1, 2, 1)
}

// Everything was saved but the file could not be deleted, which is also what a kill just before
// deleting leaves behind.
func TestFileThatCannotBeDeletedIsNotReadTwice(t *testing.T) {
	if os.Getuid() == 0 {
		t.Skip("root can write to every folder")
	}
	i, s := setUp(t)
	write(t, i, messagesFile, message("a")+"\nbad\n")
	write(t, i, droppedFile, "mme")
	for _, name := range []string{messagesFile, droppedFile} {
		if _, err := i.takeAway(filepath.Join(i.folder, name)); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.Chmod(i.folder, 0o500); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { os.Chmod(i.folder, 0o700) })
	for range 2 {
		if err := i.pass(t.Context(), s); !errors.Is(err, os.ErrPermission) {
			t.Errorf("got %v", err)
		}
	}
	check(t, i, s, []string{"a"}, 1, 2, 1)

	if err := os.Chmod(i.folder, 0o700); err != nil {
		t.Fatal(err)
	}
	write(t, i, messagesFile, message("b")+"\n")
	write(t, i, droppedFile, "m")
	mustPass(t, i, s)
	mustPass(t, i, s)
	check(t, i, s, []string{"a", "b"}, 1, 3, 1)
	if left := files(t, i); len(left) != 0 {
		t.Errorf("left behind: %v", left)
	}
}

// A writer opened the file before it was renamed, and tries again and again to lock it. When it gets the
// lock the file must be deleted already, or what it writes is lost. The moment that a wrong order would
// leave is short, so this is tried many times.
func TestLockIsHeldUntilTheFileIsDeleted(t *testing.T) {
	i, s := setUp(t)
	for _, name := range []string{messagesFile, droppedFile} {
		for range 100 {
			write(t, i, name, message("a")+"\n")
			writer, err := os.OpenFile(filepath.Join(i.folder, name), os.O_APPEND|os.O_WRONLY, 0)
			if err != nil {
				t.Fatal(err)
			}
			links := make(chan uint64, 1)
			s.during = func() {
				go func() {
					for syscall.Flock(int(writer.Fd()), syscall.LOCK_SH|syscall.LOCK_NB) != nil {
					}
					var info syscall.Stat_t
					_ = syscall.Fstat(int(writer.Fd()), &info)
					links <- uint64(info.Nlink)
				}()
			}
			mustPass(t, i, s)
			if n := <-links; n != 0 {
				t.Fatalf("a writer got into %s before it was deleted", name)
			}
			writer.Close()
		}
	}
}

func TestLargeMessagesMakeSmallBatches(t *testing.T) {
	const size = 100 << 10
	text := message("a")
	text += strings.Repeat(" ", size-1-len(text)) + "\n"
	l, err := newLines(strings.NewReader(strings.Repeat(text, 100)), 0)
	if err != nil {
		t.Fatal(err)
	}
	b, err := l.nextBatch()
	if err != nil || b.end < maxBatchBytes || b.end > maxBatchBytes+size || maxBatchBytes > 4<<20 {
		t.Errorf("a batch of %d bytes, %v", b.end, err)
	}
}

func TestLongLines(t *testing.T) {
	i, s := setUp(t)
	longest := message("longest")
	longest += strings.Repeat(" ", event.MaxLine-len(longest))
	write(t, i, messagesFile, longest+"\n"+longest+" \n"+message("after")+"\n")
	mustPass(t, i, s)
	check(t, i, s, []string{"longest", "after"}, 1, 0, 0)
}

// repeated is a file of one letter that takes no memory itself.
type repeated struct{ left int }

func (r *repeated) Read(p []byte) (int, error) {
	if r.left == 0 {
		return 0, io.EOF
	}
	n := min(len(p), r.left)
	for i := range p[:n] {
		p[i] = 'x'
	}
	r.left -= n
	return n, nil
}

func (r *repeated) Seek(int64, int) (int64, error) { return 0, nil }

func TestHugeLineIsNotKeptInMemory(t *testing.T) {
	const size = 256 << 20
	var before, after runtime.MemStats
	runtime.ReadMemStats(&before)
	l, err := newLines(&repeated{size}, 0)
	if err != nil {
		t.Fatal(err)
	}
	b, err := l.nextBatch()
	runtime.ReadMemStats(&after)
	if err != nil || len(b.refused) != 1 || b.end != size {
		t.Fatalf("got %v, %v", b, err)
	}
	if used := after.TotalAlloc - before.TotalAlloc; used > 8<<20 {
		t.Errorf("%d bytes allocated", used)
	}
}

// What is not an ordinary file must neither stop storing nor be read, whichever of the names it has.
func TestOtherThingsThanFiles(t *testing.T) {
	outside := filepath.Join(t.TempDir(), "outside")
	if err := os.WriteFile(outside, []byte(message("outside")+"\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	pipe := filepath.Join(t.TempDir(), "pipe")
	if err := syscall.Mkfifo(pipe, 0o600); err != nil {
		t.Fatal(err)
	}
	for name, test := range map[string]struct {
		put  func(path string) error
		stay bool
	}{
		"link":           {put: func(path string) error { return os.Symlink(outside, path) }},
		"link to a pipe": {put: func(path string) error { return os.Symlink(pipe, path) }},
		"broken link":    {put: func(path string) error { return os.Symlink("nowhere", path) }},
		"pipe":           {put: func(path string) error { return syscall.Mkfifo(path, 0o600) }},
		"folder":         {put: func(path string) error { return os.Mkdir(path, 0o700) }, stay: true},
	} {
		for _, file := range []string{messagesFile, messagesFile + takenMark + "1", droppedFile, droppedFile + takenMark + "1"} {
			t.Run(name+" "+file, func(t *testing.T) {
				i, s := setUp(t)
				var log strings.Builder
				i.log = slog.New(slog.NewTextHandler(&log, nil))
				path := filepath.Join(i.folder, file)
				if err := test.put(path); err != nil {
					t.Fatal(err)
				}
				for range 3 {
					mustPass(t, i, s)
				}
				if _, err := os.Lstat(path); (err == nil) != test.stay {
					t.Errorf("still there: %v, want %v", err == nil, test.stay)
				}
				if lines := strings.Count(log.String(), "\n"); lines != 1 {
					t.Errorf("logged %d times:\n%s", lines, log.String())
				}

				// What an SDK writes is still read, unless the folder has the very name it writes to.
				want := []string{}
				if !test.stay || file != messagesFile {
					write(t, i, messagesFile, message("a")+"\n")
					mustPass(t, i, s)
					want = append(want, "a")
				}
				if !slices.Equal(s.stored, want) {
					t.Errorf("stored %q, want %q", s.stored, want)
				}
			})
		}
	}
	if text, err := os.ReadFile(outside); err != nil || string(text) != message("outside")+"\n" {
		t.Errorf("the file outside was changed: %q %v", text, err)
	}
	if _, err := os.Lstat(pipe); err != nil {
		t.Error(err)
	}
}

// Something else came in the place of the file after it was looked at.
func TestOpensOnlyOrdinaryFiles(t *testing.T) {
	folder := t.TempDir()
	link, pipe := filepath.Join(folder, "link"), filepath.Join(folder, "pipe")
	if err := errors.Join(os.WriteFile(folder+"/file", []byte("a"), 0o600), os.Symlink("file", link), syscall.Mkfifo(pipe, 0o600)); err != nil {
		t.Fatal(err)
	}
	for _, path := range []string{link, pipe, folder, "/dev/null"} {
		if file, err := openOrdinary(path); err == nil {
			file.Close()
			t.Errorf("%s was opened", path)
		}
	}
}

// A file without permission to read it keeps its name, so that it does not grow for ever, and the others go on.
func TestFileThatCannotBeRead(t *testing.T) {
	if os.Getuid() == 0 {
		t.Skip("root can read every file")
	}
	for _, name := range []string{messagesFile, messagesFile + takenMark + "1"} {
		t.Run(name, func(t *testing.T) {
			i, s := setUp(t)
			write(t, i, name, message("a")+"\n")
			path := filepath.Join(i.folder, name)
			if err := os.Chmod(path, 0); err != nil {
				t.Fatal(err)
			}
			write(t, i, droppedFile, "m")
			want := []string(nil)
			if name != messagesFile {
				write(t, i, messagesFile, message("b")+"\n")
				want = []string{"b"}
			}
			for range 2 {
				if err := i.pass(t.Context(), s); !errors.Is(err, os.ErrPermission) {
					t.Errorf("got %v", err)
				}
			}
			check(t, i, s, want, 0, 1, 0)
			if left := files(t, i); !slices.Equal(left, []string{name}) {
				t.Errorf("the folder has %v", left)
			}
			if reason, since := i.Waiting(); reason == "" || since.IsZero() {
				t.Errorf("got %q since %v", reason, since)
			}

			if err := os.Chmod(path, 0o600); err != nil {
				t.Fatal(err)
			}
			mustPass(t, i, s)
			check(t, i, s, append(want, "a"), 0, 1, 0)
			if reason, _ := i.Waiting(); reason != "" {
				t.Errorf("got %q", reason)
			}
		})
	}
}

// Another file must not come in between: the position is saved for one.
func TestFileThatWasReadInPartComesFirst(t *testing.T) {
	i, s := setUp(t)
	i.log = slog.New(slog.DiscardHandler)
	var text strings.Builder
	for range maxBatchMessages + 1 {
		text.WriteString(message("a") + "\n")
	}
	write(t, i, messagesFile+takenMark+"2", text.String())
	s.failAt = 2
	if err := i.pass(t.Context(), s); !errors.Is(err, errSink) {
		t.Fatal(err)
	}
	write(t, i, messagesFile+takenMark+"1", message("b")+"\n")
	mustPass(t, i, s)
	mustPass(t, i, s)
	if n := len(s.stored); n != maxBatchMessages+2 || s.stored[n-1] != "b" {
		t.Errorf("%d stored, the last is %q", n, s.stored[n-1])
	}
}
