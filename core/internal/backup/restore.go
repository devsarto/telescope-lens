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

// Restore makes the database and its key file of a copy. reserve is how many bytes of the disk stay free.
func (s *Source) Restore(ctx context.Context, name, database string, reserve int64) error {
	if err := Check(database); err != nil {
		return err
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
	key, err := readKey(archive, secret.Beside(database).Path)
	if err != nil {
		return err
	}
	ready := database + restoring
	defer os.Remove(ready) // when it did not get its name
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
	return putInPlace(key, database)
}

// readKey refuses when another key file is there. The same one is from a restore that was killed just before its end.
func readKey(archive *tar.Reader, path string) ([]byte, error) {
	if _, err := next(archive, nameOfKey); err != nil {
		return nil, err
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

func next(archive *tar.Reader, name string) (size int64, err error) {
	header, err := archive.Next()
	if err == io.EOF || err == nil && header.Name != name {
		return 0, fmt.Errorf("%s is not in the copy where it should be", name)
	}
	if err != nil {
		return 0, err
	}
	return header.Size, nil
}

func writeDatabase(archive *tar.Reader, path string, reserve int64) error {
	size, err := next(archive, nameOfDatabase)
	if err != nil {
		return err
	}
	if err := os.Remove(path); err != nil && !errors.Is(err, fs.ErrNotExist) {
		return err
	}
	if err := checkRoom(filepath.Dir(path), size, reserve); err != nil {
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
