package inbox

import (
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
func take(folder, name string) (*os.File, error) {
	path, err := findTaken(folder, name)
	if err == nil && path == "" {
		path, err = takeAway(filepath.Join(folder, name))
	}
	if err != nil || path == "" {
		return nil, err
	}
	file, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	if err := lock(file); err != nil {
		return nil, errors.Join(err, file.Close())
	}
	return file, nil
}

func findTaken(folder, name string) (string, error) {
	entries, err := os.ReadDir(folder)
	if errors.Is(err, fs.ErrNotExist) {
		return "", nil // the SDK makes the folder when it has something to write
	}
	if err != nil {
		return "", err
	}
	for _, entry := range entries {
		if strings.HasPrefix(entry.Name(), name+takenMark) {
			return filepath.Join(folder, entry.Name()), nil
		}
	}
	return "", nil
}

// takeAway renames the file. The new name is never used twice, because the saved position belongs to
// a name.
func takeAway(path string) (string, error) {
	info, err := os.Stat(path)
	if errors.Is(err, fs.ErrNotExist) || err == nil && info.Size() == 0 {
		return "", nil
	}
	if err != nil {
		return "", err
	}
	taken := path + takenMark + strconv.FormatInt(time.Now().UnixNano(), 10)
	return taken, os.Rename(path, taken)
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
