package clean

import (
	"context"
	"database/sql"
	"fmt"
)

// stepPages is how much one step gives back, in pages of 4 KB.
const stepPages = 1000

// freeSome makes the file smaller. SQLite keeps the space of deleted rows in the file until it is
// asked to give it back. It returns false when there is nothing left to give back.
func freeSome(ctx context.Context, db *sql.DB) (some bool, err error) {
	before, err := freePages(ctx, db)
	if err != nil || before == 0 {
		return false, err
	}
	// PRAGMA takes no parameters.
	if _, err := db.ExecContext(ctx, fmt.Sprintf("PRAGMA incremental_vacuum(%d)", stepPages)); err != nil {
		return false, fmt.Errorf("give back free space: %w", err)
	}
	after, err := freePages(ctx, db)
	return after < before, err
}

func freePages(ctx context.Context, db *sql.DB) (n int, err error) {
	if err := db.QueryRowContext(ctx, "PRAGMA freelist_count").Scan(&n); err != nil {
		return 0, fmt.Errorf("read the free space: %w", err)
	}
	return n, nil
}

// usedBytes is how large the database will be when all free space is given back.
func usedBytes(ctx context.Context, db *sql.DB) (n int64, err error) {
	err = db.QueryRowContext(ctx, `SELECT (page_count - freelist_count) * page_size
		FROM pragma_page_count, pragma_freelist_count, pragma_page_size`).Scan(&n)
	if err != nil {
		return 0, fmt.Errorf("read the size of the data: %w", err)
	}
	return n, nil
}

// shrinkFiles moves what was done into the database's file. Until then the disk has no more room than
// before, and when storing waits for room nothing else would do this.
func shrinkFiles(ctx context.Context, db *sql.DB) error {
	if _, err := db.ExecContext(ctx, "PRAGMA wal_checkpoint(TRUNCATE)"); err != nil {
		return fmt.Errorf("make the database's files smaller: %w", err)
	}
	return nil
}
