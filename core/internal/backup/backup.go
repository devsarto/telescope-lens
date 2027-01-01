package backup

import (
	"archive/tar"
	"compress/gzip"
	"context"
	"crypto/rand"
	"database/sql"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"log/slog"
	"net"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"syscall"
	"time"

	"lensd/internal/db"
	"lensd/internal/reach"
	"lensd/internal/s3"
	"lensd/internal/secret"
)

// Copy is one in the storage.
type Copy struct {
	Name string
	Time time.Time // when it was begun
	Size int64
}

// Backups are those of one database.
type Backups struct {
	Log *slog.Logger // for what Run does, and what is deleted
	// Dialer makes the connections to the storage. near is false when somebody has set it up on the dashboard: who can log
	// in there must not get into the network behind it.
	Dialer func(near bool) *net.Dialer
	// Tell writes news for people in this transaction. nil: nobody is told.
	Tell func(ctx context.Context, tx *sql.Tx, news News) error

	db       *sql.DB
	database string
	key      secret.KeyFile
	reserve  int64
	storage  func(s3.Place) (*s3.Storage, error)
	live     *live
	clock    func() time.Time // what this machine takes for the time
}

// New: reserve is how many bytes of the disk stay free while a copy is made.
func New(store *sql.DB, database string, reserve int64) *Backups {
	return &Backups{db: store, database: database, key: secret.Beside(database), reserve: reserve, storage: s3.New, live: newLive(), clock: time.Now,
		Log: slog.New(slog.DiscardHandler), Dialer: func(near bool) *net.Dialer { return reach.Dialer(near, "lensd backup set") }}
}

func (b *Backups) open(set settings) (*s3.Storage, error) {
	storage, err := b.storage(set.Place)
	if err == nil {
		storage.Through(b.Dialer(!set.FromPage), !set.FromPage)
	}
	return storage, err
}

// WrongError is for what a person has filled in or can put right. It repeats no value.
type WrongError struct{ Err error }

func (e *WrongError) Error() string { return e.Err.Error() }
func (e *WrongError) Unwrap() error { return e.Err }

// WasSet is what Set has to tell.
type WasSet struct {
	Recovery string // the new recovery key; empty when the one from before stays
	Replaced bool   // there was another one for this place, and nothing was made with it
	Left     error  // why parts of an upload that was cut may still be in the storage from before
	Plan     Plan   // when copies are made from now on, and how many are kept
	Copies   int    // how many are in the folder already
}

// Set tries the storage and keeps the settings. It is for the command: who can run that may use near addresses.
//
// While the folder has no copy, each call makes a new recovery key: nobody knows whether the one from before was seen.
func (b *Backups) Set(ctx context.Context, place s3.Place) (WasSet, error) {
	return b.set(ctx, place, 0)
}

// SetFromPage is for somebody who is logged in to the dashboard. An address that was set with the command stays allowed.
//
// A second click sends the form again, and the browser shows only the last answer. So a call that began before another
// one saves nothing after it, in whatever order they end.
func (b *Backups) SetFromPage(ctx context.Context, place s3.Place) (WasSet, error) {
	var form int
	b.live.change(func() { b.live.forms++; form = b.live.forms })
	return b.set(ctx, place, form)
}

