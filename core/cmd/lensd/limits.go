package main

import (
	"errors"
	"os"
	"runtime"
	"runtime/debug"
	"strconv"
	"syscall"
	"unsafe"
)

const lowestPriority = 19

// giveWay puts the application first: the lowest CPU priority, one core, little memory.
func giveWay(memory int64) error {
	runtime.GOMAXPROCS(1)
	debug.SetMemoryLimit(memory)

	// On Linux a priority belongs to a thread, and a new thread copies it from the one that made it. Go
	// has started several by now, so each is set. The second round is for a thread that was made
	// during the first.
	return errors.Join(eachThread(lowestOf), eachThread(lowestOf))
}

// giveWayToLensd is for what runs beside lensd: several of them at the lowest priority would take most of its time.
func giveWayToLensd(memory int64) error {
	return errors.Join(giveWay(memory), eachThread(onlyIdle), eachThread(onlyIdle))
}

func lowestOf(thread int) error {
	return syscall.Setpriority(syscall.PRIO_PROCESS, thread, lowestPriority)
}

// onlyIdle lets a thread run when nothing else wants to. The package syscall has no function for it.
func onlyIdle(thread int) error {
	const schedIdle = 5
	parameters := int32(0) // its priority, which this class does not have
	if _, _, err := syscall.Syscall(syscall.SYS_SCHED_SETSCHEDULER, uintptr(thread), schedIdle, uintptr(unsafe.Pointer(&parameters))); err != 0 {
		return err
	}
	return nil
}

func eachThread(change func(thread int) error) error {
	threads, err := os.ReadDir("/proc/self/task")
	if err != nil {
		return err
	}
	for _, thread := range threads {
		id, err := strconv.Atoi(thread.Name())
		if err != nil {
			return err
		}
		err = change(id)
		if err != nil && !errors.Is(err, syscall.ESRCH) { // ESRCH: the thread has ended
			return err
		}
	}
	return nil
}
