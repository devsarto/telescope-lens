package main

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"syscall"
)

// locks keep a second lensd away from the same inbox and from the same database: two of them would lose
// or double messages. The system lets go of them when the program ends, however it ends.
type locks []*os.File

func lockAll(inbox, database string) (locks, error) {
	for _, folder := range []string{inbox, filepath.Dir(database)} {
		if err := os.MkdirAll(folder, 0o700); err != nil {
			return nil, err
		}
	}
	// The folder itself is locked, so this works when it cannot be written to.
	folder, err := lock(inbox, os.O_RDONLY)
	if err != nil {
		return nil, err
	}
	// Not the database file: closing it anywhere in this program would undo SQLite's own locks.
	file, err := lock(database+".lock", os.O_RDWR|os.O_CREATE)
	if err != nil {
		return nil, errors.Join(err, folder.Close())
	}
	return locks{folder, file}, nil
}

func lock(path string, flags int) (*os.File, error) {
	file, err := os.OpenFile(path, flags, 0o600)
	if err != nil {
		return nil, err
	}
	err = syscall.Flock(int(file.Fd()), syscall.LOCK_EX|syscall.LOCK_NB)
	if errors.Is(err, syscall.EWOULDBLOCK) {
		err = fmt.Errorf("another lensd is using %s: stop that one first", path)
	}
	if err != nil {
		return nil, errors.Join(err, file.Close())
	}
	return file, nil
}

// check fails when a locked file or folder was deleted or replaced. The lock is on the old one then,
// and does not keep another lensd away from the new one.
func (l locks) check() error {
	for _, file := range l {
		locked, err := file.Stat()
		if err != nil {
			return err
		}
		now, err := os.Stat(file.Name())
		if errors.Is(err, os.ErrNotExist) || err == nil && !os.SameFile(locked, now) {
			return fmt.Errorf("%s was deleted or replaced", file.Name())
		}
	}
	return nil
}

func (l locks) close() {
	for _, file := range l {
		file.Close()
	}
}
