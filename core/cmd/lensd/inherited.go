package main

import (
	"errors"
	"fmt"
	"os"
	"strconv"
	"syscall"
)

// closeInherited closes the files this program got from whatever started it, except for input, output and errors:
// a deploy script that reads the output of "lens:start --background" waits until the last program lets go of it.
// It is done here and not by what starts it: PHP cannot tell which files it has open, and the shell of Debian cannot
// close a file with a number over 9.
//
// Only what was inherited has no "close on exec". Go and SQLite set it on every file they open.
func closeInherited() error {
	entries, err := os.ReadDir("/proc/self/fd")
	if err != nil {
		return err
	}
	var failed []error
	for _, entry := range entries {
		number, err := strconv.Atoi(entry.Name())
		if err != nil {
			return err
		}
		if number <= syscall.Stderr {
			continue
		}
		// An error: it was the list itself, which is closed by now.
		flags, _, problem := syscall.Syscall(syscall.SYS_FCNTL, uintptr(number), syscall.F_GETFD, 0)
		if problem != 0 || flags&syscall.FD_CLOEXEC != 0 {
			continue
		}
		if err := syscall.Close(number); err != nil {
			failed = append(failed, fmt.Errorf("close %d: %w", number, err))
		}
	}
	return errors.Join(failed...)
}