// set: form is the number of a form of the page, and 0 for the command.
func (b *Backups) set(ctx context.Context, place s3.Place, form int) (done WasSet, err error) {
	fromPage := form > 0
	place, err = place.Complete()
	if err != nil {
		return done, &WrongError{err}
	}
	before, err := b.read(context.WithoutCancel(ctx), b.db)
	next := settings{Place: place, FromPage: fromPage && (errors.Is(err, ErrNotSet) || before.FromPage || before.Place.Address != place.Address)}
	storage, err := b.open(next)
	if err != nil {
		return done, &WrongError{err}
	}
	if err := storage.Try(ctx); err != nil {
		return done, &WrongError{err}
	}
	storing, cancel := afterwards(ctx)
	defer cancel()
	if err := b.ensureKey(storing); err != nil { // the lock is on its file
		return done, err
	}
	unlock, err := b.lock()
	for end := time.Now().Add(3 * time.Second); fromPage && errors.Is(err, ErrBusy) && time.Now().Before(end); { // mostly the first of two clicks
		time.Sleep(20 * time.Millisecond)
		unlock, err = b.lock()
	}
	if err != nil {
		return done, err
	}
	defer unlock()
	before, err = b.read(storing, b.db)
	isNew := err != nil || !sameFolder(before.Place, place)
	isFirst := err != nil // there are none, or they cannot be read: then old copies need the old recovery key
	next.Recovery = before.Recovery
	if isFirst {
		next.Recovery = newRecovery()
	}
	copies, err := checkFolder(ctx, storage, next.Recovery)
	if err != nil {
		return WasSet{}, &WrongError{err}
	}
	if done.Replaced = !isNew && len(copies) == 0; done.Replaced {
		next.Recovery = newRecovery()
	}
	if isFirst || done.Replaced {
		done.Recovery = writeRecovery(next.Recovery)
	}
	if ctx.Err() != nil { // who asked has left, and would not see the recovery key
		return WasSet{}, &WrongError{ctx.Err()}
	}
	isLast := true
	b.live.change(func() { isLast = form == 0 || form == b.live.forms })
	if !isLast {
		return WasSet{}, &WrongError{errors.New("this form was sent again after that, and only the last one counts")}
	}
	held, err := isRestored(storing, b.db)
	if err != nil {
		return WasSet{}, err
	}
	if done.Plan, err = b.planFor(storing, isNew || held, len(copies)); err != nil {
		return WasSet{}, err
	}
	if err := b.save(storing, next, done.Plan, isNew || held); err != nil {
		return WasSet{}, err
	}
	done.Copies = len(copies)
	b.forgetSeen()
	from := storage
	if isNew && before.Recovery != nil {
		if from, err = b.open(before); err != nil {
			return done, nil // that one could not be used either
		}
	}
	done.Left = b.cleanUp(ctx, from)
	return done, nil
}

func newRecovery() []byte {
	key := make([]byte, recoverySize)
	_, _ = rand.Read(key) // never fails
	return key
}

func sameFolder(a, b s3.Place) bool {
	return a.Address == b.Address && a.Bucket == b.Bucket && a.Folder == b.Folder
}

// planFor is the plan from now on. Nobody has been told that copies go that are in the folder already, so they stay.
func (b *Backups) planFor(ctx context.Context, isNew bool, copies int) (Plan, error) {
	before, ok, err := readPlan(ctx, b.db)
	if err != nil {
		return before, err
	}
	plan := before
	if !ok {
		plan = Plan{At: defaultAt, Zone: zoneHere(), Keep: defaultKeep}
	}
	if !ok || isNew {
		plan.Keep, plan.KeepAll, plan.Since = max(plan.Keep, copies), false, b.clock().UnixMilli()
		return plan, nil
	}
	h, err := readHistory(ctx, b.db)
	plan.Since = before.sinceAfter(h, b.clock())
	return plan, err
}

// afterwards is for what has to be done also when ctx has ended: then in 5 seconds, because somebody waits for that.
func afterwards(ctx context.Context) (context.Context, context.CancelFunc) {
	after, cancel := context.WithTimeout(context.WithoutCancel(ctx), time.Minute)
	stop := context.AfterFunc(ctx, func() { time.AfterFunc(5*time.Second, cancel) })
	return after, func() { stop(); cancel() }
}

// checkFolder refuses one with copies that another key opens: the newest one there has to be ours when it is needed.
func checkFolder(ctx context.Context, storage *s3.Storage, recovery []byte) ([]Copy, error) {
	copies, err := list(ctx, storage)
	if err != nil || len(copies) == 0 {
		return copies, err
	}
	return copies, checkKey(ctx, storage, copies[len(copies)-1].Name, recovery)
}

var errOtherLens = errors.New("the folder has copies that were made with another recovery key, by another Lens or before the settings were removed. " +
	"Each Lens needs a folder of its own: enter another folder")

