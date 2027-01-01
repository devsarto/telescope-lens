package main

import (
	"bufio"
	"context"
	"database/sql"
	"errors"
	"flag"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"strings"
	"time"

	"lensd/internal/alert"
	"lensd/internal/connect/webhook"
	"lensd/internal/db"
	"lensd/internal/issue"
)

func connectWebhook(address string) alert.Channel { return webhook.New(address) }

// tellOf connects two features that must not know each other.
func tellOf(alerts *alert.Alerts) issue.Tell {
	return func(ctx context.Context, tx *sql.Tx, news []issue.News) error {
		var issues []alert.Issue
		for _, n := range news {
			issues = append(issues, alert.Issue{ID: n.Issue.ID, Class: n.Issue.Class, Message: n.Issue.Message, Place: n.Issue.Place,
				Environment: n.App.Environment, Release: n.App.Release,
				CameBack: n.CameBack, FirstSeen: n.Issue.FirstSeen.UTC(), Count: n.Issue.Count})
		}
		return alerts.Note(ctx, tx, issues)
	}
}

// webhookCommand is "lensd webhook [-db path] [-test]": it stores where alerts go, or tries that out. It takes no lock,
// so it works while lensd runs, which reads the address again each time.
func webhookCommand(words []string, in *os.File, out io.Writer) error {
	flags := flag.NewFlagSet("lensd webhook", flag.ExitOnError)
	database := flags.String("db", defaultDatabase, "the SQLite file of the lensd that is meant")
	test := flags.Bool("test", false, "send a made-up notice to the address that is stored, and say what came back")
	flags.Usage = func() {
		fmt.Fprintln(flags.Output(), "lensd webhook [-db path] [-test]\nReads from standard input where to send a notice when an issue is new or comes back. An empty line turns that off.")
		flags.PrintDefaults()
	}
	_ = flags.Parse(words) // it ends the program itself
	if flags.NArg() > 0 {  // not repeated: it is likely the address
		return errors.New("the address is a secret, so it is read from standard input: other users can see the words of a command")
	}
	path, err := filepath.Abs(*database)
	if err != nil {
		return err
	}
	// A wrong path would make a new database, which no lensd reads.
	if _, err := os.Stat(path); err != nil {
		return fmt.Errorf("start lensd once before this, or say with -db where its database is: %w", err)
	}
	store, err := db.Open(path)
	if err != nil {
		return err
	}
	defer store.Close()
	ctx, cancel := context.WithTimeout(context.Background(), time.Minute)
	defer cancel()
	if *test {
		return testWebhook(ctx, store, out)
	}
	return setWebhook(ctx, store, in, out)
}

func setWebhook(ctx context.Context, store *sql.DB, in *os.File, out io.Writer) error {
	if info, err := in.Stat(); err == nil && info.Mode()&os.ModeCharDevice != 0 {
		fmt.Fprint(out, "Address of the webhook, or nothing to turn alerts off: ")
	}
	address, err := bufio.NewReader(in).ReadString('\n')
	if err != nil && (err != io.EOF || address == "") { // no line at all is a mistake, not an empty line
		return fmt.Errorf("read the address: %w", err)
	}
	address = strings.TrimSpace(address)
	if address != "" {
		if err := webhook.Check(address); err != nil {
			return err
		}
	}
	if err := alert.SetAddress(ctx, store, address); err != nil {
		return err
	}
	if address == "" {
		fmt.Fprintln(out, "Alerts are off.")
	} else {
		fmt.Fprintln(out, "Alerts are on. The same command with -test sends a made-up one.")
	}
	return nil
}

func testWebhook(ctx context.Context, store *sql.DB, out io.Writer) error {
	address, err := alert.Address(ctx, store)
	if err != nil {
		return err
	}
	if address == "" {
		return errors.New("no address is set")
	}
	err = connectWebhook(address).Send(ctx, alert.Notice{Issues: []alert.Issue{{
		Class: "LensTest", Message: "This is a test, nothing is wrong", Place: "app/Example.php:1", FirstSeen: time.Now().UTC().Truncate(time.Second), Count: 1,
	}}})
	if err == nil {
		fmt.Fprintln(out, "The webhook took the notice.")
	}
	return err
}
