package main

import (
	"bufio"
	"context"
	"errors"
	"flag"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"syscall"

	"lensd/internal/alert"
	"lensd/internal/backup"
)

const restoreUsage = `lensd restore [-db path] [name]
Makes the database and its key file of a copy in a storage: the newest one, or the one that is named. Run it as the user
that lensd runs as, before lensd is started. It reads from standard input, each on a line of its own:`

// restoreCommand needs nothing but the storage and the recovery key.
func restoreCommand(words []string, in *os.File, out io.Writer) error {
	flags := flag.NewFlagSet("lensd restore", flag.ExitOnError)
	database := flags.String("db", defaultDatabase, "where the SQLite file goes; the same as for lensd")
	onlyList := flags.Bool("list", false, "only show which copies there are")
	reserve := flags.Int64("reserve-mb", 200, "disk space to leave free, in MB")
	recoveryKey := alert.Field{Label: "Recovery key", Secret: true}
	flags.Usage = func() {
		fmt.Fprintf(flags.Output(), "%s\n  %s\n  %s\n", restoreUsage, questions(), recoveryKey.Label)
		flags.PrintDefaults()
	}
	_ = flags.Parse(words) // it ends the program itself
	if flags.NArg() > 1 {
		flags.Usage() // the words are not repeated: one can be a secret
		return errors.New("one name of a copy is enough, after -db. Keys are read from standard input")
	}
	path, err := filepath.Abs(*database)
	if err != nil {
		return err
	}
	if !*onlyList {
		unlock, err := lockNew(path)
		if err != nil {
			return err
		}
		defer unlock()
	}

	lines := bufio.NewReader(in)
	place, err := askPlace(lines, in, out)
	if err != nil {
		return err
	}
	recovery, err := ask(recoveryKey, lines, in, out)
	if err != nil {
		return err
	}
	source, err := backup.From(place, recovery)
	if err != nil {
		return err
	}
	ctx, stop := untilStopped(context.Background())
	defer stop()
	copies, err := source.List(ctx)
	if err != nil {
		return err
	}
	if len(copies) == 0 {
		return errors.New("there is no copy in this folder: is its name right, and that of the bucket?")
	}
	if err := writeCopies(out, copies); err != nil || *onlyList {
		return err
	}
	chosen, err := choose(copies, flags.Arg(0))
	if err != nil {
		return err
	}
	fmt.Fprintf(out, "Restoring %s\n", chosen.Name)
	if err := source.Restore(ctx, chosen.Name, path, *reserve<<20); err != nil {
		return err
	}
	fmt.Fprintf(out, "Restored and checked: %s, as it was on %s. Start lensd now.\n", path, chosen.Time.Format("2006-01-02 at 15:04 UTC"))
	return nil
}

func choose(copies []backup.Copy, name string) (backup.Copy, error) {
	if name == "" {
		return copies[len(copies)-1], nil
	}
	for _, c := range copies {
		if c.Name == name {
			return c, nil
		}
	}
	return backup.Copy{}, errors.New("there is no copy with this name")
}

// lockNew keeps lensd away from a place for a database, and refuses one that has a lensd or a database.
func lockNew(database string) (unlock func(), err error) {
	if err := os.MkdirAll(filepath.Dir(database), 0o700); err != nil {
		return nil, err
	}
	// Root must not follow a link that another user has put in the folder, and give away what it leads to.
	file, err := lock(database+".lock", os.O_RDWR|os.O_CREATE|syscall.O_NOFOLLOW)
	if err != nil {
		return nil, err
	}
	if err := errors.Join(backup.GiveToOwner(file), backup.Check(database)); err != nil {
		return nil, errors.Join(err, file.Close())
	}
	return func() { file.Close() }, nil
}
