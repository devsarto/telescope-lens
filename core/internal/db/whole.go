package db

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"io"
)

// ReadWhole writes the file as it is at one moment, while another program goes on storing. begin is called first, with
// the size. What is written is a whole database, without a -wal file.
//
// For as long as it takes, nothing can be taken out of the -wal file: see OpenReader. So the writer must not be slow.
func ReadWhole(ctx context.Context, path string, begin func(size int64) (io.Writer, error)) error {
	db, err := OpenReader(path)
	if err != nil {
		return err
	}
	defer db.Close()
	// Everything that is read inside one transaction is from the same moment.
	tx, err := db.BeginTx(ctx, &sql.TxOptions{ReadOnly: true})
	if err != nil {
		return fmt.Errorf("read the database: %w", err)
	}
	defer tx.Rollback()
	var size int64
	if err := tx.QueryRowContext(ctx, "SELECT page_count * page_size FROM pragma_page_count, pragma_page_size").Scan(&size); err != nil {
		return fmt.Errorf("read the size of the database: %w", err)
	}
	to, err := begin(size)
	if err != nil {
		return err
	}
	written, err := writePages(ctx, tx, to)
	if err == nil && written != size {
		err = fmt.Errorf("read the database: got %d bytes of %d", written, size)
	}
	return err
}

// writePages reads the pages through SQLite, which takes each from the -wal file when it is newer there.
func writePages(ctx context.Context, tx *sql.Tx, to io.Writer) (written int64, err error) {
	rows, err := tx.QueryContext(ctx, "SELECT data FROM sqlite_dbpage ORDER BY pgno")
	if err != nil {
		return 0, fmt.Errorf("read the database: %w", err)
	}
	defer rows.Close()
	var page sql.RawBytes
	for rows.Next() {
		if err := rows.Scan(&page); err != nil {
			return written, fmt.Errorf("read the database: %w", err)
		}
		n, err := to.Write(page)
		written += int64(n)
		if err != nil {
			return written, err
		}
	}
	if err := rows.Err(); err != nil {
		return written, fmt.Errorf("read the database: %w", err)
	}
	return written, nil
}

// CheckWhole says whether a file that nobody has open is a database of ours, one this program can use, and not damaged.
// It changes nothing, and makes no file beside it.
func CheckWhole(ctx context.Context, path string) error {
	db, err := sql.Open("sqlite", address(path)+"?mode=ro&immutable=1&_pragma=cache_size(-8000)")
	if err != nil {
		return err
	}
	defer db.Close()
	h, err := scanHeader(db.QueryRowContext(ctx, readHeader))
	if err != nil {
		return err
	}
	if h.isEmpty() {
		return ErrNotOurs
	}
	if err := h.check(len(steps)); err != nil {
		return err
	}
	var found string
	if err := db.QueryRowContext(ctx, "PRAGMA quick_check(1)").Scan(&found); err != nil {
		return fmt.Errorf("check the database: %w", err)
	}
	if found != "ok" {
		return errors.New("the database is damaged")
	}
	return nil
}
