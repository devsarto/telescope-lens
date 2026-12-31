package main

import (
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"syscall"
	"testing"
)

// onSmallDisk runs the test with a disk of its own, given as a folder. Making one needs rights, so the test
// is run again in a namespace of its own, where it has them.
func onSmallDisk(t *testing.T, size string, test func(t *testing.T, disk string)) {
	const smallDisk = "LENS_TEST_SMALL_DISK"
	if disk := os.Getenv(smallDisk); disk != "" {
		if err := syscall.Mount("tmpfs", disk, "tmpfs", 0, "size="+size); err != nil {
			t.Fatal(err)
		}
		test(t, disk)
		return
	}
	t.Parallel()
	cmd := exec.Command(os.Args[0], "-test.run=^"+t.Name()+"$")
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

// Something else fills the disk completely, and later makes room again.
func TestFullDisk(t *testing.T) {
	onSmallDisk(t, "4m", func(t *testing.T, disk string) {
		p := newPlace(t)
		p.database = filepath.Join(disk, "lens.sqlite")
		l := start(t, p, "-reserve-mb", "0")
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
	})
}

// Lens itself fills the disk. It must stop in time to be able to delete its old messages, and go on
// when that has made room.
func TestLensFillsTheDisk(t *testing.T) {
	onSmallDisk(t, "20m", func(t *testing.T, disk string) {
		const count = 2400 // 20 MB, so not all of them fit
		p := newPlace(t)
		p.database = filepath.Join(disk, "lens.sqlite")
		for n := range count {
			p.putMessage(t, newID(0, n))
		}
		l := start(t, p, "-reserve-mb", "6")
		l.waitForLog(t, "disk is almost full")
		if got, err := l.status(); err != nil || got.Stored == 0 || got.Stored == count || got.Failed != 0 {
			t.Errorf("status %+v %v", got, err)
		}
		l.stop(t)

		// Started again so that the messages are old at once: cleaning up is done once a minute.
		l = start(t, p, "-reserve-mb", "6", "-keep", "1ms")
		l.waitFor(t, status{Stored: count})
		l.stop(t)
	})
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
