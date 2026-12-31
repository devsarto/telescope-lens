package main

import (
	"errors"
	"os"
	"runtime"
	"runtime/debug"
	"strconv"
	"syscall"
)

const lowestPriority = 19

// giveWay puts the application first: the lowest CPU priority, one core, little memory.
func giveWay(memory int64) error {
	runtime.GOMAXPROCS(1)
	debug.SetMemoryLimit(memory)

	// On Linux a priority belongs to a thread, and a new thread copies it from the one that made it. Go
	// has started several by now, so each is set. The second round is for a thread that was made
	// during the first.
	return errors.Join(lowerThreads(), lowerThreads())
}

func lowerThreads() error {
	threads, err := os.ReadDir("/proc/self/task")
	if err != nil {
		return err
	}
	for _, thread := range threads {
		id, err := strconv.Atoi(thread.Name())
		if err != nil {
			return err
		}
		err = syscall.Setpriority(syscall.PRIO_PROCESS, id, lowestPriority)
		if err != nil && !errors.Is(err, syscall.ESRCH) { // ESRCH: the thread has ended
			return err
		}
	}
	return nil
}
