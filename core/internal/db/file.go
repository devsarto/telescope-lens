package db

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"syscall"
)

var (
	ErrReplaced = errors.New("a database file was deleted or replaced while it was open")
	ErrNoRoom   = errors.New("storing waits, the disk is almost full")
)

// File watches the database's files from outside, for what SQLite does not see: it goes on writing to a
// file that was deleted, it needs free space even to delete rows, and it grows without end.
type File struct {
	path    string
	opened  map[string]os.FileInfo // by path: the database and its -wal file
	reserve int64
	limit   limit
}

// Watch is called just after Open. reserve is how many bytes of the disk must stay free, and maxSize how many
// the database may take; 0 turns either off.
func Watch(path string, reserve, maxSize int64) (*File, error) {
	f := &File{path: path, opened: map[string]os.FileInfo{}, reserve: reserve, limit: limit{max: maxSize}}
	for _, file := range []string{path, path + "-wal"} {
		info, err := os.Stat(file)
		if file != path && errors.Is(err, os.ErrNotExist) {
			continue // some file systems cannot have one, and SQLite does without
		}
		if err != nil {
			return nil, fmt.Errorf("watch the database: %w", err)
		}
		f.opened[file] = info
	}
	size, err := f.Size()
	f.limit.least = size
	return f, err
}

// CheckSame returns ErrReplaced when a path no longer leads to the file that was opened. Only a
// restart helps then.
func (f *File) CheckSame() error {
	for path, opened := range f.opened {
		now, err := os.Stat(path)
		if errors.Is(err, os.ErrNotExist) || err == nil && !os.SameFile(opened, now) {
			return fmt.Errorf("%w: %s", ErrReplaced, path)
		}
	}
	return nil
}

// CheckRoom returns ErrNoRoom when less than the reserve is free.
func (f *File) CheckRoom() error {
	if f.reserve == 0 {
		return nil
	}
	var disk syscall.Statfs_t
	if err := syscall.Statfs(filepath.Dir(f.path), &disk); err != nil {
		return fmt.Errorf("read the free space: %w", err)
	}
	if free := int64(disk.Bavail) * disk.Bsize; free < f.reserve {
		return fmt.Errorf("%w: %d MB free, %d MB must stay free", ErrNoRoom, free>>20, f.reserve>>20)
	}
	return nil
}
