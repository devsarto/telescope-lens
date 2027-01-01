package backup

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"syscall"
	"time"

	"lensd/internal/db"
	"lensd/internal/s3"
	"lensd/internal/secret"
)

// Source is a storage with copies, seen from a server that has nothing else.
type Source struct {
	storage  *s3.Storage
	recovery []byte
}

func From(place s3.Place, recovery string) (*Source, error) {
	key, err := readRecovery(recovery)
	if err != nil {
		return nil, err
	}
	storage, err := s3.New(place)
	if err != nil {
		return nil, err
	}
	return &Source{storage: storage, recovery: key}, nil
}

// List has the oldest first.
func (s *Source) List(ctx context.Context) ([]Copy, error) { return list(ctx, s.storage.Once()) }

const restoring = ".restoring"

// Check refuses a place where a database is already, or what one left: an old -wal file would damage the new one.
func Check(database string) error {
	for _, end := range []string{"", "-wal", "-shm", "-journal"} {
		if _, err := os.Lstat(database + end); err == nil {
			return fmt.Errorf("%s is there already, and nothing is replaced: move it away, or name another file with -db", database+end)
		} else if !errors.Is(err, fs.ErrNotExist) {
			return err
		}
	}
	return nil
}

// Restore makes the database and its key file of a copy. reserve is how many bytes of the disk stay free. prepare can
// change the database, given as a path, before it gets its name: so nothing uses it without that, even after a kill.
func (s *Source) Restore(ctx context.Context, name, database string, reserve int64, prepare func(ctx context.Context, path string) error) error {
	if err := Check(database); err != nil {
		return err
	}
	at, isCopy := timeOf(name)
	if !isCopy {
		return errRenamed
	}
	file := s.storage.Get(ctx, name)
	defer file.Close()
	opened, err := open(file, s.recovery)
	if err != nil {
		return err
	}
	pressed, err := gzip.NewReader(opened)
	if err != nil {
		return err
	}
	archive := tar.NewReader(pressed)
	key, err := readKey(archive, at, secret.Beside(database).Path)
	if err != nil {
		return err
	}
	ready := database + restoring
	defer removeAll(ready) // when it did not get its name
	if err := writeDatabase(archive, ready, reserve); err != nil {
		return err
	}
	// Only the end of the copy says that it was not cut.
	if _, err := io.Copy(io.Discard, pressed); err != nil {
		return err
	}
	if err := db.CheckWhole(ctx, ready); err != nil {
		return fmt.Errorf("the copy cannot be used: %w", err)
	}
	if err := prepare(ctx, ready); err != nil {
		return err
	}
	if _, err := os.Lstat(ready + "-wal"); err == nil {
		return errors.New("the changes to the restored database were not finished")
	}
	return putInPlace(key, database)
}

var errRenamed = errors.New("the name of this copy is not the one it was made with, so somebody has renamed it in the storage: " +
	"it is not from the time that it says. Name another one")

// removeAll includes what SQLite makes beside a database. An old -wal file would be taken for one of a new database.
func removeAll(path string) error {
	for _, end := range []string{"-wal", "-shm", ""} {
		if err := os.Remove(path + end); err != nil && !errors.Is(err, fs.ErrNotExist) {
			return err
		}
	}
	return nil
}

// readKey refuses when another key file is there. The same one is from a restore that was killed just before its end.
func readKey(archive *tar.Reader, at time.Time, path string) ([]byte, error) {
	header, err := next(archive, nameOfKey)
	if err != nil {
		return nil, err
	}
	if !header.ModTime.Equal(at) {
		return nil, fmt.Errorf("%w. It was made on %s", errRenamed, header.ModTime.UTC().Format("2006-01-02 at 15:04 UTC"))
	}
	key, err := io.ReadAll(io.LimitReader(archive, secret.Size+1))
	if err != nil {
		return nil, err
	}
	there, err := os.ReadFile(path)
	if err == nil && !bytes.Equal(there, key) {
		return nil, fmt.Errorf("%s is there already, and is another key than the one in the copy: move it away", path)
	}
	if err != nil && !errors.Is(err, fs.ErrNotExist) {
		return nil, err
	}
	return key, nil
}

func next(archive *tar.Reader, name string) (*tar.Header, error) {
	header, err := archive.Next()
	if err == io.EOF || err == nil && header.Name != name {
		err = fmt.Errorf("%s is not in the copy where it should be", name)
	}
	return header, err
}

func writeDatabase(archive *tar.Reader, path string, reserve int64) error {
	header, err := next(archive, nameOfDatabase)
	if err != nil {
		return err
	}
	if err := removeAll(path); err != nil {
		return err
	}
	if err := checkRoom(filepath.Dir(path), header.Size, reserve); err != nil {
		return err
	}
	return writeNew(path, archive)
}

// writeNew makes a file that only its user can read, and waits until it is on the disk.
func writeNew(path string, from io.Reader) error {
	file, err := os.OpenFile(path, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return err
	}
	_, err = io.Copy(file, from)
	return errors.Join(err, GiveToOwner(file), file.Sync(), file.Close())
}

// putInPlace has the key there first: a database without its key would lose the connections, and a key without a
// database does no harm.
func putInPlace(key []byte, database string) error {
	path := secret.Beside(database).Path
	if _, err := os.Lstat(path); errors.Is(err, fs.ErrNotExist) {
		ready := path + restoring
		defer os.Remove(ready)
		if err := os.Remove(ready); err != nil && !errors.Is(err, fs.ErrNotExist) {
			return err
		}
		if err := writeNew(ready, bytes.NewReader(key)); err != nil {
			return err
		}
		if err := os.Link(ready, path); err != nil {
			return err
		}
	}
	if err := Check(database); err != nil {
		return err
	}
	// Link, because Rename would replace a file that came just now.
	if err := os.Link(database+restoring, database); err != nil {
		return err
	}
	folder, err := os.Open(filepath.Dir(database))
	if err != nil {
		return err
	}
	return errors.Join(folder.Sync(), folder.Close())
}

// GiveToOwner is for a command that root runs: lensd runs as another user, to whom the folder belongs, and could not
// read the file otherwise.
func GiveToOwner(file *os.File) error {
	if os.Geteuid() != 0 {
		return nil
	}
	folder, err := os.Stat(filepath.Dir(file.Name()))
	if err != nil {
		return err
	}
	owner := folder.Sys().(*syscall.Stat_t)
	return file.Chown(int(owner.Uid), int(owner.Gid))
}