// checkKey reads only the beginning of a copy.
func checkKey(ctx context.Context, storage *s3.Storage, name string, recovery []byte) error {
	file := storage.Get(ctx, name)
	defer file.Close()
	opened, err := open(file, recovery)
	if err == nil {
		_, err = opened.Read(make([]byte, 1))
	}
	if errors.Is(err, errOtherKey) {
		return errOtherLens
	}
	return err
}

// checkNewest is before each copy: two servers can have been set up with the same folder while it was empty. One that is
// damaged or strange is no reason to make none.
func (b *Backups) checkNewest(ctx context.Context, storage *s3.Storage, copies []Copy, recovery []byte) error {
	h, err := readHistory(ctx, b.db)
	if err != nil {
		return err
	}
	unchecked, err := readUnchecked(ctx, b.db)
	if err != nil || len(copies) == 0 {
		return err
	}
	newest := copies[len(copies)-1].Name
	if newest == h.Name || slices.Contains(unchecked, newest) {
		return nil
	}
	if err := checkKey(ctx, storage, newest, recovery); errors.Is(err, errOtherLens) {
		return err
	}
	return nil
}

// Remove forgets the settings and the recovery key. The copies stay. left is like that of WasSet.
func (b *Backups) Remove(ctx context.Context) (left, err error) {
	unlock, err := b.lock()
	if err != nil {
		return nil, err
	}
	defer unlock()
	set, err := b.read(ctx, b.db)
	if errors.Is(err, ErrNotSet) {
		return nil, err
	}
	if left = err; err == nil {
		var storage *s3.Storage
		if storage, left = b.open(set); left == nil {
			left = b.cleanUp(ctx, storage)
		}
	}
	return left, b.deleteSettings(ctx)
}

// List has the oldest first.
func (b *Backups) List(ctx context.Context) ([]Copy, error) {
	_, copies, err := b.listWithPlace(ctx)
	return copies, err
}

func (b *Backups) listWithPlace(ctx context.Context) (s3.Place, []Copy, error) {
	set, err := b.read(ctx, b.db)
	if err != nil {
		return set.Place, nil, err
	}
	storage, err := b.open(set)
	if err != nil {
		return set.Place, nil, err
	}
	copies, err := list(ctx, storage.Once())
	return set.Place, copies, err
}

const (
	nameBegin = "lensd-"
	nameTime  = "20060102T150405Z"
)

var goodName = regexp.MustCompile(`^lensd-(\d{8}T\d{6}Z)-[a-z2-7]{8}\.backup$`)

// newName sorts by time. The letters keep two copies of one second apart.
func newName(now time.Time) string {
	return nameBegin + now.UTC().Format(nameTime) + "-" + strings.ToLower(rand.Text()[:8]) + ".backup"
}

func timeOf(name string) (at time.Time, isCopy bool) {
	parts := goodName.FindStringSubmatch(name)
	if parts == nil {
		return at, false
	}
	at, err := time.Parse(nameTime, parts[1])
	return at, err == nil
}

func list(ctx context.Context, storage *s3.Storage) ([]Copy, error) {
	files, err := storage.List(ctx, nameBegin)
	if err != nil {
		return nil, err
	}
	var copies []Copy
	for _, file := range files {
		if at, isCopy := timeOf(file.Name); isCopy {
			copies = append(copies, Copy{Name: file.Name, Time: at, Size: file.Size})
		}
	}
	slices.SortFunc(copies, func(a, b Copy) int { return strings.Compare(a.Name, b.Name) })
	// A file that came while the pages were read can be on two of them, and must not count twice.
	return slices.CompactFunc(copies, func(a, b Copy) bool { return a.Name == b.Name }), nil
}

// Made is a copy that is in the storage as a whole.
type Made struct {
	Copy
	Database   int64         // its size
	Reading    time.Duration // how long the -wal file could only grow
	Left       error         // like that of WasSet; the next backup tries again
	Deleted    int           // old copies
	NotDeleted error         // why old copies are still there
}

// ErrBusy is when a lensd or a command is at work in the same storage.
var ErrBusy = errors.New("another backup of this database is running or being set up: try again when it is done")

// Now makes a copy, and then deletes old ones.
func (b *Backups) Now(ctx context.Context) (made Made, err error) {
	unlock, err := b.lock()
	if err != nil {
		return made, err
	}
	defer unlock()
	return b.nowLocked(ctx)
}

