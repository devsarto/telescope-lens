package main

import (
	"errors"
	"flag"
	"fmt"
	"path/filepath"
	"strings"
	"time"

	"lensd/internal/intake/httpin"
)

type settings struct {
	inbox       string
	database    string
	port        int
	memoryMB    int64
	reserveMB   int64
	keep        time.Duration
	browser     httpin.Settings
	showVersion bool
}

func readSettings() settings {
	var s settings
	flag.StringVar(&s.inbox, "inbox", "storage/lens/inbox", "folder the application writes to; run lensd as the same user")
	flag.StringVar(&s.database, "db", "storage/lens/lens.sqlite", "SQLite file, made when it is not there")
	flag.IntVar(&s.port, "port", 4870, "port of the status page on 127.0.0.1; 0 picks a free one")
	flag.Int64Var(&s.memoryMB, "memory-mb", 64, "memory to stay under, in MB; a soft limit")
	// While storing waits, the inbox can still grow by its limit: 64 MB, and 128 MB for errors. The rest is
	// for deleting old data, which needs some room itself.
	flag.Int64Var(&s.reserveMB, "reserve-mb", 200, "disk space to leave free, in MB: with less, storing waits; 0 turns this off")
	flag.DurationVar(&s.keep, "keep", 48*time.Hour, "how long requests, jobs, commands and cron runs are kept")
	flag.StringVar(&s.browser.Address, "browser-address", "", "where to listen for errors from browsers, such as 127.0.0.1:4871 behind your proxy; empty turns this off")
	flag.Func("browser-keys", "public keys that may send, separated by commas; the key in the SDK's DSN", list(&s.browser.Keys))
	flag.Func("browser-origins", "pages that may send, separated by commas, such as https://shop.example.com", list(&s.browser.Origins))
	flag.IntVar(&s.browser.KeyLimit, "browser-key-limit", 600, "errors stored in a minute for each key")
	flag.IntVar(&s.browser.AddressLimit, "browser-address-limit", 120, "requests in a minute for each client address")
	flag.BoolVar(&s.showVersion, "version", false, "print the version and stop")
	flag.Parse()
	return s
}

func list(into *[]string) func(string) error {
	return func(value string) error {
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
	if s.reserveMB < 0 {
		return errors.New("-reserve-mb must be 0 or more")
	}
	if err := s.browser.Check(); err != nil {
		return fmt.Errorf("-browser settings: %w", err)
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
