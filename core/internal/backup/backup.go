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
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"syscall"
	"time"

	"lensd/internal/db"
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
	db       *sql.DB
	database string
	key      secret.KeyFile
	reserve  int64
	storage  func(s3.Place) (*s3.Storage, error)
}

// New: reserve is how many bytes of the disk stay free while a copy is made.
func New(store *sql.DB, database string, reserve int64) *Backups {
	return &Backups{db: store, database: database, key: secret.Beside(database), reserve: reserve, storage: s3.New}
}

// WasSet is what Set has to tell.
type WasSet struct {
	Recovery string // the new recovery key; empty when the one from before stays
	Left     error  // why parts of an upload that was cut may still be in the storage from before
}

// Set tries the storage and keeps the settings.
func (b *Backups) Set(ctx context.Context, place s3.Place) (done WasSet, err error) {
	place, err = place.Complete()
	if err != nil {
		return done, err
	}
	storage, err := b.storage(place)
	if err != nil {
		return done, err
	}
	if err := storage.Try(ctx); err != nil {
		return done, err
	}
	if err := b.ensureKey(ctx); err != nil { // the lock is on its file
		return done, err
	}
	unlock, err := b.lock()
	if err != nil {
		return done, err
	}
	defer unlock()
	_, recovery, err := b.read(ctx)
	if err != nil { // there are none, or they cannot be read: then old copies need the old recovery key
		recovery = make([]byte, recoverySize)
		_, _ = rand.Read(recovery) // never fails
		done.Recovery = writeRecovery(recovery)
	}
	if err := checkFolder(ctx, storage, recovery); err != nil {
		return WasSet{}, err
	}
	done.Left = b.cleanUp(ctx)
	if err := b.save(ctx, place, recovery); err != nil {
		return WasSet{}, err
	}
	return done, nil
}

// checkFolder refuses one with copies that another key opens: the newest one there has to be ours when it is needed.
func checkFolder(ctx context.Context, storage *s3.Storage, recovery []byte) error {
	copies, err := list(ctx, storage)
	if err != nil || len(copies) == 0 {
		return err
	}
	file := storage.Get(ctx, copies[len(copies)-1].Name)
	defer file.Close()
	opened, err := open(file, recovery)
	if err == nil {
		_, err = opened.Read(make([]byte, 1))
	}
	if errors.Is(err, errOtherKey) {
		return errors.New("the folder has copies that were made with another recovery key, by another lensd or before the settings were removed: choose another folder")
	}
	return err
}

// Remove forgets the settings and the recovery key. The copies stay. left is like that of WasSet.
func (b *Backups) Remove(ctx context.Context) (left, err error) {
	unlock, err := b.lock()
	if err != nil {
		return nil, err
	}
	defer unlock()
	if _, _, err := b.read(ctx); errors.Is(err, ErrNotSet) {
		return nil, err
	}
	left = b.cleanUp(ctx)
	return left, b.deleteSettings(ctx)
}

// List has the oldest first.
func (b *Backups) List(ctx context.Context) ([]Copy, error) {
	place, _, err := b.read(ctx)
	if err != nil {
		return nil, err
	}
	storage, err := b.storage(place)
	if err != nil {
		return nil, err
	}
	return list(ctx, storage.Once())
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
	return copies, nil
}

// Made is a copy that is in the storage as a whole.
type Made struct {
	Copy
	Database int64         // its size
	Reading  time.Duration // how long the -wal file could only grow
	Left     error         // like that of WasSet; the next backup tries again
}

// Now makes a copy.
func (b *Backups) Now(ctx context.Context) (made Made, err error) {
	place, recovery, err := b.read(ctx)
	if err != nil {
		return made, err
	}
	storage, err := b.storage(place)
	if err != nil {
		return made, err
	}
	unlock, err := b.lock()
	if err != nil {
		return made, err
	}
	defer unlock()
	if _, err := list(ctx, storage); err != nil { // before all the work
		return made, err
	}

	file, err := fileWithoutName(filepath.Dir(b.database))
	if err != nil {
		return made, fmt.Errorf("make a file for the copy: %w", err)
	}
	defer file.Close()
	began := time.Now()
	made.Time = began.UTC().Truncate(time.Second)
	made.Name = newName(made.Time)
	if made.Database, err = b.write(ctx, &steadyWriter{file: file}, recovery, made.Time); err != nil {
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
	err = send(ctx, storage, made.Copy, file)
	// Also after a signal to stop: it takes a moment, and the parts would cost money until the next backup.
	cleaning, cancel := context.WithTimeout(context.WithoutCancel(ctx), time.Minute)
	defer cancel()
	made.Left = b.cleanUp(cleaning)
	return made, err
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
	if err := storage.Delete(context.WithoutCancel(ctx), c.Name); err != nil {
		return fmt.Errorf("the storage has something else than what was sent. Delete %s there, because lensd could not: %w", c.Name, err)
	}
	return errors.New("the storage has something else than what was sent, so this copy was deleted there: try again, and if it happens again use another storage")
}

// cleanUp deletes what uploads left in the storage that did not end.
func (b *Backups) cleanUp(ctx context.Context) error {
	names, err := b.uploads(ctx)
	if err != nil || len(names) == 0 {
		return err
	}
	place, _, err := b.read(ctx)
	if err != nil {
		return err
	}
	storage, err := b.storage(place)
	if err != nil {
		return err
	}
	for _, name := range names {
		if err := storage.GiveUp(ctx, name); err != nil {
			return err
		}
		if err := b.forgetUpload(ctx, name); err != nil {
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
		return nil, fmt.Errorf("the key for secrets: %w", err)
	}
	if err := syscall.Flock(int(file.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		file.Close()
		return nil, errors.New("another backup of this database is running or being set up: try again when it is done")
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

// steadyWriter has each part written to the disk at once. Otherwise the system collects them and writes many together, and
// a request of the application that records just then waits for that. Measured with 1 GB on btrfs: a third as many waited
// longer than 50 ms.
type steadyWriter struct {
	file             *os.File
	written, started int64
}

const startEvery = 1 << 20

func (s *steadyWriter) Write(p []byte) (int, error) {
	n, err := s.file.Write(p)
	s.written += int64(n)
	if s.written-s.started >= startEvery {
		const start = 2 // SYNC_FILE_RANGE_WRITE: it does not wait for the end
		// It only asks: where a file system cannot do it, the copy is as good.
		_ = syscall.SyncFileRange(int(s.file.Fd()), s.started, s.written-s.started, start)
		s.started = s.written
	}
	return n, err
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