// nowLocked also notes for the page how it went.
func (b *Backups) nowLocked(ctx context.Context) (made Made, err error) {
	set, err := b.read(ctx, b.db)
	if errors.Is(err, ErrNotSet) {
		return made, err
	}
	held, problem := isRestored(ctx, b.db)
	if problem != nil {
		return made, problem
	}
	if held {
		return made, ErrRestored
	}
	var storage *s3.Storage
	if err == nil {
		storage, err = b.open(set)
	}
	if err == nil {
		made, err = b.make(ctx, storage, set.Recovery)
	}
	if err != nil && errors.Is(ctx.Err(), context.DeadlineExceeded) {
		err = errors.New("it took too long: the line to the storage is too slow, or the storage is")
	}
	// Also after a signal to stop: it takes a moment, and parts of a cut upload would cost money until the next backup.
	after, cancel := afterwards(ctx)
	defer cancel()
	isGood := err == nil
	if isGood {
		err = b.noteMaking(time.Time{}, func() error { return b.noteGood(after, made.Copy) })
	} else if !errors.Is(ctx.Err(), context.Canceled) { // that somebody has stopped it says nothing about the storage
		err = errors.Join(err, b.noteMaking(time.Time{}, func() error {
			return b.changeHistory(after, func(h *history) { h.Failed, h.Reason = b.clock().UnixMilli(), err.Error() })
		}))
	}
	if storage != nil {
		made.Left = b.cleanUp(after, storage)
	}
	if err != nil || !isGood {
		return made, err
	}
	made.Deleted, made.NotDeleted = b.deleteOld(ctx, set.Place, storage, made.Copy)
	if made.NotDeleted != nil && ctx.Err() == nil {
		err = b.changeHistory(ctx, func(h *history) { h.NotDeleted = made.NotDeleted.Error() })
	}
	return made, err
}

func (b *Backups) make(ctx context.Context, storage *s3.Storage, recovery []byte) (made Made, err error) {
	copies, err := list(ctx, storage) // before all the work
	if err == nil {
		err = b.checkNewest(ctx, storage, copies, recovery)
	}
	if err != nil {
		return made, err
	}
	file, err := fileWithoutName(filepath.Dir(b.database))
	if err != nil {
		return made, fmt.Errorf("make a file for the copy: %w", err)
	}
	defer file.Close()
	began := time.Now()
	made.Time = b.clock().UTC().Truncate(time.Second)
	made.Name = newName(made.Time)
	if made.Database, err = b.write(ctx, file, recovery, made.Time); err != nil {
		return made, err
	}
	made.Reading = time.Since(began)
	info, err := file.Stat()
	if err != nil {
		return made, err
	}
	made.Size = info.Size()

	if err := b.noteUpload(ctx, made.Name); err != nil {
		return made, err
	}
	return made, send(ctx, storage, made.Copy, file)
}

// send also checks what has arrived.
func send(ctx context.Context, storage *s3.Storage, c Copy, file io.ReaderAt) error {
	if err := storage.Put(ctx, c.Name, file, c.Size); err != nil {
		return err
	}
	same, err := storage.Same(ctx, c.Name, file, c.Size)
	if err != nil {
		return fmt.Errorf("the copy is in the storage, and it could not be checked there: %w", err)
	}
	if same {
		return nil
	}
	// It would be the newest one, and the one that is restored.
	deleting, cancel := afterwards(ctx)
	defer cancel()
	if err := storage.Delete(deleting, c.Name); err != nil {
		return fmt.Errorf("the storage has something else than what was sent. Delete %s there, because lensd could not: %w", c.Name, err)
	}
	return errors.New("the storage has something else than what was sent, so this copy was deleted there: try again, and if it happens again use another storage")
}

// cleanUp deletes what uploads left in the storage that did not end. A file that was not checked stays, with its note:
// nobody knows whether it is good. It goes after the next good copy.
func (b *Backups) cleanUp(ctx context.Context, storage *s3.Storage) error {
	uploads, err := readUploads(ctx, b.db)
	if err != nil {
		return err
	}
	for _, upload := range uploads {
		if err := storage.GiveUp(ctx, upload.name); err != nil {
			return err
		}
		if !upload.isGood {
			if _, err := storage.Size(ctx, upload.name); err == nil {
				continue
			} else if !errors.Is(err, s3.ErrNoFile) {
				return err
			}
		}
		if err := b.forgetUpload(ctx, upload.name); err != nil {
			return err
		}
	}
	return nil
}

