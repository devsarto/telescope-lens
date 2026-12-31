package db

import (
	"errors"
	"os"
	"path/filepath"
	"testing"
)

// The files here are only as large as said, and hold nothing.
func TestSizeLimit(t *testing.T) {
	const mb = 1 << 20
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	resize := func(size int64) {
		t.Helper()
		if err := errors.Join(os.WriteFile(path, nil, 0o600), os.WriteFile(path+"-wal", nil, 0o600),
			os.Truncate(path, (size-1)*mb), os.Truncate(path+"-wal", mb)); err != nil {
			t.Fatal(err)
		}
	}
	resize(150)
	file, err := Watch(path, 0, 100*mb) // deleting begins over 76 and ends at 68, storing waits over 84
	if err != nil {
		t.Fatal(err)
	}
	for _, step := range []struct {
		what        string
		size        int64
		shrunk      bool // deleting has ended there
		must, waits bool
		stuck       bool
	}{
		{what: "larger than the limit from the start", size: 150, must: true},
		{what: "new data comes faster than old data goes", size: 167, must: true, waits: true},
		{what: "it gets smaller", size: 120, must: true},
		{what: "and larger again", size: 137, must: true, waits: true},
		{what: "small enough", size: 68, shrunk: true},
		{what: "grows", size: 76},
		{what: "grows more", size: 77, must: true},
		{what: "no room for a batch", size: 85, must: true, waits: true},
		{what: "nothing left to delete", size: 85, shrunk: true, stuck: true},
		{what: "some room above that", size: 93, stuck: true},
		{what: "that is used up", size: 94, must: true, stuck: true},
		{what: "that is used up fast", size: 102, must: true, waits: true, stuck: true},
		{what: "what stays has grown", size: 102, shrunk: true, stuck: true},
		{what: "some room above that again", size: 110, stuck: true},
		{what: "deleted because of its age", size: 50, stuck: true},
		{what: "and grown again", size: 85, must: true, waits: true, stuck: true},
		{what: "enough could be deleted", size: 60, shrunk: true},
	} {
		resize(step.size)
		if step.shrunk {
			if err := file.Shrunk(); err != nil {
				t.Fatal(err)
			}
		}
		must, err := file.MustShrink()
		if err != nil {
			t.Fatal(err)
		}
		err = file.CheckSize()
		if err != nil && !errors.Is(err, ErrTooLarge) {
			t.Fatal(err)
		}
		if must != step.must || (err != nil) != step.waits || file.Stuck() != step.stuck {
			t.Errorf("%s: must shrink %v, waits %v, stuck %v", step.what, must, err, file.Stuck())
		}
	}
}

func TestNoSizeLimit(t *testing.T) {
	path := filepath.Join(t.TempDir(), "lens.sqlite")
	mustOpen(t, path, steps)
	file, err := Watch(path, 0, 0)
	if err != nil {
		t.Fatal(err)
	}
	if must, err := file.MustShrink(); must || err != nil || file.CheckSize() != nil {
		t.Errorf("got %v %v %v", must, err, file.CheckSize())
	}
}
