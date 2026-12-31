package pipeline

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"log/slog"
	"runtime/debug"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
)

// Processor does one thing with messages. It writes only through tx, and keeps nothing in memory that
// would be wrong if the transaction were undone: the same messages can come again.
type Processor interface {
	Process(ctx context.Context, tx *sql.Tx, batch []event.Event) error
}

type Pipeline struct {
	db         *sql.DB
	file       *db.File
	log        *slog.Logger
	processors []Processor
	waiting    waiting
}

func New(store *sql.DB, file *db.File, log *slog.Logger, processors ...Processor) *Pipeline {
	return &Pipeline{db: store, file: file, log: log, processors: processors}
}

// Store saves the batch and what also writes, all or nothing. also can be nil.
//
// The file is checked again after saving. When it was replaced, the batch went into a file that nobody
// will open again, so the source must not let go of its messages.
func (p *Pipeline) Store(ctx context.Context, batch []event.Event, also func(tx *sql.Tx) error) error {
	err := p.store(ctx, batch, also)
	p.waiting.note(ctx, err, time.Now())
	return err
}

func (p *Pipeline) store(ctx context.Context, batch []event.Event, also func(tx *sql.Tx) error) error {
	if err := errors.Join(p.file.CheckSame(), p.file.CheckRoom(), p.file.CheckSize()); err != nil {
		return err
	}
	if err := p.save(ctx, batch, also); err != nil {
		return err
	}
	return p.file.CheckSame()
}

func (p *Pipeline) save(ctx context.Context, batch []event.Event, also func(tx *sql.Tx) error) error {
	err := p.inTransaction(ctx, batch, also, p.together)
	if err == nil || len(batch) == 0 || isTrouble(ctx, err) {
		return err
	}
	return p.inTransaction(ctx, batch, also, p.oneByOne)
}

// A way of processing a batch returns how many messages it left out.
type way func(ctx context.Context, tx *sql.Tx, batch []event.Event) (failed int, err error)

func (p *Pipeline) inTransaction(ctx context.Context, batch []event.Event, also func(tx *sql.Tx) error, process way) error {
	tx, err := p.db.BeginTx(ctx, nil)
	if err != nil {
		return fmt.Errorf("begin: %w", err)
	}
	defer tx.Rollback()

	failed, err := process(ctx, tx, batch)
	if err != nil {
		return err
	}
	if err := db.Count(tx, countStored, len(batch)-failed); err != nil {
		return err
	}
	if err := db.Count(tx, countFailed, failed); err != nil {
		return err
	}
	if also != nil {
		if err := also(tx); err != nil {
			return err
		}
	}
	if err := tx.Commit(); err != nil {
		return fmt.Errorf("commit: %w", err)
	}
	return nil
}

func (p *Pipeline) together(ctx context.Context, tx *sql.Tx, batch []event.Event) (int, error) {
	if len(batch) == 0 {
		return 0, nil
	}
	return 0, p.process(ctx, tx, batch)
}

func (p *Pipeline) oneByOne(ctx context.Context, tx *sql.Tx, batch []event.Event) (failed int, err error) {
	for i := range batch {
		if _, err := tx.Exec("SAVEPOINT message"); err != nil {
			return 0, err
		}
		if reason := p.process(ctx, tx, batch[i:i+1]); reason != nil {
			if isTrouble(ctx, reason) {
				return 0, reason
			}
			if _, err := tx.Exec("ROLLBACK TO message"); err != nil {
				return 0, err
			}
			failed++
			p.log.Error("message left out, it cannot be processed", "id", batch[i].ID, "reason", reason)
		}
		if _, err := tx.Exec("RELEASE message"); err != nil {
			return 0, err
		}
	}
	return failed, nil
}

// process turns a panic into an error. Otherwise one odd message would stop the program each time it
// starts, and nothing after it would ever be stored.
func (p *Pipeline) process(ctx context.Context, tx *sql.Tx, batch []event.Event) (err error) {
	defer func() {
		if cause := recover(); cause != nil {
			err = fmt.Errorf("panic: %v\n%s", cause, debug.Stack())
		}
	}()
	for _, processor := range p.processors {
		if err := processor.Process(ctx, tx, batch); err != nil {
			return fmt.Errorf("%T: %w", processor, err)
		}
	}
	return nil
}

// isTrouble tells a failure that would hit any message from one that is about a certain message.
func isTrouble(ctx context.Context, err error) bool {
	return ctx.Err() != nil || db.IsUnusable(err)
}
