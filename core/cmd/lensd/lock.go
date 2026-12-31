package main

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"syscall"
)

// lockAll keeps a second lensd away from the same inbox and from the same database: two of them would
// lose or double messages. The system lets go of the locks when the program ends, however it ends.
func lockAll(inbox, database string) (unlock func(), err error) {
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
	return func() { file.Close(); folder.Close() }, nil
}

func lock(path string, flags int) (*os.File, error) {
	file, err := os.OpenFile(path, flags, 0o600)
	if err != nil {
		return nil, err
	}
	err = syscall.Flock(int(file.Fd()), syscall.LOCK_EX|syscall.LOCK_NB)
	if errors.Is(err, syscall.EWOULDBLOCK) {
		err = fmt.Errorf("another lensd is using %s", path)
	}
	if err != nil {
		return nil, errors.Join(err, file.Close())
	}
	return file, nil
}
