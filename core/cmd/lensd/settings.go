package main

import (
	"errors"
	"flag"
	"fmt"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"time"
	"unicode"

	"lensd/internal/connect"
	"lensd/internal/intake/httpin"
	"lensd/internal/repo"
)

type settings struct {
	inbox       string
	database    string
	port        int
	webAddress  string
	webURL      string
	repository  repo.Address
	memoryMB    int64
	reserveMB   int64
	maxDBMB     int64
	keep        time.Duration
	http        httpin.Settings
	showVersion bool
}

// minReserveMB: with the largest messages, one batch can take 10 MB before the next check of the free space. With
// nothing left even deleting fails.
const minReserveMB = 16

// moreForBackup is how much more must stay free while a copy is made, in MB: storing waits when the reserve is touched.
const moreForBackup = 100

const defaultDatabase = "storage/lens/lens.sqlite"

// minMaxDBMB: up to 32 MB of it are kept free, for the next batch and so that old data is not deleted all the time.
// With less than this almost nothing would be left for requests and errors.
const minMaxDBMB = 64

func readSettings() settings {
	var s settings
	flag.StringVar(&s.inbox, "inbox", "storage/lens/inbox", "folder the application writes to; run lensd as the same user")
	flag.StringVar(&s.database, "db", defaultDatabase, "SQLite file, made when it is not there")
	flag.IntVar(&s.port, "port", 4870, "port of the status page on 127.0.0.1; 0 picks a free one")
	flag.StringVar(&s.webAddress, "web-address", "127.0.0.1:4880", "where the dashboard listens; to reach it from elsewhere, put a proxy with HTTPS in front of it; empty turns it off")
	flag.StringVar(&s.webURL, "web-url", "", "where people open the dashboard, such as https://lens.example.com; alerts link to it, and have no links without it")
	flag.Func("repository", "the page of the application's code, such as https://github.com/acme/shop; an issue then has links to its commits and lines", func(text string) (err error) {
		s.repository, err = repo.ReadAddress(text)
		return err
	})
	flag.Int64Var(&s.memoryMB, "memory-mb", 64, "memory to stay under, in MB; a soft limit")
	// While storing waits, the inbox can still grow by its limit: 64 MB, and 128 MB for errors. The rest is
	// for deleting old data, which needs some room itself.
	flag.Int64Var(&s.reserveMB, "reserve-mb", 200, "disk space to leave free, in MB: with less, storing waits; at least 16, or 0 to turn this off")
	flag.Int64Var(&s.maxDBMB, "max-db-mb", 1024, "the most the database may take on the disk, in MB, at least 64: near it the oldest requests are deleted before their time, then the oldest errors; issues and numbers stay; while another program, such as a backup, reads the database for long, storing waits before the limit is reached")
	flag.DurationVar(&s.keep, "keep", 48*time.Hour, "how long requests, jobs, commands, cron runs and errors are kept; issues and their newest error stay; nothing is deleted while other programs read the database for long")
	flag.StringVar(&s.http.Address, "http-address", "", "where to listen for errors from browsers, such as 127.0.0.1:4871 behind your proxy, which must read whole requests; empty turns this off")
	flag.Func("http-keys", "public keys that may send, separated by commas; the key in the SDK's DSN", list(&s.http.Keys))
	flag.Func("http-origins", "pages that may send, separated by commas, such as https://shop.example.com", list(&s.http.Origins))
	flag.IntVar(&s.http.KeyLimit, "http-key-limit", 600, "errors stored in a minute for each key; one client address gets a tenth")
	flag.IntVar(&s.http.AddressLimit, "http-address-limit", 120, "requests in a minute for each client address")
	flag.BoolVar(&s.showVersion, "version", false, "print the version and stop")
	flag.Parse()
	if flag.NArg() > 0 { // such as "user" after a flag: it has to be the first word
		fmt.Fprintf(flag.CommandLine.Output(), "lensd does not know %q\n", flag.Arg(0))
		flag.Usage()
		os.Exit(2)
	}
	return s
}

// addUser is the command that adds a user to this lensd.
func (s *settings) addUser() string {
	program, err := os.Executable()
	if err != nil {
		program = "lensd"
	}
	return quoted(program) + " user -db " + quoted(s.database) + " you@example.com"
}

// findDatabase is for a command that changes the database of a lensd. A wrong path would make a new one, which no lensd
// reads.
func findDatabase(path string) (string, error) {
	path, err := filepath.Abs(path)
	if err != nil {
		return "", err
	}
	if _, err := os.Stat(path); err != nil {
		return "", fmt.Errorf("start lensd once before this, or say with -db where its database is: %w", err)
	}
	return path, nil
}

func list(into *[]string) func(string) error {
	return func(value string) error {
		if value == "" {
			return nil
		}
		for entry := range strings.SplitSeq(value, ",") {
			*into = append(*into, strings.TrimSpace(entry))
		}
		return nil
	}
}

// complete checks the values, and makes the paths absolute so that the log says where the files are.
func (s *settings) complete() error {
	if s.keep <= 0 {
		return errors.New("-keep must be more than 0")
	}
	if s.memoryMB <= 0 {
		return errors.New("-memory-mb must be more than 0")
	}
	if s.reserveMB != 0 && s.reserveMB < minReserveMB {
		return fmt.Errorf("-reserve-mb must be %d or more, or 0 to turn it off: with less there can be no room left to delete old data", minReserveMB)
	}
	if s.maxDBMB < minMaxDBMB {
		return fmt.Errorf("-max-db-mb must be %d or more: with less there is no room for the largest messages", minMaxDBMB)
	}
	if err := s.checkWebURL(); err != nil {
		return err
	}
	if err := s.http.Check(); err != nil {
		return fmt.Errorf("-http settings: %w", err)
	}
	for _, path := range []*string{&s.inbox, &s.database} {
		absolute, err := filepath.Abs(*path)
		if err != nil {
			return err
		}
		*path = absolute
	}
	return nil
}

// checkWebURL refuses a path: the links in the dashboard begin at the root.
func (s *settings) checkWebURL() error {
	if s.webURL == "" {
		return nil
	}
	s.webURL = strings.TrimSuffix(s.webURL, "/")
	parsed, err := url.Parse(s.webURL)
	if err != nil || connect.CheckAddress(s.webURL) != nil || parsed.Scheme+"://"+parsed.Host != s.webURL || strings.ContainsFunc(parsed.Host, breaksLink) {
		return errors.New("-web-url must be like https://lens.example.com, with nothing after the name and the port")
	}
	return nil
}

// breaksLink is for what Go takes in the name of a server, but what could end a link in a message, such as >.
func breaksLink(r rune) bool {
	return !unicode.IsLetter(r) && !unicode.IsDigit(r) && !strings.ContainsRune(".-_:[]", r)
}