// lock keeps two backups apart: each would take the upload of the other for one that was cut. It is on the key file,
// which is there as soon as there are settings, and which belongs to the right user.
func (b *Backups) lock() (unlock func(), err error) {
	file, err := os.Open(b.key.Path)
	if errors.Is(err, fs.ErrNotExist) {
		return func() {}, nil
	}
	if err != nil {
		return nil, fmt.Errorf("the key for secrets cannot be read: %w", err)
	}
	if err := syscall.Flock(int(file.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		file.Close()
		return nil, ErrBusy
	}
	return func() { file.Close() }, nil
}

// fileWithoutName is gone when it is closed, or when the program is killed. It is not in /tmp, which can be in memory.
func fileWithoutName(folder string) (*os.File, error) {
	file, err := os.CreateTemp(folder, ".lensd-backup-")
	if err != nil {
		return nil, err
	}
	if err := os.Remove(file.Name()); err != nil {
		return nil, errors.Join(err, file.Close())
	}
	return file, nil
}

const (
	nameOfKey      = "lens.key"
	nameOfDatabase = "lens.sqlite"
)

// write makes the whole copy. Only the last Close makes it one that opens.
func (b *Backups) write(ctx context.Context, file io.Writer, recovery []byte, at time.Time) (size int64, err error) {
	key, err := os.ReadFile(b.key.Path)
	if err != nil {
		return 0, fmt.Errorf("read the key for secrets: %w", err)
	}
	room := &roomWriter{to: file, folder: filepath.Dir(b.database), reserve: b.reserve}
	if err := room.check(); err != nil {
		return 0, err
	}
	sealed, err := seal(room, recovery)
	if err != nil {
		return 0, err
	}
	// The fastest level: the database is held open meanwhile. The usual one needs three times as long and saves a tenth.
	pressed, err := gzip.NewWriterLevel(sealed, gzip.BestSpeed)
	if err != nil {
		return 0, err
	}
	archive := tar.NewWriter(pressed)
	if err := archive.WriteHeader(&tar.Header{Name: nameOfKey, Mode: 0o600, Size: int64(len(key)), ModTime: at}); err != nil {
		return 0, err
	}
	if _, err := archive.Write(key); err != nil {
		return 0, err
	}
	err = db.ReadWhole(ctx, b.database, func(bytes int64) (io.Writer, error) {
		size = bytes
		return archive, archive.WriteHeader(&tar.Header{Name: nameOfDatabase, Mode: 0o600, Size: bytes, ModTime: at})
	})
	if err != nil {
		return 0, err
	}
	for _, part := range []io.Closer{archive, pressed, sealed} {
		if err := part.Close(); err != nil {
			return 0, err
		}
	}
	return size, nil
}

// roomWriter stops before the disk is full: lensd needs room on it too.
type roomWriter struct {
	to      io.Writer
	folder  string
	reserve int64
	since   int // bytes, since it looked
}

const lookEvery = 1 << 20

func (r *roomWriter) Write(p []byte) (int, error) {
	if r.since += len(p); r.since >= lookEvery {
		r.since = 0
		if err := r.check(); err != nil {
			return 0, err
		}
	}
	return r.to.Write(p)
}

func (r *roomWriter) check() error { return checkRoom(r.folder, 0, r.reserve) }

// checkRoom is for needed more bytes.
func checkRoom(folder string, needed, reserve int64) error {
	free, err := db.FreeBytes(folder)
	if err != nil || free >= needed+reserve {
		return err
	}
	text := fmt.Sprintf("there is not enough room on the disk of %s: %d MB are free, and %d MB must stay free", folder, free>>20, reserve>>20)
	if needed > 0 {
		text += fmt.Sprintf(" besides the %d MB of the database", needed>>20)
	}
	return errors.New(text)
}
