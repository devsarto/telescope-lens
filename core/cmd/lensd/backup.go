package main

import (
	"bufio"
	"context"
	"errors"
	"flag"
	"fmt"
	"io"
	"os"
	"os/signal"
	"strings"
	"syscall"
	"text/tabwriter"
	"time"

	"lensd/internal/alert"
	"lensd/internal/backup"
	"lensd/internal/db"
	"lensd/internal/s3"
)

const backupUsage = `lensd backup set [-db path]      sets up a storage for copies of the database, and shows the recovery key once
lensd backup now [-db path]      makes a copy, also while lensd runs, and deletes old ones
lensd backup list [-db path]
lensd backup remove [-db path]   forgets the storage; the copies in it stay

set reads from standard input, each on a line of its own. On a terminal answer one at a time: a secret that is pasted before
it is asked for can be seen.`

// backupCommand works while lensd runs.
func backupCommand(words []string, in *os.File, out io.Writer) error {
	actions := map[string]func(ctx context.Context, backups *backup.Backups, in *os.File, out io.Writer) error{
		"set": setBackup, "now": backupNow, "list": listBackups, "remove": removeBackup}
	flags := flag.NewFlagSet("lensd backup", flag.ExitOnError)
	database := flags.String("db", defaultDatabase, "the SQLite file of the lensd that is meant")
	reserve := flags.Int64("reserve-mb", 300, "disk space to leave free while a copy is made, in MB; more than that of lensd, which waits with less")
	flags.Usage = func() {
		fmt.Fprintf(flags.Output(), "%s\n  %s\n", backupUsage, questions())
		flags.PrintDefaults()
	}
	name := ""
	if len(words) > 0 {
		name, words = words[0], words[1:]
	}
	action, known := actions[name]
	if !known {
		_ = flags.Parse([]string{name}) // for -h
		flags.Usage()
		return errors.New("say what to do: set, now, list or remove")
	}
	_ = flags.Parse(words) // it ends the program itself
	if flags.NArg() != 0 {
		flags.Usage() // the words are not repeated: one can be a secret
		return fmt.Errorf("%s takes no words. A key is read from standard input: other users can see the words of a command", name)
	}
	path, err := findDatabase(*database)
	if err != nil {
		return err
	}
	store, err := db.Open(path)
	if err != nil {
		return err
	}
	defer store.Close()
	return action(context.Background(), backup.New(store, path, *reserve<<20), in, out)
}

func questions() string {
	var all []string
	for _, q := range backup.Questions() {
		all = append(all, q.Label)
	}
	return strings.Join(all, "\n  ")
}

func askPlace(lines *bufio.Reader, in *os.File, out io.Writer) (place s3.Place, err error) {
	for _, q := range backup.Questions() {
		if *q.Of(&place), err = ask(alert.Field{Label: q.Label, Secret: q.Secret}, lines, in, out); err != nil {
			return place, err
		}
	}
	return place, nil
}

// untilStopped is for work that has something to clean up when it is told to stop. A day is for a line that is hardly one.
func untilStopped(ctx context.Context) (context.Context, func()) {
	ctx, stop := signal.NotifyContext(ctx, syscall.SIGINT, syscall.SIGTERM, syscall.SIGHUP)
	ctx, cancel := context.WithTimeout(ctx, 24*time.Hour)
	return ctx, func() { cancel(); stop() }
}

func setBackup(ctx context.Context, backups *backup.Backups, in *os.File, out io.Writer) error {
	place, err := askPlace(bufio.NewReader(in), in, out)
	if err != nil {
		return err
	}
	warnOfWay(out, place)
	ctx, stop := untilStopped(ctx)
	defer stop()
	done, err := backups.Set(ctx, place)
	if err != nil {
		return err
	}
	fmt.Fprintln(out, "The storage works: a small file was written, read and deleted.")
	sayLeft(out, done.Left)
	sayPlan(out, done)
	if done.Recovery == "" {
		fmt.Fprintln(out, "The recovery key stays the one from before.")
		return nil
	}
	fmt.Fprintf(out, `
This is the recovery key, and no other from before. It is shown only now:

    %s

Keep it somewhere else than on this server, such as in a password manager or on paper. When the server is lost, it and
the storage are all that is needed, and without it nobody can open a copy. "lensd backup now" makes the first one.
`, done.Recovery)
	return nil
}

