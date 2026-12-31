package db

import (
	"errors"
	"fmt"
	"io/fs"
	"os"
	"sync"
)

// ErrTooLarge means that new data comes faster than old data can be deleted.
var ErrTooLarge = errors.New("storing waits, the database is at its size limit")

// batchRoom is what the files can grow by before the size is looked at again: the largest batch, once in the
// -wal file and once more when that is moved into the database.
//
// Measured: 11 MB at most, with batches of errors as large as they can be.
const batchRoom = 16 << 20

// minRoom is more than the -wal file has all the time. With less, deleting would begin again at once.
const minRoom = 8 << 20

// limit keeps the files under a size. From small to large:
//   - target: deleting stops here
//   - start: deleting starts here
//   - wall: storing waits here
//   - max: what the user set. One batch fits between the wall and this.
//
// What always stays, such as issues, can be larger than all of these. The lines then move up: they count from
// the smallest size the files were seen to have. The same lets storing go on while a database that was too
// large already gets smaller.
type limit struct {
	mutex sync.Mutex
	max   int64 // 0: no limit
	least int64
	stuck bool // nothing is left to delete, and the target was not reached
}

func (l *limit) room() int64   { return max(l.max/20, minRoom) }
func (l *limit) target() int64 { return l.max - batchRoom - 2*l.room() }

func (l *limit) start() int64 {
	start := l.max - batchRoom - l.room()
	if l.stuck {
		start = max(start, l.least+l.room())
	}
	return start
}

func (l *limit) wall() int64 { return max(l.max-batchRoom, l.least+2*l.room()) }

// Size is what the database takes on the disk, SQLite's two helper files included.
func (f *File) Size() (int64, error) {
	var size int64
	for _, path := range []string{f.path, f.path + "-wal", f.path + "-shm"} {
		info, err := os.Stat(path)
		if errors.Is(err, fs.ErrNotExist) {
			continue
		}
		if err != nil {
			return 0, fmt.Errorf("read the size of the database: %w", err)
		}
		size += info.Size()
	}
	return size, nil
}

// MaxSize is the limit for Size, 0 when there is none.
func (f *File) MaxSize() int64 { return f.limit.max }

// CheckSize returns ErrTooLarge when storing has to wait until old data is deleted.
func (f *File) CheckSize() error {
	if f.limit.max == 0 {
		return nil
	}
	size, err := f.Size()
	if err != nil {
		return err
	}
	f.limit.mutex.Lock()
	defer f.limit.mutex.Unlock()
	f.limit.least = min(f.limit.least, size)
	if size > f.limit.wall() {
		return fmt.Errorf("%w: it takes %d MB of %d MB", ErrTooLarge, size>>20, f.limit.max>>20)
	}
	return nil
}

// MustShrink says that it is time to delete, until Target.
func (f *File) MustShrink() (bool, error) {
	if f.limit.max == 0 {
		return false, nil
	}
	size, err := f.Size()
	if err != nil {
		return false, err
	}
	f.limit.mutex.Lock()
	defer f.limit.mutex.Unlock()
	return size > f.limit.start(), nil
}

// Target is the size at which enough was deleted.
func (f *File) Target() int64 { return f.limit.target() }

// Shrunk is called when deleting has ended: at the target, or because nothing is left that may be deleted.
func (f *File) Shrunk() error {
	size, err := f.Size()
	if err != nil {
		return err
	}
	f.limit.mutex.Lock()
	defer f.limit.mutex.Unlock()
	f.limit.least = size
	f.limit.stuck = size > f.limit.target()
	return nil
}

// Stuck says that the limit cannot be kept: what always stays takes all the room.
func (f *File) Stuck() bool {
	f.limit.mutex.Lock()
	defer f.limit.mutex.Unlock()
	return f.limit.stuck
}
