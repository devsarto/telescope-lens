package inbox

import (
	"bytes"
	"context"
	"database/sql"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"log/slog"
	"os"
	"path/filepath"
	"sync/atomic"
	"time"

	"lensd/internal/db"
	"lensd/internal/intake"
)

// The names an SDK writes to.
const (
	messagesFile = "inbox.ndjson"
	droppedFile  = "dropped"
)

// maxDropped is far over the SDK's own limit. It only keeps a file that is not from an SDK out of memory.
const maxDropped = 8 << 20

type Inbox struct {
	folder string
	db     *sql.DB
	log    *slog.Logger
	every  time.Duration

	folders map[string]bool // those that were logged already
	denied  atomic.Int64    // since when there is no permission, in unix milliseconds; 0: there is
}

// New makes a reader of the folder. store is for reading where it had got to; everything is written
// through the Sink.
func New(folder string, store *sql.DB, log *slog.Logger) *Inbox {
	return &Inbox{folder: folder, db: store, log: log, every: time.Second, folders: map[string]bool{}}
}

// Run looks in the folder once a second. Looking more often would cost more for each message, because
// each time a file is taken away has a fixed price. Any failure, such as a full disk, is logged and tried
// again: the messages wait in their file.
func (i *Inbox) Run(ctx context.Context, out intake.Sink) error {
	tick := time.NewTicker(i.every)
	defer tick.Stop()
	for {
		if err := i.pass(ctx, out); err != nil && ctx.Err() == nil {
			i.log.Error("cannot read the inbox, trying again", "error", err)
		}
		select {
		case <-ctx.Done():
			return nil
		case <-tick.C:
		}
	}
}

func (i *Inbox) pass(ctx context.Context, out intake.Sink) error {
	err := errors.Join(
		i.finish(ctx, messagesFile, out, i.readMessages),
		i.finish(ctx, droppedFile, out, i.countDropped),
	)
	if !errors.Is(err, fs.ErrPermission) {
		i.denied.Store(0)
	} else {
		i.denied.CompareAndSwap(0, time.Now().UnixMilli())
	}
	return err
}

// Waiting says why messages wait in the folder, and since when. The reason is empty when they do not. Why they
// cannot be stored is known where that is done.
func (i *Inbox) Waiting() (reason string, since time.Time) {
	if denied := i.denied.Load(); denied != 0 {
		return "no permission for the inbox", time.UnixMilli(denied)
	}
	return "", time.Time{}
}

// finish takes one file, has it read from the saved position to its end, and deletes it.
func (i *Inbox) finish(ctx context.Context, name string, out intake.Sink, read func(context.Context, *os.File, int64, intake.Sink) error) error {
	file, err := i.take(ctx, name)
	if err != nil {
		err = fmt.Errorf("take %s: %w", name, err)
	}
	if file == nil {
		return err
	}
	defer file.Close()
	return errors.Join(err, i.finishTaken(ctx, name, file, out, read))
}

func (i *Inbox) finishTaken(ctx context.Context, name string, file *os.File, out intake.Sink, read func(context.Context, *os.File, int64, intake.Sink) error) error {
	offset, err := readOffset(ctx, i.db, name, filepath.Base(file.Name()))
	if err != nil {
		return err
	}
	if err := read(ctx, file, offset, out); err != nil {
		return fmt.Errorf("read %s: %w", name, err)
	}
	// The file must still be open here: closing it lets go of the lock, and a writer that opened it before
	// it was renamed could then add messages between that moment and the deleting.
	return os.Remove(file.Name())
}

func (i *Inbox) readMessages(ctx context.Context, file *os.File, offset int64, out intake.Sink) error {
	lines, err := newLines(file, offset)
	if err != nil {
		return err
	}
	for {
		b, err := lines.nextBatch()
		if err == io.EOF {
			return nil
		}
		if err != nil {
			return err
		}
		err = out.Store(ctx, b.events, func(tx *sql.Tx) error {
			if err := db.Count(tx, countRefused, len(b.refused)); err != nil {
				return err
			}
			return saveOffset(tx, messagesFile, filepath.Base(file.Name()), b.end)
		})
		if err != nil {
			return err
		}
		for _, reason := range b.refused {
			i.log.Warn("message refused", "reason", reason)
		}
	}
}

// countDropped reads the whole file at once: the SDK stops at 1 MiB.
func (i *Inbox) countDropped(ctx context.Context, file *os.File, offset int64, out intake.Sink) error {
	letters, err := io.ReadAll(io.NewSectionReader(file, offset, maxDropped))
	if err != nil || len(letters) == 0 {
		return err
	}
	withError := bytes.Count(letters, []byte("e"))
	return out.Store(ctx, nil, func(tx *sql.Tx) error {
		if err := db.Count(tx, countDroppedErrors, withError); err != nil {
			return err
		}
		if err := db.Count(tx, countDropped, len(letters)-withError); err != nil {
			return err
		}
		return saveOffset(tx, droppedFile, filepath.Base(file.Name()), offset+int64(len(letters)))
	})
}
