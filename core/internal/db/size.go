package db

import (
	"errors"
	"fmt"
	"io/fs"
	"os"
	"sync/atomic"
)

// ErrTooLarge means that storing has to wait until old data is deleted.
var ErrTooLarge = errors.New("storing waits, the database is at its size limit")

// batchRoom is what the files can grow by before the size is looked at again: the largest batch, once in the
// -wal file and once more when that is moved into the database.
//
// Measured: 11 MB at most, with batches of errors as large as they can be.
const batchRoom = 16 << 20

// usualWAL is more than the -wal file has as long as nobody else reads the database.
const usualWAL = 8 << 20

// movedWAL is where SQLite moves the -wal file into the database: at 1,000 pages of 4 KB. It has more than that only
// for one batch, or because another program reads.
const movedWAL = 1000 * 4096

// limit keeps the files under a size. From small to large:
//   - target: deleting stops here
//   - start: deleting starts here
//   - wall: storing waits here
//   - max: what the user set. One batch fits between the wall and this.
//
// Only when what always stays, such as issues, is over the target by itself, start and wall count from that:
// waiting would be of no use then.
type limit struct {
	max   int64
	stays atomic.Int64 // what always stays, or 0 when it is under the target
}

// room keeps deleting from beginning again at once. The -wal file has to fit in it.
func (l *limit) room() int64   { return max(l.max/20, usualWAL) }
func (l *limit) target() int64 { return l.max - batchRoom - 2*l.room() }
func (l *limit) start() int64  { return max(l.target(), l.stays.Load()) + l.room() }
func (l *limit) wall() int64   { return max(l.target(), l.stays.Load()) + 2*l.room() }

// Size is what the database takes on the disk, SQLite's two helper files included.
func (f *File) Size() (int64, error) {
	var size int64
	for _, end := range []string{"-wal", "", "-shm"} {
		n, err := sizeOf(f.path + end)
		if err != nil {
			return 0, err
		}
		size += n
	}
	return size, nil
}

func sizeOf(path string) (int64, error) {
	info, err := os.Stat(path)
	if errors.Is(err, fs.ErrNotExist) {
		return 0, nil
	}
	if err != nil {
		return 0, fmt.Errorf("read the size of the database: %w", err)
	}
	return info.Size(), nil
}

// comingSize is what Size can become without another batch. When another program has finished reading, the long -wal
// file is moved into the database, and for as long as that takes the disk has all of it twice.
//
// The -wal file is looked at first: if it is moved just then, it is counted once too often and not once too little.
func (f *File) comingSize() (int64, error) {
	wal, err := sizeOf(f.path + "-wal")
	if err != nil {
		return 0, err
	}
	size, err := f.Size()
	return size + max(wal-movedWAL, 0), err
}

// MaxSize is the limit for Size.
func (f *File) MaxSize() int64 { return f.limit.max }

// CheckSize returns ErrTooLarge when there is no room for another batch.
func (f *File) CheckSize() error {
	size, err := f.comingSize()
	if err == nil && size > f.limit.wall() {
		err = fmt.Errorf("%w: it takes up to %d MB of %d MB", ErrTooLarge, size>>20, f.limit.max>>20)
	}
	return err
}

// MustShrink says that it is time to delete, until the data is no larger than Target.
func (f *File) MustShrink() (bool, error) {
	size, err := f.comingSize()
	return size > f.limit.start(), err
}

func (f *File) Target() int64 { return f.limit.target() }

// SetStays is told how large the data is when nothing is left that may be deleted, or 0 when it got small enough.
func (f *File) SetStays(bytes int64) { f.limit.stays.Store(bytes) }

// LimitUnreachable says that what always stays leaves too little room under the limit.
func (f *File) LimitUnreachable() bool { return f.limit.stays.Load() > 0 }

// HasLongWAL says that the -wal file has more than usual. Another program that reads makes it grow: until that has
// finished, every change is added to the file, and nothing can be taken out.
func (f *File) HasLongWAL() (bool, error) {
	size, err := sizeOf(f.path + "-wal")
	return size > usualWAL, err
}
