package db

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"syscall"
)

var (
	ErrReplaced = errors.New("the database file was deleted or replaced while it was open")
	ErrNoRoom   = errors.New("storing waits, the disk is almost full")
)

// File watches the database's file from outside, for what SQLite does not see: it goes on writing to a
// file that was deleted, it needs free space even to delete rows, and it grows without end.
type File struct {
	path    string
	opened  os.FileInfo
	reserve int64
	limit   limit
}

// Watch is called just after Open. reserve is how many bytes of the disk must stay free; 0 turns that off. maxSize
// is how many the database may take.
func Watch(path string, reserve, maxSize int64) (*File, error) {
	info, err := os.Stat(path)
	if err != nil {
		return nil, fmt.Errorf("watch the database: %w", err)
	}
	return &File{path: path, opened: info, reserve: reserve, limit: limit{max: maxSize}}, nil
}

// CheckSame returns ErrReplaced when the path no longer leads to the file that was opened. Only a
// restart helps then.
func (f *File) CheckSame() error {
	now, err := os.Stat(f.path)
	if err == nil && os.SameFile(f.opened, now) || err != nil && !errors.Is(err, os.ErrNotExist) {
		return nil
	}
	return fmt.Errorf("%w: %s", ErrReplaced, f.path)
}

// CheckRoom returns ErrNoRoom when less than the reserve is free.
func (f *File) CheckRoom() error {
	if f.reserve == 0 {
		return nil
	}
	free, err := FreeBytes(filepath.Dir(f.path))
	if err != nil {
		return err
	}
	if free < f.reserve {
		return fmt.Errorf("%w: %d MB free, %d MB must stay free", ErrNoRoom, free>>20, f.reserve>>20)
	}
	return nil
}

// FreeBytes is how much room the disk of a folder has.
func FreeBytes(folder string) (int64, error) {
	var disk syscall.Statfs_t
	if err := syscall.Statfs(folder, &disk); err != nil {
		return 0, fmt.Errorf("read the free space: %w", err)
	}
	return int64(disk.Bavail) * disk.Bsize, nil
}
