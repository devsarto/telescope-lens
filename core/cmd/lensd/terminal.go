package main

import (
	"os"
	"os/signal"
	"syscall"
	"unsafe"
)

// hideTyping stops a terminal from showing what is typed, until show is called or the program is told to stop:
// otherwise the shell would stay like that. isTerminal is false for a pipe or a file.
func hideTyping(in *os.File) (show func(), isTerminal bool) {
	before, err := terminal(in, syscall.TCGETS, syscall.Termios{})
	if err != nil {
		return nil, false
	}
	hidden := before
	hidden.Lflag &^= syscall.ECHO
	stop := make(chan os.Signal, 1)
	signal.Notify(stop, syscall.SIGINT, syscall.SIGTERM, syscall.SIGHUP)
	_, _ = terminal(in, syscall.TCSETS, hidden) // when it fails it is only shown
	show = func() {
		_, _ = terminal(in, syscall.TCSETS, before)
		signal.Stop(stop) // what comes after the question can have something to clean up itself
	}
	go func() {
		<-stop
		show()
		os.Exit(1)
	}()
	return show, true
}

// terminal reads or writes the settings. The standard library has no function for it.
func terminal(in *os.File, what uintptr, settings syscall.Termios) (syscall.Termios, error) {
	_, _, failed := syscall.Syscall(syscall.SYS_IOCTL, in.Fd(), what, uintptr(unsafe.Pointer(&settings)))
	if failed != 0 {
		return settings, failed
	}
	return settings, nil
}
