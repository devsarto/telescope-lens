package main

import (
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"syscall"
	"testing"
)

// The database is on a small disk that fills up. Making a disk needs rights, so the test runs itself
// again in a namespace of its own, where it has them.
func TestFullDisk(t *testing.T) {
	const smallDisk = "LENS_TEST_SMALL_DISK"
	if disk := os.Getenv(smallDisk); disk != "" {
		fullDisk(t, disk)
		return
	}
	t.Parallel()
	cmd := exec.Command(os.Args[0], "-test.run=^TestFullDisk$")
	cmd.Env = append(os.Environ(), smallDisk+"="+t.TempDir())
	cmd.SysProcAttr = &syscall.SysProcAttr{
		Cloneflags:  syscall.CLONE_NEWUSER | syscall.CLONE_NEWNS,
		UidMappings: []syscall.SysProcIDMap{{ContainerID: 0, HostID: os.Getuid(), Size: 1}},
		GidMappings: []syscall.SysProcIDMap{{ContainerID: 0, HostID: os.Getgid(), Size: 1}},
	}
	out, err := cmd.CombinedOutput()
	if errors.Is(err, os.ErrPermission) && os.Getenv("CI") == "" {
		t.Skip("this system does not let a user make a namespace")
	}
	if err != nil {
		t.Fatalf("%v\n%s", err, out)
	}
}

func fullDisk(t *testing.T, disk string) {
	if err := syscall.Mount("tmpfs", disk, "tmpfs", 0, "size=4m"); err != nil {
		t.Fatal(err)
	}
	p := newPlace(t)
	p.database = filepath.Join(disk, "lens.sqlite")
	l := start(t, p)
	l.waitFor(t, status{})

	rest := filepath.Join(disk, "rest")
	fill(t, rest)
	var ids []string
	for n := range 60 { // about 0.5 MB
		ids = append(ids, newID(0, n))
		p.putMessage(t, ids[n])
	}
	l.waitForLog(t, "disk is full")
	if err := os.Remove(rest); err != nil {
		t.Fatal(err)
	}
	l.waitFor(t, status{Stored: int64(len(ids))})
	l.stop(t)
	checkEachOnce(t, p, ids)
}

func fill(t *testing.T, path string) {
	t.Helper()
	file, err := os.Create(path)
	if err != nil {
		t.Fatal(err)
	}
	defer file.Close()
	for err == nil {
		_, err = file.Write(make([]byte, 4096))
	}
	if !errors.Is(err, syscall.ENOSPC) {
		t.Fatal(err)
	}
}