func sayPlan(out io.Writer, done backup.WasSet) {
	when := "lensd makes no copy by itself: no hour is set"
	if done.Plan.At != "" {
		when = fmt.Sprintf("lensd makes a copy each day at %s (%s)", done.Plan.At, done.Plan.Zone)
	}
	fmt.Fprintf(out, "%s, and the newest %d are kept. The page Backup of the dashboard changes that.\n", when, done.Plan.Keep)
	if done.Copies > 0 {
		fmt.Fprintf(out, "%d copies are in this folder already.\n", done.Copies)
	}
}

func warnOfWay(out io.Writer, place s3.Place) {
	if place.Unprotected() {
		fmt.Fprintln(out, "Warning: the address begins with http://. The copies are encrypted and the secret is not sent, but anybody on the way can\nsee when copies are made, and replace or delete them. Use https:// when the storage has it.")
	}
}

func sayLeft(out io.Writer, left error) {
	if left != nil {
		fmt.Fprintf(out, "Parts of an upload that was cut may still be in the storage, and cost money there: %v.\n", left)
	}
}

func backupNow(ctx context.Context, backups *backup.Backups, _ *os.File, out io.Writer) error {
	const memory = 64 << 20 // as lensd itself
	if err := giveWay(memory); err != nil {
		fmt.Fprintf(out, "The lowest priority cannot be set: %v.\n", err)
	}
	ctx, stop := untilStopped(ctx)
	defer stop()
	began := time.Now()
	made, err := backups.Now(ctx)
	sayLeft(out, made.Left)
	if err != nil {
		return err
	}
	fmt.Fprintf(out, "Made %s: %s, of a database of %s. It took %v, and %v of that to read the database.\n", made.Name, size(made.Size), size(made.Database),
		time.Since(began).Round(100*time.Millisecond), made.Reading.Round(100*time.Millisecond))
	if made.Deleted > 0 {
		fmt.Fprintf(out, "Deleted %d old, so that there are not more than were chosen.\n", made.Deleted)
	}
	if made.NotDeleted != nil {
		fmt.Fprintf(out, "Old copies are still there, and the next backup tries again: %v.\n", made.NotDeleted)
	}
	return nil
}

// size is that of a file, as the dashboard writes it.
func size(bytes int64) string {
	if bytes < 1<<20 {
		return fmt.Sprintf("%d KB", (bytes+1023)>>10)
	}
	return fmt.Sprintf("%.1f MB", float64(bytes)/(1<<20))
}

func listBackups(ctx context.Context, backups *backup.Backups, _ *os.File, out io.Writer) error {
	ctx, stop := untilStopped(ctx)
	defer stop()
	copies, err := backups.List(ctx)
	if err != nil {
		return err
	}
	return writeCopies(out, copies)
}

// writeCopies has the newest first.
func writeCopies(out io.Writer, copies []backup.Copy) error {
	table := tabwriter.NewWriter(out, 0, 0, 2, ' ', 0)
	fmt.Fprintln(table, "NAME\tMADE\tSIZE")
	for i := len(copies) - 1; i >= 0; i-- {
		fmt.Fprintf(table, "%s\t%s\t%s\n", copies[i].Name, copies[i].Time.Format("2006-01-02 15:04 UTC"), size(copies[i].Size))
	}
	return table.Flush()
}

func removeBackup(ctx context.Context, backups *backup.Backups, _ *os.File, out io.Writer) error {
	ctx, stop := untilStopped(ctx)
	defer stop()
	left, err := backups.Remove(ctx)
	if err != nil {
		return err
	}
	sayLeft(out, left)
	fmt.Fprintln(out, "Removed, with the recovery key. The copies stay in the storage, and that key still opens them.")
	return nil
}
