package inbox

import (
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"time"
)

const takenMark = ".taken-"

// take returns a file that no writer can write to any more, or nil when nothing waits. A file that
// was not finished earlier comes before a new one. Closing the file lets go of the lock.
//
// There can be a file and an error: one that was taken earlier cannot be read, and must not hold up the others.
func (i *Inbox) take(ctx context.Context, name string) (*os.File, error) {
	path, unreadable, err := i.findTaken(ctx, name)
	if err == nil && path == "" {
		path, err = i.takeAway(filepath.Join(i.folder, name))
	}
	if err != nil || path == "" {
		return nil, errors.Join(unreadable, err)
	}
	file, err := openOrdinary(path)
	if err != nil {
		return nil, errors.Join(unreadable, err)
	}
	if err := lock(file); err != nil {
		return nil, errors.Join(unreadable, err, file.Close())
	}
	return file, unreadable
}

// findTaken prefers the file that was read in part, even when it cannot be read now: only one position is saved, and
// with another file in between its messages would be stored twice. Of the others it passes over what cannot be read.
func (i *Inbox) findTaken(ctx context.Context, name string) (path string, unreadable, err error) {
	paths, err := i.listTaken(name)
	if err != nil {
		return "", nil, err
	}
	for _, path := range paths {
		if offset, err := readOffset(ctx, i.db, name, filepath.Base(path)); offset > 0 || err != nil {
			return path, nil, err
		}
	}
	for _, path := range paths {
		err := canRead(path)
		if err == nil {
			return path, unreadable, nil
		}
		unreadable = errors.Join(unreadable, err)
	}
	return "", unreadable, nil
}

func (i *Inbox) listTaken(name string) (paths []string, err error) {
	entries, err := os.ReadDir(i.folder)
	if errors.Is(err, fs.ErrNotExist) {
		return nil, nil // the SDK makes the folder when it has something to write
	}
	if err != nil {
		return nil, err
	}
	for _, entry := range entries {
		if !strings.HasPrefix(entry.Name(), name+takenMark) {
			continue
		}
		path := filepath.Join(i.folder, entry.Name())
		info, err := i.lookAt(path)
		if err != nil {
			return nil, err
		}
		if info != nil {
			paths = append(paths, path)
		}
	}
	return paths, nil
}

// takeAway renames the file. The new name is never used twice, because the saved position belongs to
// a name. A file that cannot be read keeps its name: then the SDK's limit for its size still counts.
func (i *Inbox) takeAway(path string) (string, error) {
	info, err := i.lookAt(path)
	if err != nil || info == nil || info.Size() == 0 {
		return "", err
	}
	if err := canRead(path); err != nil {
		return "", err
	}
	taken := path + takenMark + strconv.FormatInt(time.Now().UnixNano(), 10)
	return taken, os.Rename(path, taken)
}

func canRead(path string) error {
	file, err := openOrdinary(path)
	if err != nil {
		return err
	}
	return file.Close()
}

// lookAt returns nil when there is no ordinary file. Whatever else has its name must not stop storing: a link
// or a pipe is removed, never what it leads to, and a folder is left alone.
func (i *Inbox) lookAt(path string) (fs.FileInfo, error) {
	info, err := os.Lstat(path)
	if errors.Is(err, fs.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	if info.Mode().IsRegular() {
		return info, nil
	}
	if info.IsDir() {
		if !i.folders[path] {
			i.folders[path] = true
			i.log.Warn("a folder has the name of an inbox file, and is left alone", "path", path)
		}
		return nil, nil
	}
	// Not os.Remove, which would also delete an empty folder that came in its place just now.
	if err := syscall.Unlink(path); err != nil {
		return nil, fmt.Errorf("remove %s, which is not an ordinary file: %w", path, err)
	}
	i.log.Warn("removed from the inbox, it was not an ordinary file", "path", path, "type", info.Mode().Type().String())
	return nil, nil
}

// openOrdinary does not trust the look before: something else can have come in its place. It does not follow a
// link, nor wait for the other end of a pipe.
func openOrdinary(path string) (*os.File, error) {
	file, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, err
	}
	info, err := file.Stat()
	if err == nil && !info.Mode().IsRegular() {
		err = fmt.Errorf("%s is not an ordinary file", path)
	}
	if err != nil {
		return nil, errors.Join(err, file.Close())
	}
	return file, nil
}

// lock waits a second at most. A writer holds its lock for less than a millisecond, so a longer wait
// means it was stopped half-way: the caller tries again later.
func lock(file *os.File) error {
	var err error
	for range 1000 {
		err = syscall.Flock(int(file.Fd()), syscall.LOCK_EX|syscall.LOCK_NB)
		if !errors.Is(err, syscall.EWOULDBLOCK) && !errors.Is(err, syscall.EINTR) {
			break
		}
		time.Sleep(time.Millisecond)
	}
	if err != nil {
		return fmt.Errorf("lock %s, a writer may still be in it: %w", filepath.Base(file.Name()), err)
	}
	return nil
}
