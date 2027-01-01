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
	"strings"
	"time"

	"lensd/internal/db"
	"lensd/internal/web"
)

// userCommand is "lensd user [-db path] <e-mail>": it adds somebody who can log in, or changes the password. It takes
// no lock, so it works while lensd runs: SQLite lets the two write in turn.
func userCommand(words []string, in *os.File, out io.Writer) error {
	flags := flag.NewFlagSet("lensd user", flag.ExitOnError)
	database := flags.String("db", defaultDatabase, "the SQLite file of the lensd that is meant")
	flags.Usage = func() {
		fmt.Fprintln(flags.Output(), "lensd user [-db path] <e-mail>\nAdds somebody who can log in to the dashboard, or changes the password.")
		flags.PrintDefaults()
	}
	_ = flags.Parse(words) // it ends the program itself
	if flags.NArg() != 1 {
		flags.Usage()
		return errors.New("one e-mail address is needed, after -db")
	}
	email := flags.Arg(0)
	if err := web.CheckEmail(email); err != nil {
		return err
	}
	path, err := filepath.Abs(*database)
	if err != nil {
		return err
	}
	// A wrong path would make a new database, with a user nobody can log in as.
	if _, err := os.Stat(path); err != nil {
		return fmt.Errorf("start lensd once before this, or say with -db where its database is: %w", err)
	}

	password, err := askPassword(in, out)
	if err != nil {
		return err
	}
	store, err := db.Open(path)
	if err != nil {
		return err
	}
	defer store.Close()
	ctx, cancel := context.WithTimeout(context.Background(), time.Minute)
	defer cancel()
	isNew, err := web.SetPassword(ctx, store, email, password)
	if err != nil {
		return err
	}
	if isNew {
		fmt.Fprintln(out, email, "can log in now.")
	} else {
		fmt.Fprintln(out, "The password was changed.", email, "has to log in again everywhere.")
	}
	return nil
}

// askPassword asks twice on a terminal, where nobody sees what is typed. From a pipe it reads one line.
func askPassword(in *os.File, out io.Writer) (string, error) {
	lines := bufio.NewReader(in)
	show, isTerminal := hideTyping(in)
	if !isTerminal {
		return readLine(lines)
	}
	defer show()
	fmt.Fprint(out, "Password, 10 characters or more: ")
	password, err := readLine(lines)
	if err != nil {
		return "", err
	}
	fmt.Fprint(out, "\nThe same again: ")
	again, err := readLine(lines)
	fmt.Fprintln(out)
	if err == nil && again != password {
		err = errors.New("these two are not the same")
	}
	return password, err
}

func readLine(from *bufio.Reader) (string, error) {
	line, err := from.ReadString('\n')
	if err != nil && (err != io.EOF || line == "") {
		return "", fmt.Errorf("read the password: %w", err)
	}
	return strings.TrimRight(line, "\r\n"), nil
}

// quoted is for a path in a command that somebody copies into a shell.
func quoted(word string) string {
	isPlain := strings.IndexFunc(word, func(r rune) bool {
		return !strings.ContainsRune("/._-+:@%", r) && (r < '0' || r > '9') && (r < 'a' || r > 'z') && (r < 'A' || r > 'Z')
	}) < 0
	if isPlain && word != "" {
		return word
	}
	return "'" + strings.ReplaceAll(word, "'", `'\''`) + "'"
}
