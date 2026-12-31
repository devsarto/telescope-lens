package inbox

import (
	"bytes"
	"context"
	"database/sql"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"os"
	"path/filepath"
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
	return errors.Join(
		i.finish(ctx, messagesFile, out, i.readMessages),
		i.finish(ctx, droppedFile, out, i.countDropped),
	)
}

// finish takes one file, has it read from the saved position to its end, and deletes it.
func (i *Inbox) finish(ctx context.Context, name string, out intake.Sink, read func(context.Context, *os.File, int64, intake.Sink) error) error {
	file, err := i.take(name)
	if err != nil {
		return fmt.Errorf("take %s: %w", name, err)
	}
	if file == nil {
		return nil
	}
	defer file.Close()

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
