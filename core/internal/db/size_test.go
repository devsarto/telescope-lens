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
	if err := errors.Join(os.WriteFile(path, nil, 0o600), os.WriteFile(path+"-wal", nil, 0o600)); err != nil {
		t.Fatal(err)
	}
	file, err := Watch(path, 0, 100*mb) // deleting ends at 68 and begins over 76, storing waits over 84
	if err != nil {
		t.Fatal(err)
	}
	for _, step := range []struct {
		main, wal   int64
		stays       int64
		must, waits bool
		longWAL     bool
	}{
		{main: 75, wal: 1},
		{main: 75, wal: 2, must: true},
		{main: 83, wal: 1, must: true},
		{main: 84, wal: 1, must: true, waits: true},
		{main: 150, wal: 1, must: true, waits: true},
		{main: 70, wal: 8, must: true},
		{main: 68, wal: 9, must: true, longWAL: true},
		{main: 70, wal: 90, must: true, waits: true, longWAL: true},
		// Small now, but the -wal file is there twice when it is moved into the database.
		{main: 30, wal: 24, longWAL: true},
		{main: 30, wal: 26, must: true, longWAL: true},
		{main: 30, wal: 30, must: true, waits: true, longWAL: true},
		// 85 MB always stay, so there is as much room above that.
		{main: 92, wal: 1, stays: 85},
		{main: 93, wal: 1, stays: 85, must: true},
		{main: 101, wal: 1, stays: 85, must: true, waits: true},
		{main: 75, wal: 2, must: true},
	} {
		if err := errors.Join(os.Truncate(path, step.main*mb), os.Truncate(path+"-wal", step.wal*mb)); err != nil {
			t.Fatal(err)
		}
		file.SetStays(step.stays * mb)
		must, err := file.MustShrink()
		if err != nil {
			t.Fatal(err)
		}
		longWAL, err := file.HasLongWAL()
		if err != nil {
			t.Fatal(err)
		}
		err = file.CheckSize()
		if err != nil && !errors.Is(err, ErrTooLarge) {
			t.Fatal(err)
		}
		if must != step.must || (err != nil) != step.waits || longWAL != step.longWAL || file.LimitUnreachable() != (step.stays > 0) {
			t.Errorf("%+v: must shrink %v, waits %v, long -wal %v, unreachable %v", step, must, err, longWAL, file.LimitUnreachable())
		}
	}
}
